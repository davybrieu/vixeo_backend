<?php

namespace App\Services\Ratings;

use App\Enums\MediaType;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Ratings of other sites for TMDb titles, from MDBList (docs/notes.md): IMDb, TMDb, Trakt,
 * Letterboxd, Rotten Tomatoes (critics and audience), Metacritic, MyAnimeList.
 *
 * Vixeo's key has a daily quota shared by every account (free plan: 1 000 requests), so:
 * - the ratings of a title are cached for every account (3 days; a day for a title MDBList does
 *   not know);
 * - titles missing from the cache are asked together, 200 per request (MDBList's batch);
 * - at most `daily_requests` requests a day (UTC); after a 429 or a refused key, none for an hour;
 *   after a network error or a 5xx, none for a minute.
 * Titles that could not be asked are left out and `available` is false: the « Notes » window
 * shows IMDb and TMDb only (from the title) and asks again when opened later.
 *
 * With each rating come its number of votes (when MDBList knows it) and the title's page on the
 * site (`links`), which « Notes » opens.
 */
class MdbListRatings
{
    /** Titles per MDBList request (its batch). */
    public const BATCH = 200;

    /** Sources given for each title, with the scale of their value. */
    public const SCALES = [
        'imdb' => 10,
        'tmdb' => 10,
        'trakt' => 100,
        'letterboxd' => 5,
        'tomatoes' => 100,
        'audience' => 100,
        'metacritic' => 100,
        'mal' => 10,
    ];

    /** Home of each site: a link of MDBList must lead there (relative ones are completed). */
    public const SITES = [
        'imdb' => 'https://www.imdb.com',
        'tmdb' => 'https://www.themoviedb.org',
        'trakt' => 'https://trakt.tv',
        'letterboxd' => 'https://letterboxd.com',
        'tomatoes' => 'https://www.rottentomatoes.com',
        'audience' => 'https://www.rottentomatoes.com',
        'metacritic' => 'https://www.metacritic.com',
        'mal' => 'https://myanimelist.net',
    ];

    private const PAUSE_KEY = 'mdblist:paused';

    /** Cache prefix (v2: with the votes and links). */
    private const CACHE = 'mdblist:v2:';

    /**
     * Ratings of these titles, keyed `movie:550`, with their votes and the title's page on each
     * site. Titles MDBList does not know have every source at null; titles that could not be
     * asked now are missing.
     *
     * @param  list<array{MediaType, int}>  $titles
     * @return array{ratings: array<string, array<string, int|float|null>>, votes: array<string, array<string, int|null>>, links: array<string, array<string, string|null>>, available: bool}
     */
    public function for(array $titles): array
    {
        $keys = [];
        foreach ($titles as [$type, $id]) {
            $keys[self::key($type, $id)] = [$type, $id];
        }
        if ($keys === []) {
            return ['ratings' => [], 'votes' => [], 'links' => [], 'available' => true];
        }

        $cache = $this->cache();
        $found = [];
        $missing = [];
        foreach ($cache->many(array_map(fn (string $key) => self::CACHE.$key, array_keys($keys))) as $cacheKey => $value) {
            $key = substr((string) $cacheKey, strlen(self::CACHE));
            if (is_array($value) && isset($value['ratings'])) {
                $found[$key] = $value;
            } else {
                $missing[] = $keys[$key];
            }
        }

        $available = true;
        foreach ([MediaType::Movie, MediaType::Tv] as $type) {
            $ids = array_values(array_map(fn (array $t) => $t[1], array_filter($missing, fn (array $t) => $t[0] === $type)));
            foreach (array_chunk($ids, self::BATCH) as $chunk) {
                $fetched = $this->fetch($type, $chunk);
                if ($fetched === null) {
                    $available = false;
                    break 2;
                }
                foreach ($chunk as $id) {
                    $key = self::key($type, $id);
                    $known = array_key_exists($id, $fetched);
                    $found[$key] = $known ? $fetched[$id] : ['ratings' => self::none(), 'votes' => [], 'links' => []];
                    $ttl = $known && array_filter($found[$key]['ratings'], fn ($v) => $v !== null) !== []
                        ? (int) config('services.mdblist.ttl.ratings')
                        : (int) config('services.mdblist.ttl.unknown');
                    $cache->put(self::CACHE.$key, $found[$key], $ttl);
                }
            }
        }

        return [
            'ratings' => array_map(fn (array $title) => $title['ratings'], $found),
            'votes' => array_map(fn (array $title) => (array) ($title['votes'] ?? []), $found),
            'links' => array_map(fn (array $title) => (array) ($title['links'] ?? []), $found),
            'available' => $available,
        ];
    }

    /**
     * One MDBList request: ratings (with votes and links) by TMDb id, or null when MDBList cannot
     * be asked now.
     *
     * @param  list<int>  $ids
     * @return array<int, array{ratings: array<string, int|float|null>, votes: array<string, int|null>, links: array<string, string|null>}>|null
     */
    private function fetch(MediaType $type, array $ids): ?array
    {
        $apiKey = (string) config('services.mdblist.api_key');
        $cache = $this->cache();
        if ($apiKey === '' || $cache->has(self::PAUSE_KEY) || ! $this->spend($cache)) {
            return null;
        }

        try {
            $response = Http::baseUrl(rtrim((string) config('services.mdblist.base_url'), '/'))
                ->acceptJson()
                ->withUserAgent('Vixeo')
                // Short: the « Notes » window waits for them (with IMDb and TMDb shown already).
                ->connectTimeout(2)
                ->timeout(5)
                // The key travels in the query string (MDBList's way): never log the URL.
                ->withQueryParameters(['apikey' => $apiKey])
                ->post($type === MediaType::Movie ? 'tmdb/movie' : 'tmdb/show', ['ids' => $ids]);
        } catch (ConnectionException) {
            Log::warning('MDBList unreachable', ['type' => $type->value]);
            $cache->put(self::PAUSE_KEY, true, 60);

            return null;
        }

        $json = $response->json();
        $limited = $response->status() === 429
            || (is_array($json) && ! array_is_list($json) && str_contains(strtolower((string) ($json['error'] ?? '')), 'limit'));
        if ($limited || in_array($response->status(), [401, 403], true)) {
            Log::warning('MDBList refused the request', ['type' => $type->value, 'status' => $response->status()]);
            $cache->put(self::PAUSE_KEY, true, 3600);

            return null;
        }
        if ($response->failed() || ! is_array($json) || ! array_is_list($json)) {
            Log::warning('MDBList request failed', ['type' => $type->value, 'status' => $response->status()]);
            $cache->put(self::PAUSE_KEY, true, 60);

            return null;
        }

        $result = [];
        foreach ($json as $item) {
            $id = is_array($item) ? self::tmdbId($item) : null;
            if ($id !== null && in_array($id, $ids, true)) {
                $result[$id] = ['ratings' => self::parse($item)] + self::details($item, $type, $id);
            }
        }

        return $result;
    }

    /** Counts one request against today's budget; false when it is spent. */
    private function spend(Repository $cache): bool
    {
        $key = 'mdblist:requests:'.now('UTC')->toDateString();
        $cache->add($key, 0, 172800);
        if ((int) $cache->get($key, 0) >= (int) config('services.mdblist.daily_requests')) {
            return false;
        }
        $cache->increment($key);

        return true;
    }

    /** @param  array<string, mixed>  $item */
    private static function tmdbId(array $item): ?int
    {
        $ids = is_array($item['ids'] ?? null) ? $item['ids'] : [];
        foreach ([$item['tmdbid'] ?? null, $item['tmdb_id'] ?? null, $ids['tmdb'] ?? null, $item['id'] ?? null] as $value) {
            if (is_numeric($value)) {
                return (int) $value;
            }
        }

        return null;
    }

    /**
     * The `ratings` of an MDBList title, each on its site's scale (IMDb, TMDb and MyAnimeList
     * out of 10, Letterboxd out of 5, the others out of 100); null when the site has none.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, int|float|null>
     */
    public static function parse(array $item): array
    {
        $values = self::none();
        foreach ((array) ($item['ratings'] ?? []) as $rating) {
            if (! is_array($rating)) {
                continue;
            }
            $source = self::source($rating['source'] ?? null);
            if ($source !== null && $values[$source] === null) {
                $values[$source] = self::value($source, $rating);
            }
        }

        return $values;
    }

    /**
     * The number of votes of each site of an MDBList title (null when unknown) and the title's
     * page on each site: MDBList's link when it gives one (on the site's own domain, relative
     * ones completed), else one made from the title's ids (IMDb, TMDb, Trakt, Letterboxd for a
     * movie, MyAnimeList); null when there is none (« Notes » then searches the site).
     *
     * @param  array<string, mixed>  $item
     * @return array{votes: array<string, int|null>, links: array<string, string|null>}
     */
    public static function details(array $item, MediaType $type, int $tmdbId): array
    {
        $votes = array_fill_keys(array_keys(self::SCALES), null);
        $links = array_fill_keys(array_keys(self::SCALES), null);
        foreach ((array) ($item['ratings'] ?? []) as $rating) {
            if (! is_array($rating)) {
                continue;
            }
            $source = self::source($rating['source'] ?? null);
            if ($source === null) {
                continue;
            }
            if ($votes[$source] === null && is_numeric($rating['votes'] ?? null) && (int) $rating['votes'] > 0) {
                $votes[$source] = (int) $rating['votes'];
            }
            $links[$source] ??= self::link($source, $rating['url'] ?? null);
        }

        $ids = is_array($item['ids'] ?? null) ? $item['ids'] : [];
        $imdb = is_string($ids['imdb'] ?? null) && preg_match('/^tt\d+$/', $ids['imdb']) === 1 ? $ids['imdb'] : null;
        $mal = is_numeric($ids['mal'] ?? null) ? (int) $ids['mal'] : null;
        $show = $type === MediaType::Movie ? 'movie' : 'show';
        $links['imdb'] ??= $imdb !== null ? self::SITES['imdb']."/title/{$imdb}/" : null;
        $links['tmdb'] ??= self::SITES['tmdb']."/{$type->value}/{$tmdbId}";
        $links['trakt'] ??= self::SITES['trakt']."/search/tmdb/{$tmdbId}?id_type={$show}";
        $links['letterboxd'] ??= $type === MediaType::Movie ? self::SITES['letterboxd']."/tmdb/{$tmdbId}/" : null;
        $links['mal'] ??= $mal !== null && $mal > 0 ? self::SITES['mal']."/anime/{$mal}" : null;
        // The audience's rating is on the critics' page.
        $links['audience'] ??= $links['tomatoes'];
        $links['tomatoes'] ??= $links['audience'];

        return ['votes' => $votes, 'links' => $links];
    }

    /** The source of an MDBList rating, as this API names it (null: a site « Notes » doesn't show). */
    private static function source(mixed $source): ?string
    {
        return match ($source) {
            'imdb', 'tmdb', 'trakt', 'letterboxd', 'tomatoes', 'metacritic' => (string) $source,
            'popcorn', 'tomatoesaudience', 'audience' => 'audience',
            'myanimelist', 'mal' => 'mal',
            default => null,
        };
    }

    /** An MDBList link on [source]'s own site, in https (a relative one completed); null otherwise. */
    private static function link(string $source, mixed $url): ?string
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }
        $url = trim($url);
        $home = self::SITES[$source];
        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = $home.'/'.ltrim($url, '/');
        }
        $url = (string) preg_replace('#^http://#i', 'https://', $url);
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $site = (string) preg_replace('/^www\./', '', (string) parse_url($home, PHP_URL_HOST));
        if (! str_starts_with(strtolower($url), 'https://') || ($host !== $site && ! str_ends_with($host, '.'.$site))) {
            return null;
        }

        return $url;
    }

    /** @param  array<string, mixed>  $rating */
    private static function value(string $source, array $rating): int|float|null
    {
        $value = is_numeric($rating['value'] ?? null) ? (float) $rating['value'] : null;
        // `score` is MDBList's value out of 100, for every site.
        $score = is_numeric($rating['score'] ?? null) ? (float) $rating['score'] : null;
        if (is_numeric($rating['votes'] ?? null) && (int) $rating['votes'] === 0) {
            return null;
        }

        $scale = self::SCALES[$source];
        $result = match (true) {
            // Letterboxd's value is out of 10 in batch answers, out of 5 otherwise.
            $source === 'letterboxd' => $score !== null ? $score / 20 : ($value !== null && $value > 5 ? $value / 2 : $value),
            // TMDb's value is out of 100 on MDBList.
            $source === 'tmdb' => $score !== null ? $score / 10 : ($value !== null && $value > 10 ? $value / 10 : $value),
            $scale === 10 => $value ?? ($score !== null ? $score / 10 : null),
            default => $value ?? $score,
        };
        if ($result === null || ! is_finite($result) || $result <= 0 || $result > $scale) {
            return null;
        }

        return match ($scale) {
            100 => (int) round($result),
            default => round($result, $source === 'mal' ? 2 : 1),
        };
    }

    /** @return array<string, null> */
    private static function none(): array
    {
        return array_fill_keys(array_keys(self::SCALES), null);
    }

    private static function key(MediaType $type, int $id): string
    {
        return "{$type->value}:{$id}";
    }

    private function cache(): Repository
    {
        return Cache::store(config('services.mdblist.cache_store'));
    }
}
