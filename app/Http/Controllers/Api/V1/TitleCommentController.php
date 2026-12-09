<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MediaType;
use App\Http\Controllers\Api\V1\Concerns\ResolvesSocialProfiles;
use App\Http\Controllers\Api\V1\Concerns\WritesTitleComments;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Social\TitleCommentRequest;
use App\Http\Requests\Api\V1\Social\TitleCommentUpdateRequest;
use App\Models\TitleComment;
use App\Models\TitleCommentLike;
use App\Services\Gifs\Giphy;
use App\Services\Social\CommentPhotos;
use App\Services\Social\CommentTarget;
use App\Services\Social\SocialCards;
use App\Services\Social\TitleComments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Comments on a movie or a TV show, as on Twitter and Bingers (docs/social.md): comments on the
 * title, replies to any comment, photos and GIFs, J'aime, « Masquer le commentaire ». The comments
 * of a review are the same, under `/social/reviews/{review}/comments` (ReviewSocialController).
 *
 * @tags Social
 */
class TitleCommentController extends Controller
{
    use ResolvesSocialProfiles;
    use WritesTitleComments;

    public function __construct(private TitleComments $comments) {}

    /**
     * Comments on a title.
     *
     * The comments on the title itself (not the replies, nor those of its reviews), 20 per page
     * (`page`); `sort`: `popular` (the most liked, then the most answered; default), `recent`,
     * `rating` (the best rated first) or `rating_asc` (the worst rated first);
     * `filter=following`: only those of the profiles the active profile follows, and its own
     * (« Abonnements »); `reviews=with`: only the comments with a rating (« Commentaires et avis »),
     * at least `min_rating` (0.5 to 10), `reviews=without`: only those without; left out: all. Each has its numbers of J'aime and of replies, `liked` by the active
     * profile, its photo or GIF and, written in another language, its French `translation`.
     */
    public function index(Request $request, MediaType $type, int $id): JsonResponse
    {
        $sort = match ($request->query('sort')) {
            'recent' => 'recent',
            'rating' => 'rating',
            'rating_asc' => 'rating_asc',
            default => 'popular',
        };
        $reviews = match ($request->query('reviews')) {
            'with' => 'with',
            'without' => 'without',
            default => null,
        };
        $min = $request->filled('min_rating') ? max(0.0, min(10.0, $request->float('min_rating'))) : null;

        return response()->json($this->comments->page(
            $this->viewer($request), CommentTarget::title($type, $id), $sort, $request->integer('page', 1),
            $request->query('filter') === 'following', $reviews, $min,
        ));
    }

    /**
     * A comment and what it answers.
     *
     * `data`: the comment; `ancestors`: the comments it answers, the first one first (those the
     * active profile can't see left out); `title`: the movie or show; `review`: the review it is
     * on (null: a comment on the title). 403: a private account the active profile doesn't follow;
     * 404: deleted, hidden or blocked.
     */
    public function show(Request $request, int $comment): JsonResponse
    {
        $row = $this->visibleComment($request, $comment);

        return response()->json($this->comments->thread($this->viewer($request), $row));
    }

    /**
     * Replies to a comment.
     *
     * The oldest first, 20 per page (`page`).
     */
    public function replies(Request $request, int $comment): JsonResponse
    {
        $row = $this->visibleComment($request, $comment);

        return response()->json($this->comments->replies($this->viewer($request), $row, $request->integer('page', 1)));
    }

    /**
     * Comment a title, or answer a comment.
     *
     * JSON, or multipart with a `photo`; or a GIF (`gif_id`, from `GET /social/gifs`). With
     * `parent_id`: a reply to that comment (on the same title), whose author is notified. A text
     * in another language than French is translated after the response (DeepL).
     */
    public function store(TitleCommentRequest $request, MediaType $type, int $id): JsonResponse
    {
        return $this->writeComment($request, CommentTarget::title($type, $id));
    }

    /**
     * My review of a title.
     *
     * The active profile's comment on the title with a rating (one per member and title): `data`,
     * null without one. The apps edit it rather than writing another.
     */
    public function myReview(Request $request, MediaType $type, int $id): JsonResponse
    {
        $profile = $this->author($request);
        $review = $this->comments->myReview($profile, CommentTarget::title($type, $id));

        return response()->json(['data' => $review === null ? null : SocialCards::titleComment($review->setRelation('profile', $profile), $profile, false)]);
    }

    /**
     * Edit a comment.
     *
     * Its author only: its text, spoilers and rating (a review: one per member and title, 422
     * otherwise), its photo or GIF removed (`remove_attachment`) or replaced by a GIF (`gif_id`).
     */
    public function update(TitleCommentUpdateRequest $request, int $comment): JsonResponse
    {
        $profile = $this->author($request);
        $row = TitleComment::query()->findOrFail($comment);
        $gif = null;
        if (($gifId = $request->gifId()) !== null) {
            $giphy = app(Giphy::class);
            if (! $giphy->available()) {
                throw ValidationException::withMessages(['gif_id' => __('GIFs are not available yet.')]);
            }
            $gif = $giphy->find($gifId) ?? throw ValidationException::withMessages(['gif_id' => __('This GIF cannot be found.')]);
        }
        $updated = $this->comments->update(
            $profile, $row, $request->body(), $request->boolean('contains_spoilers'), $request->rating(),
            $request->boolean('remove_attachment'), $gif,
        );
        $liked = TitleCommentLike::query()->where('title_comment_id', $updated->id)->where('profile_id', $profile->id)->exists();

        return response()->json(['data' => SocialCards::titleComment($updated, $profile, $liked)]);
    }

    /**
     * Delete a comment.
     *
     * Its author, or the author of the review it is on; its replies, photos and GIFs are deleted
     * with it.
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

    /**
     * Hide a comment.
     *
     * « Masquer le commentaire »: the active profile no longer sees it (nor its replies) in the
     * comments it reads; the others still see it.
     */
    public function hide(Request $request, int $comment): Response
    {
        $profile = $this->author($request);
        $this->comments->hide($profile, $this->visibleComment($request, $comment), true);

        return response()->noContent();
    }

    /**
     * Show a hidden comment again.
     */
    public function unhide(Request $request, int $comment): Response
    {
        $profile = $this->author($request);
        $this->comments->hide($profile, TitleComment::query()->findOrFail($comment), false);

        return response()->noContent();
    }

    /**
     * A photo of a comment.
     *
     * Public (images are loaded without a bearer token), at the address of its `attachment`;
     * cached for a year.
     *
     * @unauthenticated
     */
    public function photo(string $name, CommentPhotos $photos): SymfonyResponse
    {
        return $photos->response($name);
    }

    /** @return array{liked: bool, likes_count: int} */
    private function toggle(Request $request, int $comment, bool $liked): array
    {
        $profile = $this->author($request);

        return $this->comments->like($profile, $this->visibleComment($request, $comment), $liked);
    }

    /**
     * The comment [id], when the active profile may see it: its author, and the review it is on
     * (403: a private account it doesn't follow; 404: deleted, hidden or blocked).
     */
    private function visibleComment(Request $request, int $id): TitleComment
    {
        $row = TitleComment::query()->with(['profile', 'review.profile'])->findOrFail($id);
        $this->assertVisible($request, $row->profile, $row->hidden_at !== null);
        if ($row->tmdb_rating_id !== null) {
            abort_if($row->review === null, 404);
            $this->assertVisible($request, $row->review->profile, $row->review->hidden_at !== null);
        }

        return $row;
    }
}
