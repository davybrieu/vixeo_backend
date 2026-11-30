<?php

namespace App\Http\Resources\V1\Catalog;

use App\Enums\MediaType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ratings of a title on other sites, from MDBList (docs/notes.md). Each value is on its site's
 * scale; null when the site has no rating for the title. `votes`: the number of votes of each
 * site (null when unknown); `links`: the title's page on each site (null: none known).
 *
 * @property array{type: MediaType, id: int, ratings: array<string, int|float|null>, votes?: array<string, int|null>, links?: array<string, string|null>} $resource
 */
class TitleRatingsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $r = $this->resource['ratings'];
        $votes = (array) ($this->resource['votes'] ?? []);
        $links = (array) ($this->resource['links'] ?? []);
        $count = fn (string $source): ?int => isset($votes[$source]) ? (int) $votes[$source] : null;
        $link = fn (string $source): ?string => isset($links[$source]) ? (string) $links[$source] : null;
        $float = fn (string $source): ?float => isset($r[$source]) ? (float) $r[$source] : null;
        $int = fn (string $source): ?int => isset($r[$source]) ? (int) $r[$source] : null;

        return [
            /** @var MediaType */
            'type' => $this->resource['type'],
            /** TMDb id. */
            'id' => (int) $this->resource['id'],
            /** IMDb, out of 10. */
            'imdb' => $float('imdb'),
            /** TMDb, out of 10. */
            'tmdb' => $float('tmdb'),
            /** Trakt, out of 100. */
            'trakt' => $int('trakt'),
            /** Letterboxd, out of 5 (movies). */
            'letterboxd' => $float('letterboxd'),
            /** Rotten Tomatoes critics (Tomatometer), percentage. */
            'tomatoes' => $int('tomatoes'),
            /** Rotten Tomatoes audience (Popcornmeter), percentage. */
            'audience' => $int('audience'),
            /** Metacritic, out of 100. */
            'metacritic' => $int('metacritic'),
            /** MyAnimeList, out of 10 (anime). */
            'mal' => $float('mal'),
            /** Number of votes of each site, null when MDBList doesn't know it. */
            'votes' => [
                'imdb' => $count('imdb'),
                'tmdb' => $count('tmdb'),
                'trakt' => $count('trakt'),
                'letterboxd' => $count('letterboxd'),
                'tomatoes' => $count('tomatoes'),
                'audience' => $count('audience'),
                'metacritic' => $count('metacritic'),
                'mal' => $count('mal'),
            ],
            /** The title's page on each site (https), opened from « Notes »; null when none is known. */
            'links' => [
                'imdb' => $link('imdb'),
                'tmdb' => $link('tmdb'),
                'trakt' => $link('trakt'),
                'letterboxd' => $link('letterboxd'),
                'tomatoes' => $link('tomatoes'),
                'audience' => $link('audience'),
                'metacritic' => $link('metacritic'),
                'mal' => $link('mal'),
            ],
        ];
    }
}
