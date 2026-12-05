<?php

namespace App\Services\Cinemas;

use App\Models\CinemaShowtime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Throwable;
use RuntimeException;

/**
 * Imports the public MesSéances schedules into the existing Vixeo cinema read model.
 * Missing records are never deleted based on a partial API response.
 */
class MesSeancesSync
{
    public function __construct(private readonly MesSeancesClient $client) {}

    /** @return array{theaters:int,showtimes:int,movies:int,errors:int} */
    public function run(int $days = 7): array
    {
        return Cache::lock('cinemas:messeances:sync', 3600)->block(1, function () use ($days) {
            $stats = ['theaters' => 0, 'showtimes' => 0, 'movies' => 0, 'errors' => 0];
            $theaters = $this->client->theaters();
            $now = now();
            $ids = [];
            $theaterRows = [];

            foreach ($theaters as $theater) {
                $id = $this->string($theater['id'] ?? null, 64);
                $name = $this->string($theater['name'] ?? null, 255);
                if ($id === null || $name === null) {
                    continue;
                }
                $ids[] = $id;
                $image = is_array($theater['image'] ?? null) ? $theater['image'] : [];
                $theaterRows[$id] = [
                    'id' => $id,
                    'slug' => $this->string($theater['slug'] ?? null, 191),
                    'name' => $name,
                    'address' => $this->string($theater['address'] ?? null, 255),
                    'city' => $this->string($theater['city'] ?? null, 191),
                    'postal_code' => $this->string($theater['postal_code'] ?? null, 16),
                    'country' => 'FR',
                    'timezone' => 'Europe/Paris',
                    'lat' => is_numeric($theater['latitude'] ?? null) ? $theater['latitude'] : null,
                    'lng' => is_numeric($theater['longitude'] ?? null) ? $theater['longitude'] : null,
                    'website' => $this->cinemaWebsite($theater, $name),
                    'image_url' => $this->imageUrl($image['url'] ?? null),
                    'ticketing_url' => null,
                    'active' => true,
                    'programme_checked_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $stats['theaters']++;
            }
            foreach (array_chunk(array_values($theaterRows), 300) as $rows) {
                DB::table('cinemas')->upsert($rows, ['id'], array_values(array_diff(array_keys($rows[0]), ['id','created_at'])));
            }

            foreach (array_chunk(array_values(array_unique($ids)), 100) as $batch) {
                for ($offset = 0; $offset < $days; $offset++) {
                    $date = CarbonImmutable::now('Europe/Paris')->startOfDay()->addDays($offset)->toDateString();
                    try {
                        $timeline = $this->client->timeline($date, $batch);
                        if (! isset($timeline['theaters']) || ! is_array($timeline['theaters'])) {
                            throw new RuntimeException('MesSéances timeline response has no theaters collection.');
                        }
                        $movieMeta = [];
                        $page = 1;
                        do {
                            $movieCatalog = $this->client->movies($batch, $date, $date, $page);
                            foreach (($movieCatalog['items'] ?? []) as $item) {
                                if (is_array($item) && isset($item['slug'])) {
                                    $movieMeta[(string) $item['slug']] = $item;
                                }
                            }
                            $pageSize = max(1, (int) ($movieCatalog['page_size'] ?? 100));
                            $totalPages = max(1, (int) ceil(((int) ($movieCatalog['total'] ?? count($movieMeta))) / $pageSize));
                            $page++;
                        } while ($page <= $totalPages);

                        $movieRows = [];
                        $showtimeRows = [];
                        foreach (($timeline['theaters'] ?? []) as $theater) {
                            if (! is_array($theater)) continue;
                            $cinemaId = $this->string($theater['id'] ?? null, 64);
                            if ($cinemaId === null) continue;
                            foreach (($theater['showtimes'] ?? []) as $showtime) {
                                if (! is_array($showtime) || ! is_array($showtime['movie'] ?? null)) continue;
                                $movie = $showtime['movie'];
                                $movieId = $this->string($movie['slug'] ?? null, 64);
                                $showtimeId = $this->string($showtime['id'] ?? null, 64);
                                $start = $this->string($showtime['start_time'] ?? null, 64);
                                if ($movieId === null || $showtimeId === null || $start === null) continue;

                                $metadata = $movieMeta[$movieId] ?? [];
                                $movieRows[$movieId] = [
                                    'id' => $movieId,
                                    'title' => $this->string($movie['title'] ?? null, 255) ?? 'Film',
                                    'original_title' => $this->string($movie['original_title'] ?? null, 255),
                                    'year' => isset($metadata['french_release_date']) && preg_match('/^\d{4}/', (string) $metadata['french_release_date']) ? (int) substr($metadata['french_release_date'], 0, 4) : (isset($metadata['release_date']) && preg_match('/^\d{4}/', (string) $metadata['release_date']) ? (int) substr($metadata['release_date'], 0, 4) : null),
                                    'duration_min' => isset($movie['runtime_minutes']) && is_numeric($movie['runtime_minutes']) ? (int) $movie['runtime_minutes'] : null,
                                    'director' => null,
                                    'poster_url' => $this->url($showtime['poster_url'] ?? $metadata['poster_url'] ?? null),
                                    'tmdb_id' => isset($metadata['tmdb_id']) && is_numeric($metadata['tmdb_id']) ? (int) $metadata['tmdb_id'] : null,
                                    'allocine_id' => null,
                                    'genres' => isset($metadata['genres']) ? json_encode(array_slice((array) $metadata['genres'], 0, 10)) : null,
                                    'min_age' => null,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ];

                                try {
                                    $startsAt = CarbonImmutable::parse($start)->setTimezone('Europe/Paris')->format('Y-m-d H:i:s');
                                } catch (Throwable) {
                                    continue;
                                }
                                $language = strtoupper((string) ($showtime['language'] ?? 'UNKNOWN'));
                                $version = preg_match('/^[A-Z0-9_]{1,32}$/', $language) ? $language : 'UNKNOWN';
                                $format = strtoupper((string) ($showtime['format'] ?? 'UNKNOWN'));
                                if (! preg_match('/^[A-Z0-9_]{1,32}$/', $format)) $format = 'UNKNOWN';
                                $stableId = hash('sha256', (string) ($showtime['provider'] ?? 'messeances').':'.$showtimeId);

                                $showtimeRows[$stableId] = [
                                    'id' => $stableId,
                                    'cinema_id' => $cinemaId,
                                    'movie_id' => $movieId,
                                    'starts_at' => $startsAt,
                                    'version' => $version,
                                    'audio_language' => null,
                                    'subtitle_language' => null,
                                    'format' => $format,
                                    'is_3d' => $format === '3D',
                                    'room' => $this->string($showtime['room'] ?? null, 100),
                                    'booking_url' => $this->url($showtime['booking_url'] ?? null),
                                    'source_updated_at' => $this->string($movie['updated_at'] ?? null, 40),
                                    'walk' => 0,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ];
                            }
                        }

                        DB::transaction(function () use ($movieRows, $showtimeRows, $batch, $date) {
                            foreach (array_chunk(array_values($movieRows), 300) as $rows) {
                                DB::table('cinema_movies')->upsert($rows, ['id'], array_values(array_diff(array_keys($rows[0]), ['id','created_at'])));
                            }
                            foreach (array_chunk(array_values($showtimeRows), 300) as $rows) {
                                DB::table('cinema_showtimes')->upsert($rows, ['id'], array_values(array_diff(array_keys($rows[0]), ['id','created_at'])));
                            }
                            // A successful timeline is a complete snapshot for this date and batch.
                            $stale = DB::table('cinema_showtimes')->whereIn('cinema_id', $batch)
                                ->whereBetween('starts_at', [$date.' 00:00:00', $date.' 23:59:59']);
                            if ($showtimeRows !== []) {
                                $stale->whereNotIn('id', array_keys($showtimeRows));
                            }
                            $stale->delete();
                        });
                        $stats['movies'] += count($movieRows);
                        $stats['showtimes'] += count($showtimeRows);
                    } catch (Throwable $e) {
                        $stats['errors']++;
                        Log::warning('MesSéances import failed', ['date' => $date, 'theaters' => $batch, 'error' => $e->getMessage()]);
                    }
                }
            }

            // Only expire past showtimes. Never infer cancellations from an incomplete snapshot.
            $expired = CinemaShowtime::query()
                ->where('starts_at', '<', CarbonImmutable::now('Europe/Paris')->format('Y-m-d H:i:s'))
                ->delete();

            Log::info('MesSéances synchronization completed', $stats + ['expired' => $expired]);
            return $stats;
        });
    }

    /**
     * MesSéances may not expose a website for every theater. Keep a chain-level official domain
     * so CinemaLogos can provide its cached favicon when the theater has no image.
     */
    private function cinemaWebsite(array $theater, string $name): ?string
    {
        $website = $this->url($theater['website'] ?? null);
        if ($website !== null) {
            return $website;
        }

        $name = mb_strtolower($name);
        $brands = [
            'ugc' => 'https://www.ugc.fr',
            'pathé' => 'https://www.pathe.fr',
            'pathe' => 'https://www.pathe.fr',
            'cgr' => 'https://www.cgrcinemas.fr',
            'kinépolis' => 'https://kinepolis.fr',
            'kinepolis' => 'https://kinepolis.fr',
            'méga cgr' => 'https://www.cgrcinemas.fr',
            'méga' => 'https://www.megarama.fr',
            'megarama' => 'https://www.megarama.fr',
            'mk2' => 'https://www.mk2.com',
            'cinéville' => 'https://www.cineville.fr',
            'cineville' => 'https://www.cineville.fr',
        ];

        foreach ($brands as $brand => $url) {
            if (str_contains($name, $brand)) {
                return $url;
            }
        }

        return null;
    }

    /**
     * MesSéances returns PublicImage.url as a root-relative API path
     * (e.g. /api/v1/theaters/ugc/123/image/4), not an absolute URL.
     * Resolve it against the configured MesSéances origin before storing it.
     */
    private function imageUrl(mixed $value): ?string
    {
        $value = $this->string($value, 1000);
        if ($value === null) {
            return null;
        }

        if (str_starts_with($value, '/')) {
            $base = parse_url((string) config('services.messeances.base_url'));
            if (! is_array($base) || ! isset($base['scheme'], $base['host'])) {
                return null;
            }

            $origin = $base['scheme'].'://'.$base['host']
                .(isset($base['port']) ? ':'.$base['port'] : '');
            $value = $origin.$value;
        }

        return $this->url($value);
    }

    private function string(mixed $value, int $max): ?string
    {
        if (! is_scalar($value) || trim((string) $value) === '') return null;
        return mb_substr(trim((string) $value), 0, $max);
    }

    private function url(mixed $value): ?string
    {
        $value = $this->string($value, 1000);
        return $value !== null && filter_var($value, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $value) ? $value : null;
    }
}
