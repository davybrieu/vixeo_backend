<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MediaType;
use App\Http\Controllers\Api\V1\Concerns\ResolvesSocialProfiles;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\FriendsWatchedRequest;
use App\Http\Resources\V1\Catalog\MediaItemResource;
use App\Models\DiaryEntry;
use App\Services\Social\Audience;
use App\Services\Tmdb\TitleSummaries;
use App\Services\Tmdb\TmdbCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * « Films vus par tes amis » and « Séries vues par tes amis », two rows of the apps' home
 * (developer's request, 07/12/2026; docs/social.md).
 *
 * @tags Social
 */
class FriendsWatchedController extends Controller
{
    use ResolvesSocialProfiles;

    public const PER_PAGE = 20;

    /** How far back the friends' viewings count. */
    public const DAYS = 180;

    /** Filtered or sorted: the titles the most friends watched, read, filtered and sorted. */
    public const FILTERED_ROWS = 200;

    /**
     * The movies or the TV shows the accounts the active profile follows watched lately: the ones
     * the most friends watched first, then the latest. 20 per page, each with its summary and
     * ratings like any list of titles; `meta.friends` gives, per title (`movie:550`), how many
     * friends watched it. Filters and `sort` of the search page (developer's request, 10/12/2026):
     * then the 200 titles the most friends watched are filtered and sorted.
     */
    public function index(FriendsWatchedRequest $request, Audience $audience, TitleSummaries $summaries, TmdbCatalog $catalog): JsonResponse
    {
        $viewer = $this->viewer($request);
        $type = MediaType::from((string) $request->validated('type'));
        $page = $request->page();
        if ($viewer === null) {
            return $this->page([], [], $page, 0);
        }

        $friends = DB::table('profile_follows')->select('followed_profile_id')
            ->where('follower_profile_id', $viewer->id)->whereNotNull('accepted_at');
        $query = DiaryEntry::query()
            ->where('media_type', $type->value)
            ->where('watched_at', '>=', now()->subDays(self::DAYS))
            ->whereIn('profile_id', $friends);
        $audience->constrain($query, $viewer);
        // Titles the profile already watched are still shown: what friends talk about.
        $rows = $query->groupBy('tmdb_id')
            ->selectRaw('tmdb_id, COUNT(DISTINCT profile_id) AS friends, MAX(watched_at) AS last_watched')
            ->orderByDesc('friends')->orderByDesc('last_watched')->orderBy('tmdb_id')
            ->limit(self::PER_PAGE * 50)
            ->toBase()
            ->get();

        $friendsOf = [];
        foreach ($rows as $row) {
            $friendsOf[(int) $row->tmdb_id] = (int) $row->friends;
        }

        if ($request->filtered()) {
            $all = $summaries->titles($rows->take(self::FILTERED_ROWS)->map(fn ($row) => [$type, (int) $row->tmdb_id])->all());
            $all = $catalog->filterAndSort($all, $request->titleFilters(), $request->sort());
            $total = count($all);
            $titles = array_slice($all, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        } else {
            $total = $rows->count();
            $slice = $rows->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->values();
            $titles = $summaries->titles($slice->map(fn ($row) => [$type, (int) $row->tmdb_id])->all());
        }
        $counts = [];
        foreach ($titles as $title) {
            $id = (int) $title['id'];
            $counts["{$type->value}:{$id}"] = $friendsOf[$id] ?? 0;
        }

        return $this->page($titles, $counts, $page, $total);
    }

    /**
     * @param  list<array<string, mixed>>  $titles
     * @param  array<string, int>  $friends
     */
    private function page(array $titles, array $friends, int $page, int $total): JsonResponse
    {
        return response()->json([
            'data' => MediaItemResource::collection($titles),
            'meta' => [
                'page' => $page,
                'total_pages' => max(1, (int) ceil($total / self::PER_PAGE)),
                'total_results' => $total,
                /** @var array<string, int> */
                'friends' => (object) $friends,
            ],
        ]);
    }
}
