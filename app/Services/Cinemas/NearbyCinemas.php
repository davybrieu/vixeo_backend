<?php

namespace App\Services\Cinemas;

use App\Models\Cinema;
use App\Models\CinemaMovie;
use App\Models\CinemaShowtime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The cinemas near a place that show something on a day (docs/cinemas.md), the nearest first, 20
 * per page, each with its films and their showtimes: read from the copy of `cinemas:sync`, never
 * from API Cinéma (whose quota is kept for the sync). A fixed number of queries per page.
 */
class NearbyCinemas
{
    public const PER_PAGE = 20;

    /** Without a sync around places (scope `country`): the distance by default. */
    public const DEFAULT_RADIUS_KM = 20;

    public const MAX_RADIUS_KM = 100;

    private const EARTH_KM = 6371.0;

    /** The distance by default: the radius copied around each place (scope `nearby`), else 20 km. */
    public static function defaultRadius(): int
    {
        return ShowtimeSync::scope() === 'nearby' ? ShowtimeSync::radiusKm() : self::DEFAULT_RADIUS_KM;
    }

    /**
     * @return array{
     *     cinemas: list<array{cinema: Cinema, distance_km: float, movies: list<array{movie: CinemaMovie, showtimes: list<CinemaShowtime>}>}>,
     *     page: int,
     *     total_pages: int,
     *     total_results: int,
     * }
     */
    public function find(float $lat, float $lng, int $radiusKm, string $date, int $page): array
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
                $distances[$candidate->id] = $distance;
            }
        }
        asort($distances);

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
                if (! $movie instanceof CinemaMovie) {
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
        ];
    }

    /**
     * The showtimes of [date] (the cinemas' wall clock): the whole day, from now on for today.
     *
     * @return array{0: string, 1: string}
     */
    public static function window(string $date): array
    {
        $now = CarbonImmutable::now(ShowtimeSync::timezone());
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
