<?php

namespace App\Http\Requests\Api\V1\Cinemas;

use App\Services\Cinemas\NearbyCinemas;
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
            /** Distance at most, in km (default: 20; 100 at most). */
            'radius_km' => ['sometimes', 'integer', 'min:1', 'max:'.NearbyCinemas::MAX_RADIUS_KM],
            /** Day of the showtimes, the cinemas' date (default: today, Paris). Today: from now on. */
            'date' => ['sometimes', 'date_format:Y-m-d'],
            /** Only the films of this genre (one of `meta.genres`), and the cinemas that show one. */
            'genre' => ['sometimes', 'nullable', 'string', 'max:100'],
            /** Only these cinemas: their ids, separated by commas (50 at most). */
            'cinemas' => ['sometimes', 'nullable', 'string', 'max:3300', 'regex:/^[A-Za-z0-9_.:-]{1,64}(,[A-Za-z0-9_.:-]{1,64}){0,49}$/'],
            /** Only this film (its TMDb id) and the cinemas that show it: the « Au cinéma » section of a film's page. */
            'tmdb_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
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
        return (string) $this->validated('date', CarbonImmutable::now('Europe/Paris')->toDateString());
    }

    public function genre(): ?string
    {
        $genre = trim((string) $this->validated('genre', ''));

        return $genre === '' ? null : $genre;
    }

    /** @return list<string> */
    public function cinemaIds(): array
    {
        $ids = (string) $this->validated('cinemas', '');

        return $ids === '' ? [] : array_values(array_unique(explode(',', $ids)));
    }

    public function tmdbId(): ?int
    {
        $id = $this->validated('tmdb_id');

        return $id === null ? null : (int) $id;
    }

    public function page(): int
    {
        return (int) $this->validated('page', 1);
    }
}
