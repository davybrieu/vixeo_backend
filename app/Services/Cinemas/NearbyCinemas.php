<?php

namespace App\Services\Cinemas;

use App\Models\Cinema;
use App\Models\CinemaMovie;
use App\Models\CinemaShowtime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The cinemas near a place that show something on a day (docs/cinemas.md), the nearest first, 20
 * per page, each with its films and their showtimes: read from the local MesSéances snapshot. A fixed number
 * of queries per page.
 */
class NearbyCinemas
{
    public const PER_PAGE = 20;

    /** Default radius around the selected location. */
    public const DEFAULT_RADIUS_KM = 20;

    public const MAX_RADIUS_KM = 100;

    private const EARTH_KM = 6371.0;

    /** The radius used by the local read model. */
    public static function defaultRadius(): int
    {
        return self::DEFAULT_RADIUS_KM;
    }

    /**
     * [genre]: only the films of this genre (and the cinemas that show one); [cinemaIds]: only these
     * cinemas. `genres`: the genres of the films shown within the radius that day (page 1 only,
     * whatever the filters), for the apps' filter.
     *
     * @param  list<string>  $cinemaIds
     * @return array{
     *     cinemas: list<array{cinema: Cinema, distance_km: float, movies: list<array{movie: CinemaMovie, showtimes: list<CinemaShowtime>}>}>,
     *     page: int,
     *     total_pages: int,
     *     total_results: int,
     *     genres: list<string>|null,
     * }
     */
    public function find(float $lat, float $lng, int $radiusKm, string $date, int $page, ?string $genre = null, array $cinemaIds = []): array
    {
        [$from, $to] = self::window($date);

        // A box around the place first (indexed), then the true distance.
        $dLat = $radiusKm / 111.32;
        $dLng = $radiusKm / max(0.01, 111.32 * cos(deg2rad($lat)));
        $candidates = Cinema::query()
            ->where('active', true)
            ->whereBetween('lat', [$lat - $dLat, $lat + $dLat])
            ->whereBetween('lng', [$lng - $dLng, $lng + $dLng])
            ->whereExists(fn ($query) => $query->select(DB::raw(1))
                ->from('cinema_showtimes')
                ->whereColumn('cinema_showtimes.cinema_id', 'cinemas.id')
                ->whereBetween('starts_at', [$from, $to]))
            ->get(['id', 'lat', 'lng']);

        $distances = [];
        foreach ($candidates as $candidate) {
            $distance = self::distance($lat, $lng, (float) $candidate->lat, (float) $candidate->lng);
            if ($distance <= $radiusKm) {
                $distances[(string) $candidate->id] = $distance;
            }
        }
        asort($distances);
        $genres = null;
        if ($page === 1 || $genre !== null) {
            [$genres, $showing] = $this->genres(array_keys($distances), $from, $to, $genre);
            if ($genre !== null) {
                $distances = array_intersect_key($distances, array_flip($showing));
            }
        }
        if ($cinemaIds !== []) {
            $distances = array_intersect_key($distances, array_flip($cinemaIds));
        }

        $total = count($distances);
        $ids = array_slice(array_keys($distances), ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $cinemas = Cinema::query()->whereIn('id', $ids)->get()->keyBy('id');
        $showtimes = $ids === [] ? collect() : CinemaShowtime::query()
            ->whereIn('cinema_id', $ids)
            ->whereBetween('starts_at', [$from, $to])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();
        $movies = CinemaMovie::query()->whereIn('id', $showtimes->pluck('movie_id')->unique()->values())->get()->keyBy('id');

        $result = [];
        foreach ($ids as $id) {
            $cinema = $cinemas->get($id);
            if (! $cinema instanceof Cinema) {
                continue;
            }
            // Its films in the order of their first showtime.
            $byMovie = [];
            foreach ($showtimes->where('cinema_id', $id) as $showtime) {
                $movie = $movies->get($showtime->movie_id);
                if (! $movie instanceof CinemaMovie || ($genre !== null && ! in_array($genre, $movie->genres ?? [], true))) {
                    continue;
                }
                $byMovie[$movie->id] ??= ['movie' => $movie, 'showtimes' => []];
                $byMovie[$movie->id]['showtimes'][] = $showtime;
            }
            if ($byMovie === []) {
                continue;
            }
            $result[] = [
                'cinema' => $cinema,
                'distance_km' => round($distances[$id], 1),
                'movies' => array_values($byMovie),
            ];
        }

        return [
            'cinemas' => $result,
            'page' => $page,
            'total_pages' => max(1, (int) ceil($total / self::PER_PAGE)),
            'total_results' => $total,
            'genres' => $genres,
        ];
    }

    /**
     * The genres of the films [cinemaIds] show in the window (alphabetical order), and the cinemas
     * that show a film of [genre].
     *
     * @param  list<string>  $cinemaIds
     * @return array{0: list<string>, 1: list<string>}
     */
    private function genres(array $cinemaIds, string $from, string $to, ?string $genre): array
    {
        if ($cinemaIds === []) {
            return [[], []];
        }
        $pairs = DB::table('cinema_showtimes')
            ->whereIn('cinema_id', $cinemaIds)
            ->whereBetween('starts_at', [$from, $to])
            ->distinct()
            ->get(['cinema_id', 'movie_id']);
        $genresOf = [];
        foreach ($pairs->pluck('movie_id')->unique()->chunk(500) as $chunk) {
            foreach (CinemaMovie::query()->whereIn('id', $chunk->values())->get(['id', 'genres']) as $movie) {
                $genresOf[(string) $movie->id] = array_values(array_filter($movie->genres ?? [], 'is_string'));
            }
        }

        $all = [];
        $showing = [];
        foreach ($pairs as $pair) {
            $list = $genresOf[(string) $pair->movie_id] ?? [];
            foreach ($list as $name) {
                $all[$name] = true;
            }
            if ($genre !== null && in_array($genre, $list, true)) {
                $showing[(string) $pair->cinema_id] = true;
            }
        }
        $all = array_keys($all);
        class_exists(\Collator::class) ? (new \Collator('fr_FR'))->sort($all) : sort($all);

        return [array_values($all), array_keys($showing)];
    }

    /**
     * The showtimes of [date] (the cinemas' wall clock): the whole day, from now on for today.
     *
     * @return array{0: string, 1: string}
     */
    public static function window(string $date): array
    {
        $now = CarbonImmutable::now('Europe/Paris');
        $from = $date === $now->toDateString() ? $now->format('Y-m-d H:i:00') : $date.' 00:00:00';

        return [$from, $date.' 23:59:59'];
    }

    /** Great-circle distance in km. */
    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_KM * asin(min(1.0, sqrt($a)));
    }
}
