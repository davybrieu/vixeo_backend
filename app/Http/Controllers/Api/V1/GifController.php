<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Gifs\Giphy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GIFs for the comments (docs/social.md), searched in GIPHY by the API: the apps never hold its key.
 *
 * @tags Social
 */
class GifController extends Controller
{
    /**
     * Search GIFs.
     *
     * `q`: words to search (50 characters at most); without them, the trending GIFs. 24 per page
     * (`page`). Each has its `id` (sent with a comment as `gif_id`), the image to show (`url`), a
     * smaller one for the grid (`preview_url`) and its size. `available`: false when the server
     * has no GIPHY key (no GIFs). The apps show « Powered by GIPHY » where they search.
     */
    public function index(Request $request, Giphy $giphy): JsonResponse
    {
        $page = max(1, min(200, $request->integer('page', 1)));
        $results = $giphy->search((string) $request->query('q', ''), $page);

        return response()->json([
            'available' => $giphy->available(),
            'data' => $results['data'],
            'meta' => ['page' => $page, 'has_more' => $results['has_more']],
        ]);
    }
}
