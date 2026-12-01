<?php

namespace App\Http\Resources\V1\Catalog;

use App\Enums\MediaType;
use App\Services\TitleArtworks;
use App\Services\Tmdb\TmdbFormat as F;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Movie or TV show summary (home rows, lists, search, recommendations, filmography).
 *
 * @property array<string, mixed> $resource TMDb data
 */
class MediaItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $r = (array) $this->resource;
        $type = F::mediaType($r['media_type'] ?? null);
        $movie = $type === MediaType::Movie;
        $date = F::string($r, $movie ? 'release_date' : 'first_air_date');
        $poster = F::string($r, 'poster_path');
        $backdrop = F::string($r, 'backdrop_path');
        $logo = is_array($r['logo'] ?? null) ? $r['logo'] : null;
        // The images the active profile chose for this title (TitleArtworks).
        $chosen = TitleArtworks::chosen($request, $type, (int) $r['id']);
        if ($chosen !== null) {
            $poster = $chosen['poster'] ?? $poster;
            $backdrop = $chosen['backdrop'] ?? $backdrop;
            $logo = $chosen['logo'] !== null ? ['path' => $chosen['logo'], 'aspect_ratio' => $chosen['logo_aspect_ratio']] : $logo;
        }
        $summary = is_array($r['summary'] ?? null) ? $r['summary'] : null;

        return [
            /** TMDb id. */
            'id' => (int) $r['id'],
            'type' => $type,
            'title' => (string) F::string($r, $movie ? 'title' : 'name'),
            'original_title' => F::string($r, $movie ? 'original_title' : 'original_name'),
            'overview' => F::string($r, 'overview'),
            /** Release date (movie) or first air date (TV show), YYYY-MM-DD. */
            'date' => $date,
            'year' => F::year($date),
            /** Average rating out of 10. */
            'vote_average' => F::float($r, 'vote_average'),
            /**
             * IMDb's and TMDb's ratings with their votes, given with the summary (home, search,
             * recommendations, `catalog/titles`); null elsewhere: the apps show `vote_average`.
             */
            'ratings' => array_key_exists('imdb_rating', $r) ? new RatingsResource($r) : null,
            /** @var list<int> */
            'genre_ids' => F::ints($r, 'genre_ids'),
            'poster_path' => $poster,
            /** Poster, w342. Other sizes: the same URL with another TMDb size (w185, w500, w780, original). */
            'poster_url' => F::image($poster, 'w342'),
            'backdrop_path' => $backdrop,
            /** Backdrop, w1280. */
            'backdrop_url' => F::image($backdrop, 'w1280'),
            /** Title logo (transparent PNG, w500). Home and search only: null elsewhere (the title page has it) or when TMDb has none. */
            'logo_url' => F::image(isset($logo['path']) ? (string) $logo['path'] : null, 'w500'),
            /** Logo width / height. */
            'logo_aspect_ratio' => isset($logo['aspect_ratio']) ? (float) $logo['aspect_ratio'] : null,
            /**
             * Length, genres and age rating, so that the hero shows them at once. Home and search
             * only; null elsewhere (the title page has them).
             */
            'summary' => $summary === null ? null : [
                /** Movie length in minutes (null when unknown). */
                'runtime' => isset($summary['runtime']) ? (int) $summary['runtime'] : null,
                /** TV show: number of seasons (null when unknown). */
                'number_of_seasons' => isset($summary['number_of_seasons']) ? (int) $summary['number_of_seasons'] : null,
                /**
                 * Genre names, in French.
                 *
                 * @var list<string>
                 */
                'genres' => array_values(array_map(strval(...), (array) ($summary['genres'] ?? []))),
                /** Minimum age (0 = all audiences), null when unknown. */
                'age_rating' => isset($summary['age_rating']) ? (int) $summary['age_rating'] : null,
            ],
            /**
             * In a person's filmography: what they did on it, in French, the most important first
             * (« Interprétation », « Réalisation », « Scénario »…); empty elsewhere.
             *
             * @var list<string>
             */
            'jobs' => array_values(array_map(strval(...), (array) ($r['person_jobs'] ?? []))),
            /** In a person's filmography: the character they play, when they act in it. */
            'character' => isset($r['person_jobs']) ? F::string($r, 'character') : null,
        ];
    }
}
