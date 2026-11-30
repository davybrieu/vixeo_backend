<?php

namespace App\Http\Requests\Api\V1\Cinemas;

use App\Services\Cinemas\NearbyCinemas;
use App\Services\Cinemas\ShowtimeSync;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class NearbyCinemasRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** Latitude of the place (the device's position or an address). */
            'lat' => ['required', 'numeric', 'between:-90,90'],
            /** Longitude of the place. */
            'lng' => ['required', 'numeric', 'between:-180,180'],
            /** Distance at most, in km (default: the radius copied around each place, 10; 100 at most). */
            'radius_km' => ['sometimes', 'integer', 'min:1', 'max:'.NearbyCinemas::MAX_RADIUS_KM],
            /** Day of the showtimes, the cinemas' date (default: today, Paris). Today: from now on. */
            'date' => ['sometimes', 'date_format:Y-m-d'],
            /** Page of 20 cinemas, the nearest first. */
            'page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function radius(): int
    {
        return (int) $this->validated('radius_km', NearbyCinemas::defaultRadius());
    }

    public function day(): string
    {
        return (string) $this->validated('date', CarbonImmutable::now(ShowtimeSync::timezone())->toDateString());
    }

    public function page(): int
    {
        return (int) $this->validated('page', 1);
    }
}
