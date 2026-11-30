<?php

namespace App\Services\Cinemas;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Towns and addresses for the cinemas near a place (docs/cinemas.md): the Géoplateforme's
 * geocoding (IGN, the national address base), free and without a key. The app never calls it.
 * Answers kept a day.
 */
class Geocoding
{
    public const LIMIT = 6;

    /**
     * Places matching [query], the best first; null when the service doesn't answer.
     *
     * @return list<array{label: string, city: string|null, postcode: string|null, context: string|null, type: string|null, lat: float, lng: float}>|null
     */
    public function search(string $query): ?array
    {
        $key = 'geocoding:search:'.sha1(mb_strtolower($query));
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::baseUrl(rtrim((string) config('services.geocoding.base_url'), '/'))
                ->acceptJson()
                ->timeout(8)
                ->get('search', ['q' => $query, 'limit' => self::LIMIT, 'autocomplete' => 1]);
        } catch (ConnectionException) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }

        $places = [];
        foreach ((array) $response->json('features', []) as $feature) {
            $place = is_array($feature) ? self::place($feature) : null;
            if ($place !== null) {
                $places[] = $place;
            }
        }
        Cache::put($key, $places, now()->addDay());

        return $places;
    }

    /**
     * A GeoJSON feature of the geocoding → a place.
     *
     * @param  array<string, mixed>  $feature
     * @return array{label: string, city: string|null, postcode: string|null, context: string|null, type: string|null, lat: float, lng: float}|null
     */
    public static function place(array $feature): ?array
    {
        $properties = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
        $coordinates = is_array($feature['geometry'] ?? null) ? ($feature['geometry']['coordinates'] ?? null) : null;
        $label = $properties['label'] ?? null;
        if (! is_string($label) || $label === '' || ! is_array($coordinates)
            || ! is_numeric($coordinates[0] ?? null) || ! is_numeric($coordinates[1] ?? null)) {
            return null;
        }
        $text = fn (string $key) => is_string($properties[$key] ?? null) && $properties[$key] !== '' ? $properties[$key] : null;

        return [
            'label' => $label,
            'city' => $text('city'),
            'postcode' => $text('postcode'),
            'context' => $text('context'),
            'type' => $text('type'),
            'lat' => (float) $coordinates[1],
            'lng' => (float) $coordinates[0],
        ];
    }
}
