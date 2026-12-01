<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ResolvesSocialProfiles;
use App\Http\Controllers\Api\V1\Concerns\WritesTitleComments;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Social\TitleCommentRequest;
use App\Models\SocialComment;
use App\Models\TmdbRating;
use App\Services\Social\Comments;
use App\Services\Social\CommentTarget;
use App\Services\Social\SocialCards;
use App\Services\Social\TitleComments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A review as a publication (docs/social.md): its page, its comments (the same as those of a title,
 * TitleComments: replies, J'aime, photos and GIFs, translation).
 *
 * @tags Social
 */
class ReviewSocialController extends Controller
{
    use ResolvesSocialProfiles;
    use WritesTitleComments;

    public function __construct(private Comments $comments, private SocialCards $cards, private TitleComments $titleComments) {}

    /**
     * A review.
     *
     * Its author, rating, comment (maybe with spoilers), likes and number of comments. 403: a
     * private account the active profile doesn't follow; 404: deleted, hidden or blocked.
     */
    public function show(Request $request, int $review): JsonResponse
    {
        $row = TmdbRating::query()->with('profile')->findOrFail($review);
        $viewer = $this->assertVisible($request, $row->profile, $row->hidden_at !== null);

        return response()->json(['data' => $this->cards->reviews(collect([$row]), $viewer)[0]]);
    }

    /**
     * Comments of a review.
     *
     * The same as those of a title (`GET /social/titles/{type}/{id}/comments`): the comments on
     * the review (not the replies), 20 per page (`page`), `sort` (`popular` or `recent`),
     * `filter=following`. The author of the review may delete any of them (`can_delete`).
     */
    public function comments(Request $request, int $review): JsonResponse
    {
        $row = TmdbRating::query()->with('profile')->findOrFail($review);
        $viewer = $this->assertVisible($request, $row->profile, $row->hidden_at !== null);
        $sort = $request->query('sort') === 'recent' ? 'recent' : 'popular';

        return response()->json($this->titleComments->page(
            $viewer, CommentTarget::review($row), $sort, $request->integer('page', 1), $request->query('filter') === 'following',
        ));
    }

    /**
     * Comment a review.
     *
     * As a comment on a title (JSON, or multipart with a `photo`; or `gif_id`; `parent_id` for a
     * reply). The author of the review is notified, or the author of the comment answered.
     */
    public function comment(TitleCommentRequest $request, int $review): JsonResponse
    {
        $row = TmdbRating::query()->with('profile')->findOrFail($review);
        $this->assertVisible($request, $row->profile, $row->hidden_at !== null);

        return $this->writeComment($request, CommentTarget::review($row));
    }

    /**
     * Delete a comment of a list.
     *
     * Its author, or the author of the list it is on. (Those of a review and of a title:
     * `DELETE /social/title-comments/{comment}`.)
     */
    public function deleteComment(Request $request, int $comment): Response
    {
        $profile = $this->author($request);
        $this->comments->delete($profile, SocialComment::query()->with('list')->whereNotNull('profile_list_id')->findOrFail($comment));

        return response()->noContent();
    }
}
