<?php

namespace App\Http\Resources\V1\Cinemas;

use App\Models\CinemaMovie;
use App\Models\CinemaShowtime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A film of a cinema and its showtimes of the day.
 *
 * @property array{movie: CinemaMovie, showtimes: list<CinemaShowtime>} $resource
 */
class NearbyMovieResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $movie = $this->resource['movie'];

        return [
            'id' => (string) $movie->id,
            'title' => (string) $movie->title,
            'original_title' => $movie->original_title === null ? null : (string) $movie->original_title,
            'year' => $movie->year === null ? null : (int) $movie->year,
            'duration_min' => $movie->duration_min === null ? null : (int) $movie->duration_min,
            'director' => $movie->director === null ? null : (string) $movie->director,
            'poster_url' => $movie->poster_url === null ? null : (string) $movie->poster_url,
            /** The film in the catalog (`/catalog/movie/{id}`), when MesSéances confirms its TMDb identity. */
            'tmdb_id' => $movie->tmdb_id === null ? null : (int) $movie->tmdb_id,
            /** @var list<string> */
            'genres' => array_values(array_map('strval', $movie->genres ?? [])),
            'min_age' => $movie->min_age === null ? null : (int) $movie->min_age,
            /** In the order of their time. */
            'showtimes' => CinemaShowtimeResource::collection($this->resource['showtimes']),
        ];
    }
}
