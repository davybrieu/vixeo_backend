<?php

namespace App\Http\Resources\V1\Cinemas;

use App\Models\Cinema;
use App\Models\CinemaMovie;
use App\Models\CinemaShowtime;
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
            /** Google's favicon for the real website domain, when MesSéances or a booking URL provided one. */
            'logo_url' => $this->faviconUrl($cinema->website),
            'art_et_essai' => $cinema->art_et_essai === null ? null : (bool) $cinema->art_et_essai,
            'screens' => $cinema->screens === null ? null : (int) $cinema->screens,
            /** In the order of their first showtime. */
            'movies' => NearbyMovieResource::collection($this->resource['movies']),
        ];
    }

    private function faviconUrl(?string $website): ?string
    {
        $host = $website === null ? null : parse_url($website, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        $labels = explode('.', strtolower($host));
        $suffix = implode('.', array_slice($labels, -2));
        $compoundSuffixes = ['co.uk', 'org.uk', 'gov.uk', 'ac.uk', 'com.au', 'net.au', 'org.au', 'co.nz', 'org.nz', 'com.br', 'com.cn', 'com.sg', 'com.tr', 'co.jp', 'co.in'];
        $domainLabels = in_array($suffix, $compoundSuffixes, true) ? 3 : 2;
        $domain = implode('.', array_slice($labels, -$domainLabels));

        return 'https://www.google.com/s2/favicons?'.http_build_query([
            'domain' => $domain,
            'sz' => 128,
        ]);
    }
}
