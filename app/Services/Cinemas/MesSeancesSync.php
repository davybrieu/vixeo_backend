<?php

namespace App\Services\Cinemas;

use App\Models\CinemaShowtime;
use App\Support\CinemaWebsite;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Imports the public MesSéances schedules into Vixeo's cinema read model (docs/cinemas.md).
 *
 * Per batch of 100 theaters: one film catalogue for the whole window (`/movies`, TMDb ids, genres,
 * release dates), then one `/timeline` per day that at least one theater of the batch has showtimes
 * on (`available_dates`). A timeline that answered is the full picture of that day for the batch:
 * the showtimes it no longer lists are removed (cancelled). A day that failed keeps what was there.
 */
class MesSeancesSync
{
    public const TIMEZONE = 'Europe/Paris';

    /** MesSéances' `/timeline` limit. */
    public const BATCH = 100;

    private const LOCK = 'cinemas:messeances:sync';

    public function __construct(private readonly MesSeancesClient $client) {}

    /** @return array{theaters: int, movies: int, showtimes: int, days: int, errors: int, busy: bool} */
    public function run(int $days = 7): array
    {
        $stats = ['theaters' => 0, 'movies' => 0, 'showtimes' => 0, 'days' => 0, 'errors' => 0, 'busy' => false];
        $lock = Cache::lock(self::LOCK, 3 * 3600);
        if (! $lock->get()) {
            return ['busy' => true] + $stats;
        }

        try {
            $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
            $dates = array_map(fn (int $offset) => $today->addDays($offset)->toDateString(), range(0, $days - 1));
            $theaters = $this->importTheaters();
            $stats['theaters'] = count($theaters);
            $movies = [];
            $websites = [];

            foreach (array_chunk($theaters, self::BATCH, true) as $batch) {
                $ids = array_map('strval', array_keys($batch));
                try {
                    $catalog = $this->movieCatalog($ids, $dates[0], $dates[count($dates) - 1]);
                } catch (Throwable $e) {
                    // Without the catalogue the films lose their TMDb id: wait for the next run.
                    $stats['errors']++;
                    Log::warning('MesSéances movie catalogue failed', ['theaters' => $ids, 'error' => $e->getMessage()]);

                    continue;
                }

                foreach ($dates as $date) {
                    if (! $this->anyShows($batch, $date)) {
                        continue;
                    }
                    try {
                        [$movieRows, $showtimeRows] = $this->day($date, $ids, $catalog, $websites);
                        $this->store($date, $ids, $movieRows, $showtimeRows);
                        $movies += $movieRows;
                        $stats['showtimes'] += count($showtimeRows);
                        $stats['days']++;
                    } catch (Throwable $e) {
                        $stats['errors']++;
                        Log::warning('MesSéances timeline failed', ['date' => $date, 'theaters' => $ids, 'error' => $e->getMessage()]);
                    }
                }
            }
            $stats['movies'] = count($movies);

            // MesSéances gives no theater website: the domain of a booking link stands for it (never
            // a guessed chain domain), only where none is known.
            foreach ($websites as $cinemaId => $website) {
                DB::table('cinemas')->where('id', $cinemaId)->whereNull('website')
                    ->update(['website' => $website, 'updated_at' => now()]);
            }

            $expired = CinemaShowtime::query()
                ->where('starts_at', '<', CarbonImmutable::now(self::TIMEZONE)->format('Y-m-d H:i:s'))
                ->delete();
            Log::info('MesSéances synchronization completed', $stats + ['expired' => $expired]);

            return $stats;
        } finally {
            $lock->release();
        }
    }

