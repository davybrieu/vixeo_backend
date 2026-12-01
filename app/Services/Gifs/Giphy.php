<?php

namespace App\Services\Gifs;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * GIFs of GIPHY for the comments (developer's request, 01/12/2026, as in Bingers; docs/social.md).
 * The only place that talks to GIPHY: the key (`GIPHY_API_KEY`) stays on the server, the apps
 * search through `GET /gifs` and send the id of the GIF they chose; the API asks GIPHY for it
 * again (`find`) and keeps its addresses, never one sent by an app. The apps load the images from
 * GIPHY and show « Powered by GIPHY » where they search, as GIPHY requires.
 */
class Giphy
{
    /** GIFs per page of results. */
    public const PAGE = 24;

    /** GIPHY doesn't go further in a search. */
    public const MAX_OFFSET = 4999;

    /** Seconds a page of results is kept. */
    public const TTL = 3600;

    /** A GIF of more bytes is shown in a smaller version (`downsized_medium`). */
    public const MAX_BYTES = 3_000_000;

    public function available(): bool
    {
        return (string) config('services.giphy.key') !== '';
    }

    /**
     * A page of GIFs for [query], or the trending ones without a query; empty when GIPHY can't
     * answer.
     *
     * @return array{data: list<array{id: string, title: string, url: string, preview_url: string, width: int, height: int}>, has_more: bool}
     */
    public function search(string $query, int $page): array
    {
        $query = mb_substr(trim($query), 0, 50);
        $offset = min(self::MAX_OFFSET, (max(1, $page) - 1) * self::PAGE);
        if (! $this->available()) {
            return ['data' => [], 'has_more' => false];
        }
        $key = 'giphy:search:'.sha1(mb_strtolower($query)).':'.$offset;

        return Cache::get($key) ?? $this->remember($key, function () use ($query, $offset) {
            $response = $query === ''
                ? $this->get('gifs/trending', ['limit' => self::PAGE, 'offset' => $offset])
                : $this->get('gifs/search', ['q' => $query, 'limit' => self::PAGE, 'offset' => $offset, 'lang' => 'fr']);
            if ($response === null) {
                return null;
            }
            $gifs = array_values(array_filter(array_map(
                fn (mixed $gif) => is_array($gif) ? self::gif($gif) : null,
                (array) $response->json('data', []),
            )));
            $total = (int) $response->json('pagination.total_count', 0);

            return ['data' => $gifs, 'has_more' => $offset + self::PAGE < min($total, self::MAX_OFFSET)];
        }) ?? ['data' => [], 'has_more' => false];
    }

    /**
     * The GIF [id] as a comment keeps it, null when GIPHY doesn't know it (or can't answer).
     *
     * @return array{kind: string, giphy_id: string, title: string, url: string, preview_url: string, width: int, height: int}|null
     */
    public function find(string $id): ?array
    {
        if (! $this->available() || preg_match('/^[A-Za-z0-9]{1,64}$/', $id) !== 1) {
            return null;
        }
        $response = $this->get('gifs/'.$id, []);
        $gif = $response === null || ! is_array($response->json('data')) ? null : self::gif($response->json('data'));

        return $gif === null ? null : ['kind' => 'gif', 'giphy_id' => $gif['id']] + $gif;
    }

    /**
     * What the apps need of a GIF: the image shown in a comment (WebP of the original, else a
     * smaller GIF when the original is heavy), a small one for the grid of results, the size.
     *
     * @param  array<string, mixed>  $gif
     * @return array{id: string, title: string, url: string, preview_url: string, width: int, height: int}|null
     */
    public static function gif(array $gif): ?array
    {
        $images = is_array($gif['images'] ?? null) ? $gif['images'] : [];
        $original = is_array($images['original'] ?? null) ? $images['original'] : [];
        $small = is_array($images['fixed_width'] ?? null) ? $images['fixed_width'] : [];
        $medium = is_array($images['downsized_medium'] ?? null) ? $images['downsized_medium'] : [];

        $webp = self::https($original['webp'] ?? null);
        $url = $webp !== null && (int) ($original['webp_size'] ?? 0) <= self::MAX_BYTES ? $webp : null;
        $url ??= self::https($medium['url'] ?? null) ?? self::https($original['url'] ?? null);
        $preview = self::https($small['webp'] ?? null) ?? self::https($small['url'] ?? null) ?? $url;
        $width = (int) ($original['width'] ?? 0);
        $height = (int) ($original['height'] ?? 0);
        $id = (string) ($gif['id'] ?? '');
        if ($url === null || $preview === null || $width <= 0 || $height <= 0 || preg_match('/^[A-Za-z0-9]{1,64}$/', $id) !== 1) {
            return null;
        }

        return [
            'id' => $id,
            'title' => mb_substr(trim((string) ($gif['title'] ?? '')), 0, 120),
            'url' => $url,
            'preview_url' => $preview,
            'width' => $width,
            'height' => $height,
        ];
    }

    /** An https address of GIPHY's media, null otherwise. */
    private static function https(mixed $url): ?string
    {
        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            return null;
        }
        $host = (string) parse_url($url, PHP_URL_HOST);

        return $host === 'giphy.com' || str_ends_with($host, '.giphy.com') ? $url : null;
    }

    /** @param  array<string, mixed>  $query */
    private function get(string $path, array $query): ?Response
    {
        try {
            $response = Http::baseUrl((string) config('services.giphy.base_url', 'https://api.giphy.com/v1'))
                ->acceptJson()->timeout(8)->retry(2, 300, throw: false)
                ->get($path, ['api_key' => (string) config('services.giphy.key'), 'rating' => (string) config('services.giphy.rating', 'pg-13')] + $query);
        } catch (Throwable) {
            return null;
        }

        return $response->successful() ? $response : null;
    }

    /**
     * Keeps what [compute] gives (not a failure).
     *
     * @template T
     *
     * @param  callable(): (T|null)  $compute
     * @return T|null
     */
    private function remember(string $key, callable $compute): mixed
    {
        $value = $compute();
        if ($value !== null) {
            Cache::put($key, $value, self::TTL);
        }

        return $value;
    }
}
