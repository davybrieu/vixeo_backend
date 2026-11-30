<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Cinemas\CinemaPlacesRequest;
use App\Http\Requests\Api\V1\Cinemas\NearbyCinemasRequest;
use App\Http\Resources\V1\Cinemas\CinemaPlaceResource;
use App\Http\Resources\V1\Cinemas\NearbyCinemaResource;
use App\Jobs\SyncCinemas;
use App\Models\Cinema;
use App\Models\CinemaShowtime;
use App\Services\Cinemas\ApiCinema;
use App\Services\Cinemas\CinemaAreas;
use App\Services\Cinemas\CinemaLogos;
use App\Services\Cinemas\Geocoding;
use App\Services\Cinemas\NearbyCinemas;
use App\Services\Cinemas\ShowtimeSync;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cinemas near a place and their showtimes: API Cinéma's, copied every 30 minutes by
 * `cinemas:sync` (docs/cinemas.md). The app never calls API Cinéma nor the geocoding.
 *
 * @tags Cinémas
 */
class CinemaController extends Controller
{
    /**
     * The cinemas near a place that show something on a day, the nearest first (20 per page),
     * each with its films and their showtimes (versions VF, VO, VOST…, formats). Today: from now
     * on. The place is recorded (on a grid of about 2 km, without the account) so that its
     * showtimes are copied: a place never copied is copied right after the response.
     */
    public function nearby(NearbyCinemasRequest $request, NearbyCinemas $nearby, ShowtimeSync $sync, CinemaAreas $areas): AnonymousResourceCollection
    {
        $lat = (float) $request->validated('lat');
        $lng = (float) $request->validated('lng');
        $area = ApiCinema::configured() && ShowtimeSync::scope() === 'nearby' ? $areas->touch($lat, $lng) : null;
        if ($area !== null && $area->completed_at === null) {
            SyncCinemas::dispatchAfterResponse();
        }
        $result = $nearby->find($lat, $lng, $request->radius(), $request->day(), $request->page());

        return NearbyCinemaResource::collection($result['cinemas'])->additional([
            'meta' => [
                'page' => $result['page'],
                'total_pages' => (int) $result['total_pages'],
                'total_results' => $result['total_results'],
                'date' => $request->day(),
                'radius_km' => $request->radius(),
                /** When the showtimes of this place were last brought up to date (null: never). */
                'synced_at' => $area !== null ? $area->completed_at?->toIso8601String() : $sync->showtimesCompletedAt(),
                /** Vixeo copies showtimes (an API Cinéma key on the server, or some already copied). */
                'available' => ApiCinema::configured() || CinemaShowtime::query()->exists(),
                /** The showtimes of this place are being copied for the first time: come back in a few minutes. */
                'syncing' => $area !== null && $area->completed_at === null,
            ],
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

    /**
     * The logo of a cinema (the icon of its website), public like any image. 404 when it has none.
     *
     * @unauthenticated
     */
    public function logo(Cinema $cinema, CinemaLogos $logos): Response
    {
        return $logos->response($cinema);
    }
}
