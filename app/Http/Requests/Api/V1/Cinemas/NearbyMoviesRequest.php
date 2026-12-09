<?php

namespace App\Http\Requests\Api\V1\Cinemas;

use App\Services\Cinemas\NearbyCinemas;
use Illuminate\Foundation\Http\FormRequest;

class NearbyMoviesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** Latitude of the device. */
            'lat' => ['required', 'numeric', 'between:-90,90'],
            /** Longitude of the device. */
            'lng' => ['required', 'numeric', 'between:-180,180'],
            /** Distance at most, in km (default: 20; 100 at most). */
            'radius_km' => ['sometimes', 'integer', 'min:1', 'max:'.NearbyCinemas::MAX_RADIUS_KM],
        ];
    }

    public function radius(): int
    {
        return (int) $this->validated('radius_km', NearbyCinemas::defaultRadius());
    }
}