    /**
     * The theater directory, upserted. Keyed by id: their `available_dates` (null when unknown).
     *
     * @return array<string, list<string>|null>
     */
    private function importTheaters(): array
    {
        $now = now();
        $rows = [];
        $available = [];
        foreach ($this->client->theaters() as $theater) {
            $id = self::text($theater['id'] ?? null, 64);
            $name = self::text($theater['name'] ?? null, 255);
            if ($id === null || $name === null) {
                continue;
            }
            $rows[$id] = [
                'id' => $id,
                'slug' => self::text($theater['slug'] ?? null, 191),
                'name' => $name,
                'address' => self::text($theater['address'] ?? null, 255),
                'city' => self::text($theater['city'] ?? null, 191),
                'postal_code' => self::text($theater['postal_code'] ?? null, 16),
                'country' => 'FR',
                'timezone' => self::TIMEZONE,
                'lat' => is_numeric($theater['latitude'] ?? null) ? (float) $theater['latitude'] : null,
                'lng' => is_numeric($theater['longitude'] ?? null) ? (float) $theater['longitude'] : null,
                'website' => CinemaWebsite::origin($theater['website'] ?? null),
                'active' => true,
                'programme_checked_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $dates = $theater['available_dates'] ?? null;
            $available[$id] = is_array($dates) ? array_values(array_filter($dates, 'is_string')) : null;
        }

        // The website is never cleared by a run: it may come from a booking link (see run()).
        $update = ['slug', 'name', 'address', 'city', 'postal_code', 'country', 'timezone', 'lat', 'lng', 'active', 'programme_checked_at', 'updated_at'];
        foreach (array_chunk(array_values($rows), 300) as $chunk) {
            DB::table('cinemas')->upsert($chunk, ['id'], $update);
        }

        return $available;
    }

    /**
     * The films shown by [theaters] between two days, keyed by slug.
     *
     * @param  list<string>  $theaters
     * @return array<string, array<string, mixed>>
     */
    private function movieCatalog(array $theaters, string $from, string $to): array
    {
        $catalog = [];
        $page = 1;
        do {
            $response = $this->client->movies($theaters, $from, $to, $page);
            foreach ($response['items'] ?? [] as $item) {
                if (is_array($item) && isset($item['slug'])) {
                    $catalog[(string) $item['slug']] = $item;
                }
            }
            $pageSize = max(1, (int) ($response['page_size'] ?? MesSeancesClient::PAGE_SIZE));
            $pages = (int) ceil(((int) ($response['total'] ?? 0)) / $pageSize);
        } while (++$page <= $pages);

        return $catalog;
    }

    /**
     * Whether a timeline is worth asking: a theater of [batch] has showtimes on [date], or does not
     * say which days it has.
     *
     * @param  array<string, list<string>|null>  $batch
     */
    private function anyShows(array $batch, string $date): bool
    {
        foreach ($batch as $dates) {
            if ($dates === null || in_array($date, $dates, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The films and showtimes of [date] for [theaters], as rows.
     *
     * @param  list<string>  $theaters
     * @param  array<string, array<string, mixed>>  $catalog
     * @param  array<string, string>  $websites  filled with a booking domain per cinema
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, array<string, mixed>>}
     */
    private function day(string $date, array $theaters, array $catalog, array &$websites): array
    {
        $timeline = $this->client->timeline($date, $theaters);
        if (! is_array($timeline['theaters'] ?? null)) {
            throw new RuntimeException('MesSéances timeline response has no theaters collection.');
        }

        $now = now();
        $movies = [];
        $showtimes = [];
        foreach ($timeline['theaters'] as $theater) {
            $cinemaId = is_array($theater) ? self::text($theater['id'] ?? null, 64) : null;
            if ($cinemaId === null) {
                continue;
            }
            foreach ($theater['showtimes'] ?? [] as $showtime) {
                $movie = is_array($showtime) ? ($showtime['movie'] ?? null) : null;
                $movieId = is_array($movie) ? self::text($movie['slug'] ?? null, 64) : null;
                $sourceId = self::text($showtime['id'] ?? null, 64);
                $startsAt = self::parisTime($showtime['start_time'] ?? null);
                if ($movieId === null || $sourceId === null || $startsAt === null) {
                    continue;
                }

                $meta = $catalog[$movieId] ?? [];
                $movies[$movieId] = [
                    'id' => $movieId,
                    'title' => self::text($movie['title'] ?? $meta['title'] ?? null, 255) ?? 'Film',
                    'original_title' => self::text($movie['original_title'] ?? $meta['original_title'] ?? null, 255),
                    'year' => self::year($meta['french_release_date'] ?? null) ?? self::year($meta['release_date'] ?? null),
                    'duration_min' => is_numeric($movie['runtime_minutes'] ?? $meta['runtime_minutes'] ?? null)
                        ? (int) ($movie['runtime_minutes'] ?? $meta['runtime_minutes']) : null,
                    'director' => null,
                    'poster_url' => self::url($showtime['poster_url'] ?? null) ?? self::url($meta['poster_url'] ?? null),
                    'tmdb_id' => is_numeric($meta['tmdb_id'] ?? null) ? (int) $meta['tmdb_id'] : null,
                    'allocine_id' => null,
                    'genres' => is_array($meta['genres'] ?? null)
                        ? json_encode(array_slice(array_values(array_filter($meta['genres'], 'is_string')), 0, 10), JSON_UNESCAPED_UNICODE)
                        : null,
                    'min_age' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                $bookingUrl = self::url($showtime['booking_url'] ?? null);
                if ($bookingUrl !== null && ! isset($websites[$cinemaId]) && ($origin = CinemaWebsite::origin($bookingUrl)) !== null) {
                    $websites[$cinemaId] = $origin;
                }
                $format = self::code($showtime['format'] ?? null);
                $id = hash('sha256', (self::text($showtime['provider'] ?? null, 64) ?? 'messeances').':'.$sourceId);
                $showtimes[$id] = [
                    'id' => $id,
                    'cinema_id' => $cinemaId,
                    'movie_id' => $movieId,
                    'starts_at' => $startsAt,
                    'version' => self::code($showtime['language'] ?? null),
                    'audio_language' => null,
                    'subtitle_language' => null,
                    'format' => $format,
                    'is_3d' => $format === '3D',
                    'room' => self::text($showtime['room'] ?? null, 100),
                    'booking_url' => $bookingUrl,
                    'source_updated_at' => self::text($movie['updated_at'] ?? null, 40),
                    'walk' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        return [$movies, $showtimes];
    }

    /**
     * @param  list<string>  $theaters
     * @param  array<string, array<string, mixed>>  $movies
     * @param  array<string, array<string, mixed>>  $showtimes
     */
    private function store(string $date, array $theaters, array $movies, array $showtimes): void
    {
        DB::transaction(function () use ($date, $theaters, $movies, $showtimes) {
            foreach (array_chunk(array_values($movies), 300) as $rows) {
                DB::table('cinema_movies')->upsert($rows, ['id'], array_values(array_diff(array_keys($rows[0]), ['id', 'created_at'])));
            }
            foreach (array_chunk(array_values($showtimes), 300) as $rows) {
                DB::table('cinema_showtimes')->upsert($rows, ['id'], array_values(array_diff(array_keys($rows[0]), ['id', 'created_at'])));
            }
            // The timeline answered: what it no longer lists on that day is cancelled.
            DB::table('cinema_showtimes')
                ->whereIn('cinema_id', $theaters)
                ->whereBetween('starts_at', [$date.' 00:00:00', $date.' 23:59:59'])
                ->when($showtimes !== [], fn ($query) => $query->whereNotIn('id', array_keys($showtimes)))
                ->delete();
        });
    }

    /** « 2026-12-05T19:30:00Z » → « 2026-12-05 20:30:00 » (Paris wall clock). */
    private static function parisTime(mixed $value): ?string
    {
        $value = self::text($value, 64);
        if ($value === null) {
            return null;
        }
        try {
            return CarbonImmutable::parse($value)->setTimezone(self::TIMEZONE)->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /** A version or format code (`VOSTFR`, `IMAX`, `4DX`…), else `UNKNOWN`: new values stay valid. */
    private static function code(mixed $value): string
    {
        $value = strtoupper(trim(is_scalar($value) ? (string) $value : ''));

        return preg_match('/^[A-Z0-9_]{1,32}$/', $value) === 1 ? $value : 'UNKNOWN';
    }

    private static function year(mixed $date): ?int
    {
        return is_string($date) && preg_match('/^(\d{4})-/', $date, $match) === 1 ? (int) $match[1] : null;
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }

        return mb_substr(trim((string) $value), 0, $max);
    }

    private static function url(mixed $value): ?string
    {
        $value = self::text($value, 1000);

        return $value !== null && preg_match('#^https?://#i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false
            ? $value : null;
    }
}
