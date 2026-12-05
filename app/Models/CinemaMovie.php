<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A film shown in cinemas, as MesSéances names it (docs/cinemas.md); [tmdb_id] links it to the
 * catalog when API Cinéma knows it.
 *
 * @property string $id
 * @property string $title
 * @property string|null $original_title
 * @property int|null $year
 * @property int|null $duration_min
 * @property string|null $director
 * @property string|null $poster_url
 * @property int|null $tmdb_id
 * @property string|null $allocine_id
 * @property list<string>|null $genres
 * @property int|null $min_age
 */
class CinemaMovie extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'duration_min' => 'integer',
            'tmdb_id' => 'integer',
            'genres' => 'array',
            'min_age' => 'integer',
        ];
    }
}
