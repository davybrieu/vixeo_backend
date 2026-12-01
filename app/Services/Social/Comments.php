<?php

namespace App\Services\Social;

use App\Models\Profile;
use App\Models\ProfileList;
use App\Models\SocialComment;
use App\Models\SocialNotification;
use Illuminate\Database\Eloquent\Builder;

/**
 * Comments on a list (docs/social.md): where the conversation happens, since there are no posts of
 * text alone. The author of the list is notified, and may delete any of them. Comments of blocked,
 * suspended or hidden profiles are left out. (Those of a review are the same as those of a title
 * since 01/12/2026: TitleComments.)
 */
class Comments
{
    public const PAGE = 20;

    public function __construct(private Audience $audience, private SocialNotifications $notifications) {}

    /**
     * The latest comments of [subject], oldest first; `before` (a comment id) for older ones.
     *
     * @return array{data: list<array<string, mixed>>, has_more: bool}
     */
    public function page(ProfileList $subject, ?Profile $viewer, ?int $before): array
    {
        $rows = $this->audience->constrain($this->query($subject), $viewer)
            ->with('profile')
            ->when($before !== null, fn (Builder $q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit(self::PAGE + 1)->get();
        $owns = $viewer !== null && (int) $subject->profile_id === (int) $viewer->id;

        return [
            'data' => $rows->take(self::PAGE)->reverse()->values()
                ->map(fn (SocialComment $c) => SocialCards::comment($c, $viewer, $owns))->all(),
            'has_more' => $rows->count() > self::PAGE,
        ];
    }

    public function count(ProfileList $subject): int
    {
        return $this->query($subject)->count();
    }

    public function add(Profile $author, ProfileList $subject, string $body, bool $spoilers): SocialComment
    {
        $comment = SocialComment::query()->create([
            'profile_id' => $author->id,
            'profile_list_id' => $subject->id,
            'body' => $body,
            'contains_spoilers' => $spoilers,
        ]);
        $comment->setRelation('profile', $author);
        $this->notifications->notify($subject->profile, $author, SocialNotification::LIST_COMMENT, list: $subject, comment: $comment);

        return $comment;
    }

    /** Its author, or the author of the list (403 otherwise). */
    public function delete(Profile $profile, SocialComment $comment): void
    {
        $subject = $comment->list;
        $allowed = (int) $comment->profile_id === (int) $profile->id
            || ($subject !== null && (int) $subject->profile_id === (int) $profile->id);
        abort_unless($allowed, 403, __('You cannot delete this comment.'));
        $comment->delete();
    }

    /** @return Builder<SocialComment> */
    private function query(ProfileList $subject): Builder
    {
        return SocialComment::query()->where('profile_list_id', $subject->id)->whereNull('hidden_at');
    }
}
