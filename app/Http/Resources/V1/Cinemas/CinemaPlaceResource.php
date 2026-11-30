<?php

namespace App\Http\Resources\V1\Cinemas;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A town or an address found by the geocoding.
 *
 * @property array{label: string, city: string|null, postcode: string|null, context: string|null, type: string|null, lat: float, lng: float} $resource
 */
class CinemaPlaceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $place = $this->resource;

        return [
            /** « 12 Rue de la Paix 75002 Paris », « Lyon ». */
            'label' => (string) $place['label'],
            'city' => $place['city'] === null ? null : (string) $place['city'],
            'postcode' => $place['postcode'] === null ? null : (string) $place['postcode'],
            /** Department and region (« 75, Paris, Île-de-France »). */
            'context' => $place['context'] === null ? null : (string) $place['context'],
            /** housenumber, street, locality or municipality. */
            'type' => $place['type'] === null ? null : (string) $place['type'],
            'lat' => (float) $place['lat'],
            'lng' => (float) $place['lng'],
        ];
    }
}
