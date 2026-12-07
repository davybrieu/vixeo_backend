<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveProfile;
use App\Http\Requests\Api\V1\Imports\StoreImportRequest;
use App\Http\Resources\V1\Imports\ProfileImportResource;
use App\Models\ProfileImport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Str;

/**
 * « Importer mes données » (developer's request, 07/12/2026, docs/import.md): the history of
 * another app (Letterboxd, Trakt, TV Time, Simkl, BetaSeries, Refract, IMDb…) sent as its export
 * file, imported a minute later by `vixeo:imports`.
 *
 * @tags Compte
 */
class ImportController extends Controller
{
    /** The latest imports of the profile (10), the newest first. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $profile = ResolveProfile::profile($request);

        return ProfileImportResource::collection(
            ProfileImport::query()->where('profile_id', $profile?->id)->latest('id')->limit(10)->get(),
        );
    }

    /**
     * Send an export to import.
     *
     * The file waits (`pending`) and is imported within a minute or two (`running`, then `done` or
     * `failed`): ask `GET /me/imports/{id}` again. 409 while another import of the profile waits or
     * runs.
     */
    public function store(StoreImportRequest $request): JsonResponse
    {
        $profile = ResolveProfile::profile($request) ?? abort(404);
        abort_if(
            ProfileImport::query()->where('profile_id', $profile->id)->whereIn('status', [ProfileImport::PENDING, ProfileImport::RUNNING])->exists(),
            409,
            __('An import is already in progress.'),
        );
        $file = $request->file('file');
        $path = $file->storeAs(ProfileImport::DIRECTORY, Str::random(40).'.'.($file->getClientOriginalExtension() ?: 'dat'), 'local');
        $import = ProfileImport::query()->create([
            'profile_id' => $profile->id,
            'source' => (string) $request->validated('source'),
            'status' => ProfileImport::PENDING,
            'file_path' => $path,
            'file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
        ]);

        return (new ProfileImportResource($import))->response()->setStatusCode(202);
    }

    /** An import and where it stands. */
    public function show(Request $request, int $import): ProfileImportResource
    {
        $profile = ResolveProfile::profile($request);

        return new ProfileImportResource(
            ProfileImport::query()->where('profile_id', $profile?->id)->findOrFail($import),
        );
    }
}
