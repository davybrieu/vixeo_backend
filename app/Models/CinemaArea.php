<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A place whose showtimes are copied (docs/cinemas.md, scope `nearby`): a point of a grid of about
 * 2 km the apps looked for cinemas around, never linked to an account.
 *
 * @property int $id
 * @property float $lat
 * @property float $lng
 * @property Carbon|null $requested_at the last time an app looked around it
 * @property Carbon|null $cinemas_checked_at its cinemas last read from API Cinéma
 * @property int $cinemas_offset
 * @property int|null $walk the walk of its showtimes in progress (null: none)
 * @property string|null $walk_from first moment of the walk (the cinemas' clock, « 2026-11-30T21:15 »)
 * @property string|null $walk_to day after its last day (« 2026-12-07 »)
 * @property string|null $cursor API Cinéma's cursor of the walk
 * @property Carbon|null $completed_at its last walk's end (null: never copied)
 */
class CinemaArea extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
            'requested_at' => 'datetime',
            'cinemas_checked_at' => 'datetime',
            'cinemas_offset' => 'integer',
            'walk' => 'integer',
            'completed_at' => 'datetime',
        ];
    }
}
