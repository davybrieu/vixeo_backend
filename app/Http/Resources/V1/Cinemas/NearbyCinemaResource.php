<?php

namespace App\Http\Resources\V1\Cinemas;

use App\Models\Cinema;
use App\Models\CinemaMovie;
use App\Models\CinemaShowtime;
use App\Services\Cinemas\CinemaLogos;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A cinema near the place, its distance and its films of the day.
 *
 * @property array{cinema: Cinema, distance_km: float, movies: list<array{movie: CinemaMovie, showtimes: list<CinemaShowtime>}>} $resource
 */
class NearbyCinemaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $cinema = $this->resource['cinema'];

        return [
            'id' => (string) $cinema->id,
            'name' => (string) $cinema->name,
            'address' => $cinema->address === null ? null : (string) $cinema->address,
            'city' => $cinema->city === null ? null : (string) $cinema->city,
            'postal_code' => $cinema->postal_code === null ? null : (string) $cinema->postal_code,
            /** From the place, in km. */
            'distance_km' => (float) $this->resource['distance_km'],
            'lat' => $cinema->lat === null ? null : (float) $cinema->lat,
            'lng' => $cinema->lng === null ? null : (float) $cinema->lng,
            'website' => $cinema->website === null ? null : (string) $cinema->website,
            'ticketing_url' => $cinema->ticketing_url === null ? null : (string) $cinema->ticketing_url,
            /** MesSéances cinema image, or the website icon fallback (`GET /cinema-logos/{id}`). */
            'logo_url' => $cinema->image_url !== null ? (string) $cinema->image_url : (CinemaLogos::maybe($cinema) ? route('v1.cinemas.logo', ['cinema' => $cinema->id]) : null),
            'art_et_essai' => $cinema->art_et_essai === null ? null : (bool) $cinema->art_et_essai,
            'screens' => $cinema->screens === null ? null : (int) $cinema->screens,
            /** In the order of their first showtime. */
            'movies' => NearbyMovieResource::collection($this->resource['movies']),
        ];
    }
}
