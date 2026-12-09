<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MediaType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CreditsRequest;
use App\Http\Requests\Api\V1\FilteredPageRequest;
use App\Http\Requests\Api\V1\PersonCreditsRequest;
use App\Http\Resources\V1\Catalog\CreditsResource;
use App\Http\Resources\V1\Catalog\MediaItemResource;
use App\Http\Resources\V1\Catalog\MovieResource;
use App\Http\Resources\V1\Catalog\PersonResource;
use App\Http\Resources\V1\Catalog\SeasonResource;
use App\Http\Resources\V1\Catalog\ShowResource;
use App\Services\Imdb\ImdbRatings;
use App\Services\Tmdb\TitleCrew;
use App\Services\Tmdb\TitleSummaries;
use App\Services\Tmdb\TmdbCatalog;
use App\Services\Tmdb\TmdbClient;
use App\Services\Tmdb\TmdbFormat as F;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @tags Catalogue
 */
class CatalogTitleController extends Controller
{
    public function __construct(
        private TmdbCatalog $catalog,
        private TitleSummaries $summaries,
        private ImdbRatings $imdb,
        private TmdbClient $tmdb,
    ) {}

    /** Movie details, cast, trailer, age rating and recommendations. */
    public function movie(int $id): MovieResource
    {
        return new MovieResource($this->imdb->attach(MediaType::Movie, $id, $this->summarized($this->catalog->movie($id))));
    }

    /** TV show details, seasons, cast, trailer, age rating and recommendations. */
    public function show(int $id): ShowResource
    {
        return new ShowResource($this->imdb->attach(MediaType::Tv, $id, $this->summarized($this->catalog->show($id))));
    }

    /** Streaming, rental and purchase availability supplied by JustWatch through TMDb. */
    public function watchProviders(Request $request, MediaType $type, int $id): JsonResponse
    {
        $validated = $request->validate(['country' => ['sometimes', 'string', 'size:2', 'alpha']]);
        $country = strtoupper($validated['country'] ?? config('services.tmdb.region', 'FR'));
        $providers = $this->tmdb->get("{$type->value}/{$id}/watch/providers", [], 'details');
        $results = is_array($providers['results'] ?? null) ? $providers['results'] : [];
        $region = $results[$country] ?? null;
        $region = is_array($region) ? $region : [];

        return response()->json([
            'data' => [
                'country' => $country,
                /** JustWatch's page of the title for this country (credit of the data), or null. */
                'link' => F::string($region, 'link'),
                /** @var list<array{provider_id: int, provider_name: string, logo_path: string|null, logo_url: string|null, display_priority: int}> */
                'flatrate' => self::providers($region['flatrate'] ?? null),
                /** @var list<array{provider_id: int, provider_name: string, logo_path: string|null, logo_url: string|null, display_priority: int}> */
                'free' => self::providers($region['free'] ?? null),
                /** @var list<array{provider_id: int, provider_name: string, logo_path: string|null, logo_url: string|null, display_priority: int}> */
                'ads' => self::providers($region['ads'] ?? null),
                /** @var list<array{provider_id: int, provider_name: string, logo_path: string|null, logo_url: string|null, display_priority: int}> */
                'rent' => self::providers($region['rent'] ?? null),
                /** @var list<array{provider_id: int, provider_name: string, logo_path: string|null, logo_url: string|null, display_priority: int}> */
                'buy' => self::providers($region['buy'] ?? null),
                /**
                 * Where else it streams, only when this country has no platform at all (« Streaming
                 * ailleurs » of the apps, developer's request, 01/12/2026): every other country with
                 * a subscription, free or with-ads offer, by country code, each with its platforms
                 * (subscription first, then free, then with ads; each once). Empty otherwise.
                 *
                 * @var list<array{country: string, providers: list<array{provider_id: int, provider_name: string, logo_path: string|null, logo_url: string|null, display_priority: int}>}>
                 */
                'elsewhere' => self::hasOffer($region) ? [] : self::elsewhere($results, $country),
                'source' => 'JustWatch',
            ],
        ]);
    }

