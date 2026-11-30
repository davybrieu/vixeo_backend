<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MediaType;
use App\Http\Controllers\Api\V1\Concerns\ResolvesSocialProfiles;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Social\TitleCommentRequest;
use App\Models\TitleComment;
use App\Services\Social\SocialCards;
use App\Services\Social\TitleComments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Comments on a movie or a TV show, as on Twitter (docs/social.md): comments on the title, replies
 * to any comment, J'aime.
 *
 * @tags Social
 */
class TitleCommentController extends Controller
{
    use ResolvesSocialProfiles;

    public function __construct(private TitleComments $comments) {}

    /**
     * Comments on a title.
     *
     * The comments on the title itself (not the replies), 20 per page (`page`); `sort`: `popular`
     * (the most liked, then the most answered; default) or `recent`. Each has its numbers of
     * J'aime and of replies, and `liked` by the active profile.
     */
    public function index(Request $request, MediaType $type, int $id): JsonResponse
    {
        $sort = $request->query('sort') === 'recent' ? 'recent' : 'popular';

        return response()->json($this->comments->page($this->viewer($request), $type, $id, $sort, $request->integer('page', 1)));
    }

    /**
     * A comment and what it answers.
     *
     * `data`: the comment; `ancestors`: the comments it answers, the first one first (those the
     * active profile can't see left out); `title`: the movie or show. 403: a private account the
     * active profile doesn't follow; 404: deleted, hidden or blocked.
     */
    public function show(Request $request, int $comment): JsonResponse
    {
        $row = TitleComment::query()->with('profile')->findOrFail($comment);
        $viewer = $this->assertVisible($request, $row->profile, $row->hidden_at !== null);

        return response()->json($this->comments->thread($viewer, $row));
    }

    /**
     * Replies to a comment.
     *
     * The oldest first, 20 per page (`page`).
     */
    public function replies(Request $request, int $comment): JsonResponse
    {
        $row = TitleComment::query()->with('profile')->findOrFail($comment);
        $viewer = $this->assertVisible($request, $row->profile, $row->hidden_at !== null);

        return response()->json($this->comments->replies($viewer, $row, $request->integer('page', 1)));
    }

    /**
     * Comment a title, or answer a comment.
     *
     * With `parent_id`: a reply to that comment (on the same title), whose author is notified.
     */
    public function store(TitleCommentRequest $request, MediaType $type, int $id): JsonResponse
    {
        $profile = $this->author($request);
        $parent = null;
        if (($parentId = $request->parentId()) !== null) {
            $parent = TitleComment::query()->with('profile')->findOrFail($parentId);
            $this->assertVisible($request, $parent->profile, $parent->hidden_at !== null);
        }
        $comment = $this->comments->add($profile, $type, $id, $request->body(), $request->boolean('contains_spoilers'), $parent);

        return response()->json(['data' => SocialCards::titleComment($comment, $profile, false)], 201);
    }

    /**
     * Delete a comment.
     *
     * Its author only; its replies are deleted with it.
     */
    public function destroy(Request $request, int $comment): Response
    {
        $profile = $this->author($request);
        $this->comments->delete($profile, TitleComment::query()->findOrFail($comment));

        return response()->noContent();
    }

    /**
     * Like a comment.
     *
     * Its author is notified. `likes_count`: its J'aime now.
     */
    public function like(Request $request, int $comment): JsonResponse
    {
        return response()->json($this->toggle($request, $comment, true));
    }

    /**
     * No longer like a comment.
     */
    public function unlike(Request $request, int $comment): JsonResponse
    {
        return response()->json($this->toggle($request, $comment, false));
    }

    /** @return array{liked: bool, likes_count: int} */
    private function toggle(Request $request, int $comment, bool $liked): array
    {
        $profile = $this->author($request);
        $row = TitleComment::query()->with('profile')->findOrFail($comment);
        $this->assertVisible($request, $row->profile, $row->hidden_at !== null);

        return $this->comments->like($profile, $row, $liked);
    }
}
