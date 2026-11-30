<?php

namespace App\Http\Resources\V1\Catalog;

use App\Enums\MediaType;
use App\Services\TitleArtworks;
use App\Services\Tmdb\TitleCrew;
use App\Services\Tmdb\TmdbFormat as F;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Movie page.
 *
 * @property array<string, mixed> $resource TMDb data
 */
class MovieResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $r = (array) $this->resource;
        $date = F::string($r, 'release_date');
        $certification = F::certification($r);
        $trailer = F::trailer($r);
        $credits = F::array($r, 'credits');
        $directors = F::directors($r);
        $poster = F::string($r, 'poster_path');
        $backdrop = F::string($r, 'backdrop_path');
        $logo = F::logo($r);
        $textless = F::textlessBackdrop($r);
        // The images the active profile chose for this title (TitleArtworks): its backdrop is the
        // one under the logo too.
        $chosen = TitleArtworks::chosen($request, MediaType::Movie, (int) $r['id']);
        if ($chosen !== null) {
            $poster = $chosen['poster'] ?? $poster;
            $backdrop = $chosen['backdrop'] ?? $backdrop;
            $textless = $chosen['backdrop'] ?? $textless;
            $logo = $chosen['logo'] !== null ? ['path' => $chosen['logo'], 'aspect_ratio' => $chosen['logo_aspect_ratio']] : $logo;
        }

        return [
            'id' => (int) $r['id'],
            'type' => MediaType::Movie,
            'title' => (string) F::string($r, 'title'),
            'original_title' => F::string($r, 'original_title'),
            'original_language' => F::string($r, 'original_language'),
            'tagline' => F::string($r, 'tagline'),
            'overview' => F::string($r, 'overview'),
            'release_date' => $date,
            'year' => F::year($date),
            /** Duration in minutes. */
            'runtime' => F::int($r, 'runtime'),
            /** "Released", "Post Production"… */
            'status' => F::string($r, 'status'),
            'genres' => GenreResource::collection(F::array($r, 'genres')),
            'vote_average' => F::float($r, 'vote_average'),
            'vote_count' => (int) ($r['vote_count'] ?? 0),
            /** IMDb's and TMDb's ratings with their votes (docs/notes.md): the apps show IMDb's, else TMDb's. */
            'ratings' => new RatingsResource($r),
            /** Raw certification, French if available, else American ("12", "PG-13"). */
            'certification' => $certification,
            /** Minimum age derived from the certification (0 = all audiences). Null if unknown. */
            'age_rating' => F::ageRating($certification),
            'imdb_id' => F::string($r, 'imdb_id'),
            'poster_path' => $poster,
            'poster_url' => F::image($poster, 'w500'),
            'backdrop_path' => $backdrop,
            'backdrop_url' => F::image($backdrop, 'w1280'),
            /** Title logo (transparent PNG, w500), French if available. Null: write the title. */
            'logo_path' => $logo['path'] ?? null,
            'logo_url' => F::image($logo['path'] ?? null, 'w500'),
            /** Logo width / height, to size it before it loads. */
            'logo_aspect_ratio' => isset($logo['aspect_ratio']) ? (float) $logo['aspect_ratio'] : null,
            /** Backdrop without text (to show under the logo), w1280. Null: use `backdrop_url`. */
            'textless_backdrop_path' => $textless,
            'textless_backdrop_url' => F::image($textless, 'w1280'),
            'trailer' => $trailer !== null ? new VideoResource($trailer) : null,
            /** « Bandes-annonces »: every trailer and teaser on YouTube (20 at most), the best first. */
            'trailers' => VideoResource::collection(array_slice(F::trailers($r), 0, 20)),
            'directors' => CrewResource::collection($directors),
            /** « Équipe technique »: everyone but the actors (20 max), their jobs in French, the most important first. */
            'crew' => CrewMemberResource::collection(array_slice(TitleCrew::of($r, MediaType::Movie), 0, 20)),
            /** Main cast (20 max), in billing order. */
            'cast' => CastResource::collection(array_slice(F::array($credits, 'cast'), 0, 20)),
            /** Everyone of « Distribution » (its « Voir tout »). */
            'cast_count' => count(F::array($credits, 'cast')),
            /** Everyone of « Équipe technique » (its « Voir tout »). */
            'crew_count' => count(TitleCrew::of($r, MediaType::Movie)),
            /** "Vous pourriez aussi aimer". */
            'recommended' => MediaItemResource::collection(F::array($r, 'recommended')),
            /** « Vous pourriez aussi aimer » in all (its « Voir tout »). */
            'recommended_count' => (int) ($r['recommended_total'] ?? count(F::array($r, 'recommended'))),
            /** The title's page on the site, sent by « Partager » (opened by the Android app). */
            'share_url' => config('vixeo.app_url').'/title/'.MediaType::Movie->value.'/'.(int) $r['id'],
        ];
    }
}
