<?php

namespace App\Services\Cinemas;

use App\Models\CinemaArea;

/**
 * The places whose showtimes are copied (scope `nearby`, docs/cinemas.md): each look for cinemas
 * around a point records it, on a grid of about 2 km (two looks a street apart share a place), and
 * the sync copies the showtimes around the places looked at in the last [ACTIVE_DAYS] days.
 */
class CinemaAreas
{
    /** The grid, in degrees (about 2.2 km of latitude, 1.5 km of longitude in France). */
    public const GRID = 0.02;

    /** A place nobody looked at for this many days is no longer copied. */
    public const ACTIVE_DAYS = 14;

    /**
     * The point of the grid nearest to a place.
     *
     * @return array{0: float, 1: float}
     */
    public static function center(float $lat, float $lng): array
    {
        return [
            round(round($lat / self::GRID) * self::GRID, 4),
            round(round($lng / self::GRID) * self::GRID, 4),
        ];
    }

    /** Records a look around a point: its place (created when new). */
    public function touch(float $lat, float $lng): CinemaArea
    {
        [$lat, $lng] = self::center($lat, $lng);
        $area = CinemaArea::query()->where('lat', $lat)->where('lng', $lng)->first()
            ?? CinemaArea::query()->createOrFirst(['lat' => $lat, 'lng' => $lng], ['requested_at' => now()]);
        // At most one write an hour for a place looked at often.
        if ($area->requested_at === null || $area->requested_at->lt(now()->subHour())) {
            $area->forceFill(['requested_at' => now()])->save();
        }

        return $area;
    }
}
