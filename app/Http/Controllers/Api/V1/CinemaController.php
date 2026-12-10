<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Cinemas\CinemaPlacesRequest;
use App\Http\Requests\Api\V1\Cinemas\NearbyCinemasRequest;
use App\Http\Requests\Api\V1\Cinemas\NearbyMoviesRequest;
use App\Http\Resources\V1\Cinemas\CinemaPlaceResource;
use App\Http\Resources\V1\Cinemas\NearbyCinemaResource;
use App\Models\Cinema;
use App\Models\CinemaShowtime;
use App\Services\Cinemas\Geocoding;
use App\Services\Cinemas\NearbyCinemas;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Cinemas near a place and their showtimes: MesSéances data copied by `cinemas:sync-messeances`.
 * The app never calls MesSéances nor the geocoding.
 *
 * @tags Cinémas
 */
class CinemaController extends Controller
{
    /**
     * The cinemas near a place that show something on a day, the nearest first (20 per page),
     * each with its films and their showtimes (versions VF, VO, VOSTFR, VF_SME, VFSTF…, formats
     * IMAX, 3D, 4DX…). Today: from now on. Filters: a genre, some cinemas, a film (`tmdb_id`).
     */
    public function nearby(NearbyCinemasRequest $request, NearbyCinemas $nearby): AnonymousResourceCollection
    {
        $result = $nearby->find(
            (float) $request->validated('lat'),
            (float) $request->validated('lng'),
            $request->radius(),
            $request->day(),
            $request->page(),
            $request->genre(),
            $request->cinemaIds(),
            $request->tmdbId(),
        );
        $syncedAt = CinemaShowtime::query()->max('updated_at');

        return NearbyCinemaResource::collection($result['cinemas'])->additional([
            'meta' => [
                'page' => $result['page'],
                'total_pages' => (int) $result['total_pages'],
                'total_results' => $result['total_results'],
                'date' => $request->day(),
                'radius_km' => $request->radius(),
                /**
                 * The genres of the films shown within the radius that day, for a filter (page 1 only, else null).
                 *
                 * @var list<string>|null
                 */
                'genres' => $result['genres'],
                /**
                 * With `tmdb_id`: the days (`Y-m-d`, today and the 6 after it) when this film is shown
                 * within the radius, whatever `date` (the day tabs of its « Au cinéma » section); else null.
                 *
                 * @var list<string>|null
                 */
                'dates' => $result['dates'],
                /** When the showtimes were last copied from MesSéances (null: never). */
                'synced_at' => $syncedAt === null ? null : CarbonImmutable::parse((string) $syncedAt, (string) config('app.timezone'))->toIso8601String(),
                /** Vixeo has cinemas (MesSéances was copied at least once). */
                'available' => Cinema::query()->exists(),
                /** Kept for the apps of before: the whole country is copied, never a place first. */
                'syncing' => false,
            ],
        ]);
    }

    /**
     * The films shown near a place from now to the end of the week (today and the 6 days after it)
     * that the catalog knows, those shown by the most cinemas first (40 at most): the « Au cinéma près de chez vous » row of the apps' home, which then asks
     * `/catalog/titles` for their cards.
     */
    public function movies(NearbyMoviesRequest $request, NearbyCinemas $nearby): JsonResponse
    {
        $movies = $nearby->movies(
            (float) $request->validated('lat'),
            (float) $request->validated('lng'),
            $request->radius(),
        );

        return response()->json([
            /** @var list<array{tmdb_id: int, title: string, cinemas_count: int, showtimes_count: int, next_showtime: string}> */
            'data' => $movies,
            'meta' => ['radius_km' => $request->radius()],
        ]);
    }

    /**
     * Towns and addresses matching a text (the Géoplateforme's geocoding), to look for cinemas
     * around one of them.
     */
    public function places(CinemaPlacesRequest $request, Geocoding $geocoding): AnonymousResourceCollection
    {
        $places = $geocoding->search($request->search());
        abort_if($places === null, 503, __('Address search is unavailable for the moment.'));

        return CinemaPlaceResource::collection($places);
    }
}
