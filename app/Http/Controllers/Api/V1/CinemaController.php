<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Cinemas\CinemaPlacesRequest;
use App\Http\Requests\Api\V1\Cinemas\NearbyCinemasRequest;
use App\Http\Resources\V1\Cinemas\CinemaPlaceResource;
use App\Http\Resources\V1\Cinemas\NearbyCinemaResource;
use App\Models\Cinema;
use App\Models\CinemaShowtime;
use App\Services\Cinemas\CinemaLogos;
use App\Services\Cinemas\Geocoding;
use App\Services\Cinemas\NearbyCinemas;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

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
     * each with its films and their showtimes (versions VF, VO, VOST…, formats). Today: from now
     * on. The place is recorded (on a grid of about 2 km, without the account) so that its
     * showtimes are copied: a place never copied is copied right after the response.
     */
    public function nearby(NearbyCinemasRequest $request, NearbyCinemas $nearby): AnonymousResourceCollection
    {
        $lat = (float) $request->validated('lat');
        $lng = (float) $request->validated('lng');
        $result = $nearby->find($lat, $lng, $request->radius(), $request->day(), $request->page());
        $syncedAt = CinemaShowtime::query()->max('updated_at');

        return NearbyCinemaResource::collection($result['cinemas'])->additional([
            'meta' => [
                'page' => $result['page'],
                'total_pages' => (int) $result['total_pages'],
                'total_results' => $result['total_results'],
                'date' => $request->day(),
                'radius_km' => $request->radius(),
                'synced_at' => $syncedAt,
                'available' => filled(config('services.messeances.base_url')),
                'syncing' => false,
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
