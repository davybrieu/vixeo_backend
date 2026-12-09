<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Http\Requests\Api\V1\Social\TitleCommentRequest;
use App\Models\TitleComment;
use App\Services\Gifs\Giphy;
use App\Services\Social\CommentPhotos;
use App\Services\Social\CommentTarget;
use App\Services\Social\SocialCards;
use App\Services\Social\TitleComments;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Writing a comment on a title or on a review (TitleCommentController, ReviewSocialController): the
 * comment it answers, its photo or GIF, then the comment. With ResolvesSocialProfiles.
 */
trait WritesTitleComments
{
    private function writeComment(TitleCommentRequest $request, CommentTarget $target): JsonResponse
    {
        $profile = $this->author($request);
        $parent = null;
        if (($parentId = $request->parentId()) !== null) {
            $parent = TitleComment::query()->with('profile')->findOrFail($parentId);
            $this->assertVisible($request, $parent->profile, $parent->hidden_at !== null);
        }
        $rating = $request->rating();
        if ($rating !== null && $target->review !== null) {
            throw ValidationException::withMessages(['rating' => __('A comment on a review cannot have a rating.')]);
        }
        $attachment = $this->commentAttachment($request);
        try {
            $comment = app(TitleComments::class)->add(
                $profile, $target, $request->body(), $request->boolean('contains_spoilers'), $parent, $attachment, $rating,
            );
        } catch (Throwable $e) {
            app(CommentPhotos::class)->forget([$attachment]);
            throw $e;
        }

        return response()->json(['data' => SocialCards::titleComment(
            $comment, $profile, false, $target->review !== null && (int) $target->review->profile_id === (int) $profile->id,
        )], 201);
    }

    /**
     * The photo (stored now) or the GIF (asked to GIPHY again) of the comment.
     *
     * @return array<string, mixed>|null
     */
    private function commentAttachment(TitleCommentRequest $request): ?array
    {
        if ($request->hasFile('photo')) {
            return app(CommentPhotos::class)->store($request->file('photo'));
        }
        if (($gif = $request->gifId()) !== null) {
            $giphy = app(Giphy::class);
            if (! $giphy->available()) {
                throw ValidationException::withMessages(['gif_id' => __('GIFs are not available yet.')]);
            }

            return $giphy->find($gif) ?? throw ValidationException::withMessages(['gif_id' => __('This GIF cannot be found.')]);
        }

        return null;
    }
}