    /** The country has a platform of any kind (subscription, free, with ads, rent or buy). */
    private static function hasOffer(array $region): bool
    {
        foreach (['flatrate', 'free', 'ads', 'rent', 'buy'] as $kind) {
            if (self::providers($region[$kind] ?? null) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The other countries where the title streams (subscription, free or with ads), by country
     * code, each with its platforms once: subscription first, then free, then with ads.
     *
     * @param  array<mixed>  $results  TMDb's `results`, by country code
     * @return list<array{country: string, providers: list<array{provider_id: int, provider_name: string, logo_path: string|null, logo_url: string|null, display_priority: int}>}>
     */
    private static function elsewhere(array $results, string $country): array
    {
        $countries = [];
        foreach ($results as $code => $region) {
            if (! is_string($code) || $code === $country || ! is_array($region) || preg_match('/^[A-Z]{2}$/', $code) !== 1) {
                continue;
            }
            $streaming = [];
            foreach (['flatrate', 'free', 'ads'] as $kind) {
                foreach (self::providers($region[$kind] ?? null) as $provider) {
                    $streaming[$provider['provider_id']] ??= $provider;
                }
            }
            if ($streaming !== []) {
                $countries[] = ['country' => $code, 'providers' => array_values($streaming)];
            }
        }
        usort($countries, fn (array $a, array $b) => strcmp($a['country'], $b['country']));

        return $countries;
    }

    /**
     * The platforms of one kind (subscription, rent…), TMDb's order (`display_priority`).
     *
     * @return list<array{provider_id: int, provider_name: string, logo_path: string|null, logo_url: string|null, display_priority: int}>
     */
    private static function providers(mixed $providers): array
    {
        if (! is_array($providers)) {
            return [];
        }
        $list = [];
        foreach ($providers as $provider) {
            if (! is_array($provider) || ! isset($provider['provider_id'])) {
                continue;
            }
            $logo = F::string($provider, 'logo_path');
            $list[] = [
                'provider_id' => (int) $provider['provider_id'],
                'provider_name' => (string) ($provider['provider_name'] ?? ''),
                'logo_path' => $logo,
                'logo_url' => F::image($logo, 'w92'),
                'display_priority' => (int) ($provider['display_priority'] ?? 0),
            ];
        }
        usort($list, fn (array $a, array $b) => $a['display_priority'] <=> $b['display_priority']);

        return $list;
    }

    /**
     * A page of recommendations or similar titles, with logo, summary and IMDb rating; filtered and
     * sorted like the search page (a page may then be short or empty).
     */
    public function recommendations(FilteredPageRequest $request, MediaType $type, int $id): JsonResponse
    {
        $fetch = fn (int $page) => $this->catalog->recommendations($type, $id, $page);
        $page = $request->filtered()
            ? $this->catalog->filteredPages($fetch, $request->titleFilters(), $request->sort(), $request->page())
            : $fetch($request->page());
        $page['results'] = $this->summaries->add($page['results']);

        return response()->json([
            'data' => MediaItemResource::collection($page['results']),
            'meta' => [
                'page' => (int) $page['page'],
                'total_pages' => (int) $page['total_pages'],
                'total_results' => (int) $page['total_results'],
            ],
        ]);
    }

    /** Cast and crew, paginated. */
    public function credits(CreditsRequest $request, MediaType $type, int $id): JsonResponse
    {
        $title = $this->title($type, $id);
        $total = count($request->crew() ? TitleCrew::of($title, $type) : CreditsResource::cast($title, $type));

        return (new CreditsResource($title, $type, $request->page(), $request->crew()))->additional(['meta' => [
            'page' => $request->page(),
            'total_pages' => max(1, (int) ceil($total / CreditsResource::PAGE)),
            'total_results' => $total,
        ]])->response();
    }

    /** A TV season with its episodes and IMDb ratings. */
    public function season(int $id, int $season): SeasonResource
    {
        $data = $this->catalog->season($id, $season);
        $data['episodes'] = $this->imdb->attachToEpisodes($id, $season, array_values((array) ($data['episodes'] ?? [])));

        return new SeasonResource($data);
    }

    /** Biography, best-known titles and filmography for a person. */
    public function person(int $id): PersonResource
    {
        $person = $this->catalog->person($id);
        [$person['movies'], $person['shows']] = $this->summaries->addAndRate(
            $person['movies'],
            $person['shows'],
        );

        return new PersonResource($person);
    }

    /**
     * A page of a person's movies or TV shows, the best known first; filtered (genre, years,
     * rating, voters) and sorted (`popularity`, `rating`, `recent`, `oldest`) like the search page.
     */
    public function personCredits(PersonCreditsRequest $request, int $id): JsonResponse
    {
        $all = $this->catalog->personCredits($id, $request->mediaType());
        $filters = $request->titleFilters();
        if (! $filters->isEmpty() || $request->sort() !== null) {
            $all = $this->catalog->filterAndSort($all, $filters, $request->sort(), ratingsOnly: true);
        }
        $size = TmdbCatalog::PERSON_PAGE;
        $page = $request->page();
        $titles = $this->summaries->ratings(array_slice($all, ($page - 1) * $size, $size));

        return response()->json([
            'data' => MediaItemResource::collection($titles),
            'meta' => [
                'page' => $page,
                'total_pages' => max(1, (int) ceil(count($all) / $size)),
                'total_results' => count($all),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function title(MediaType $type, int $id): array
    {
        return $type === MediaType::Movie ? $this->catalog->movie($id) : $this->catalog->show($id);
    }

    /** Add logo, poster and summary to recommendation cards. @param array<string, mixed> $title */
    private function summarized(array $title): array
    {
        $title['recommended'] = $this->summaries->add($title['recommended']);

        return $title;
    }
}
