<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A cinema indexed by MesSéances and copied by `cinemas:sync-messeances`.
 *
 * @property string $id
 * @property string|null $slug
 * @property string $name
 * @property string|null $address
 * @property string|null $city
 * @property string|null $postal_code
 * @property string|null $department
 * @property string|null $region
 * @property string|null $country
 * @property string|null $timezone
 * @property float|null $lat
 * @property float|null $lng
 * @property string|null $website
 * @property string|null $image_url
 * @property int|null $screens
 * @property bool|null $art_et_essai
 * @property string|null $ticketing_url
 * @property bool $active
 * @property Carbon|null $programme_checked_at
 * @property string|null $logo_path
 * @property Carbon|null $logo_checked_at
 */
class Cinema extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
            'screens' => 'integer',
            'art_et_essai' => 'boolean',
            'active' => 'boolean',
            'programme_checked_at' => 'datetime',
            'logo_checked_at' => 'datetime',
        ];
    }
}
