<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A showtime imported from MesSéances (docs/cinemas.md): [starts_at] is stored in Europe/Paris wall-clock time.
 *
 * @property string $id
 * @property string $cinema_id
 * @property string $movie_id
 * @property Carbon $starts_at
 * @property string $version VF, VO, VOST, VFST, DUB or UNKNOWN
 * @property string|null $audio_language
 * @property string|null $subtitle_language
 * @property string $format 2D, 3D, IMAX, 4DX, DOLBY, SCREENX, RPX, XD, PLF or UNKNOWN
 * @property bool $is_3d
 * @property string|null $room
 * @property string|null $booking_url
 * @property string|null $source_updated_at
 * @property int $walk
 */
class CinemaShowtime extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'is_3d' => 'boolean',
            'walk' => 'integer',
        ];
    }
}
