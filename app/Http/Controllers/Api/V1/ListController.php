<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ResolvesSocialProfiles;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Social\CommentRequest;
use App\Http\Requests\Api\V1\Social\ListBannerRequest;
use App\Http\Requests\Api\V1\Social\ListsRequest;
use App\Http\Requests\Api\V1\Social\SaveListRequest;
use App\Models\Profile;
use App\Models\ProfileList;
use App\Services\Social\Comments;
use App\Services\Social\ListBanners;
use App\Services\Social\Lists;
use App\Services\Social\SocialCards;
use App\Services\Tmdb\TmdbFormat as F;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as FileResponse;

/**
 * Lists (docs/social.md): created and changed by the active profile (a title, a description, titles
 * in the chosen order), seen by those who see its content, liked and commented. « À voir » is the
 * `favorite` group of the synchronisation, not one of them.
 *
 * @tags Listes
 */
class ListController extends Controller
{
    use ResolvesSocialProfiles;

    public function __construct(private Lists $lists, private Comments $comments, private SocialCards $cards) {}

    /**
     * My lists.
     *
     * The most recently changed first (or by `sort`), 20 per page (`?page=`). With `item`
     * (`movie:550`), `contains` says which ones have it (« Ajouter à une liste »).
     */
    public function mine(ListsRequest $request): JsonResponse
    {
        $profile = $this->author($request);
        $item = (string) $request->query('item', '');
        $containing = $item === '' ? [] : $this->lists->containing($profile, $item);
        $page = $this->lists->of($profile, sort: $request->sort());

        return response()->json([
            'data' => array_map(fn (array $card) => [
                ...$card,
                /** Has the `item` asked. */
                'contains' => in_array($card['id'], $containing, true),
            ], $this->cards->lists($page->getCollection(), $profile)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    /**
     * Trending lists.
     *
     * Lists of the whole network that the active profile can see (not its own, nor those of
     * muted or blocked profiles), with 3 titles at least, the most liked and commented in the last
     * 30 days first, then of all time; 20 per page (`?page=`), `meta.total`.
     */
    public function trending(Request $request): JsonResponse
    {
        $profile = $this->author($request);
        $page = $this->lists->trending($profile)->paginate(20);

        return response()->json([
            'data' => $this->cards->lists($page->getCollection(), $profile),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * Create a list.
     *
     * A title, maybe a description and titles in order (a « Top 10 » is a list like the others).
     */
    public function store(SaveListRequest $request): JsonResponse
    {
        $profile = $this->author($request);
        abort_if($profile->lists()->count() >= 500, 422, __('You have too many lists.'));
        $list = $this->lists->create(
            $profile,
            (string) $request->validated('title'),
            $request->validated('description'),
            $request->items() ?? [],
            $request->options(),
        );

        return response()->json(['data' => $this->detail($request, $list)], 201);
    }

    /**
     * A list, with its titles in order.
     *
     * 403: a private account the active profile doesn't follow; 404: deleted, hidden or blocked.
     */
    public function show(Request $request, int $list): JsonResponse
    {
        $row = ProfileList::query()->with('profile')->findOrFail($list);
        $this->assertVisible($request, $row->profile, $row->hidden_at !== null);

        return response()->json(['data' => $this->detail($request, $row)]);
    }

    /**
     * Change a list.
     *
     * Its title, description and, when given, its titles in their new order.
     */
    public function update(SaveListRequest $request, int $list): JsonResponse
    {
        $row = $this->owned($request, $list);
        $this->lists->update(
            $row,
            (string) $request->validated('title'),
            $request->validated('description'),
            $request->items(),
            $request->options(),
        );

        return response()->json(['data' => $this->detail($request, $row->fresh())]);
    }

    /**
     * Import a banner for a list.
     *
     * Multipart `banner` (JPEG, PNG or WebP): its central 1.8:1 part, re-encoded without the
     * metadata of the file, replaces the automatic banner or a title's image.
     */
    public function storeBanner(ListBannerRequest $request, int $list): JsonResponse
    {
        $row = $this->owned($request, $list);
        $this->lists->importBanner($row, $request->file('banner'));

        return response()->json(['data' => $this->detail($request, $row->fresh())]);
    }

    /**
     * Remove a list's imported banner.
     *
     * The automatic banner is shown again.
     */
    public function destroyBanner(Request $request, int $list): JsonResponse
    {
        $row = $this->owned($request, $list);
        $this->lists->removeBanner($row);

        return response()->json(['data' => $this->detail($request, $row->fresh())]);
    }

    /**
     * A list's imported banner.
     *
     * Public (images are loaded without a bearer token), at the address `banner_url` gives; cached
     * for a year: a new image has a new address.
     *
     * @unauthenticated
     */
    public function banner(string $name, ListBanners $banners): FileResponse
    {
        return $banners->response($name);
    }

    /**
     * Delete a list.
     */
    public function destroy(Request $request, int $list): Response
    {
        $this->lists->delete($this->owned($request, $list));

        return response()->noContent();
    }

    /**
     * Add a title at the end of a list.
     *
     * `item`: `movie:550` or `tv:1399`. Its author, or any member who sees it when it is open to
     * all (`open_to_all`; 403 otherwise). 422 when the list is full or takes another type of titles.
     */
    public function addItem(Request $request, int $list): JsonResponse
    {
        $validated = $request->validate(['item' => ['required', 'string', 'regex:/^(movie|tv):\d{1,9}$/']]);
        [$profile, $row] = $this->editable($request, $list);
        $row = $this->lists->add($row, (string) $validated['item'], $profile);

        return response()->json(['data' => $this->detail($request, $row->fresh())]);
    }

    /**
     * Remove a title from a list.
     *
     * Its author, or the member who added the title (a list open to all; 403 otherwise).
     */
    public function removeItem(Request $request, int $list, string $type, int $id): JsonResponse
    {
        [$profile, $row] = $this->editable($request, $list);
        abort_unless($this->lists->canRemove($row, "{$type}:{$id}", $profile), 403, __('Only who added this title can remove it.'));
        $row = $this->lists->remove($row, "{$type}:{$id}");

        return response()->json(['data' => $this->detail($request, $row->fresh())]);
    }

    /**
     * A list the active profile adds titles to: its own, or one open to all that it sees.
     *
     * @return array{Profile, ProfileList}
     */
    private function editable(Request $request, int $list): array
    {
        $profile = $this->author($request);
        $row = ProfileList::query()->with('profile')->findOrFail($list);
        if ((int) $row->profile_id !== (int) $profile->id) {
            $this->assertVisible($request, $row->profile, $row->hidden_at !== null);
            abort_unless($row->open_to_all, 403, __('Only its author adds titles to this list.'));
        }

        return [$profile, $row];
    }

    /**
     * Like a list.
     *
     * Its author is notified; not one's own list (422).
     */
    public function like(Request $request, int $list): JsonResponse
    {
        [$profile, $row] = $this->likable($request, $list);
        $this->lists->like($profile, $row);

        return response()->json(['liked' => true, 'likes_count' => $row->likes()->count()]);
    }

    /**
     * Take back a like.
     */
    public function unlike(Request $request, int $list): JsonResponse
    {
        [$profile, $row] = $this->likable($request, $list);
        $this->lists->unlike($profile, $row);

        return response()->json(['liked' => false, 'likes_count' => $row->likes()->count()]);
    }

    /**
     * Comments of a list.
     *
     * The latest 50, oldest first; `before` (a comment id) for older ones.
     */
    public function comments(Request $request, int $list): JsonResponse
    {
        $row = ProfileList::query()->with('profile')->findOrFail($list);
        $viewer = $this->assertVisible($request, $row->profile, $row->hidden_at !== null);
        $before = $request->integer('before') ?: null;

        return response()->json($this->comments->page($row, $viewer, $before));
    }

    /**
     * Comment a list.
     *
     * Its author is notified.
     */
    public function comment(CommentRequest $request, int $list): JsonResponse
    {
        $profile = $this->author($request);
        $row = ProfileList::query()->with('profile')->findOrFail($list);
        $this->assertVisible($request, $row->profile, $row->hidden_at !== null);
        $comment = $this->comments->add($profile, $row, $request->body(), $request->boolean('contains_spoilers'));

        return response()->json(['data' => SocialCards::comment($comment, $profile, (int) $row->profile_id === (int) $profile->id)], 201);
    }

    /** A list of the active profile (404 otherwise). */
    private function owned(Request $request, int $list): ProfileList
    {
        $profile = $this->author($request);

        return ProfileList::query()->where('profile_id', $profile->id)->with('profile')->findOrFail($list);
    }

    /** @return array{Profile, ProfileList} */
    private function likable(Request $request, int $list): array
    {
        $profile = $this->author($request);
        $row = ProfileList::query()->with('profile')->findOrFail($list);
        $this->assertVisible($request, $row->profile, $row->hidden_at !== null);
        abort_if((int) $row->profile_id === (int) $profile->id, 422, __('You cannot like your own list.'));

        return [$profile, $row];
    }

    /** @return array<string, mixed> */
    private function detail(Request $request, ProfileList $list): array
    {
        $list->load(['profile', 'items']);
        $viewer = $this->viewer($request);
        $mine = $viewer !== null && (int) $list->profile_id === (int) $viewer->id;

        return [
            ...$this->cards->lists(collect([$list]), $viewer)[0],
            /**
             * The titles, in order (`position` from 0); `can_remove`: the active profile may take it
             * out (its list, or a title it added to a list open to all).
             *
             * @var list<array{position: int, type: string, id: int, item_id: string, title: string, year: int|null, poster_url: string|null, backdrop_url: string|null, can_remove: bool}>
             */
            'items' => $list->items->map(fn ($item) => [
                'position' => (int) $item->position,
                'type' => (string) $item->media_type,
                'id' => (int) $item->tmdb_id,
                'item_id' => $item->itemId(),
                'title' => (string) $item->title,
                'year' => $item->year,
                'poster_url' => F::image($item->poster_path, 'w342'),
                'backdrop_url' => F::image($item->backdrop_path, 'w780'),
                'can_remove' => $mine || ($viewer !== null && $item->added_by !== null && (int) $item->added_by === (int) $viewer->id),
            ])->values()->all(),
        ];
    }
}
