<?php

namespace App\Services\Social;

use App\Enums\MediaType;
use App\Models\Profile;
use App\Models\SocialNotification;
use App\Models\TitleComment;
use App\Models\TitleCommentLike;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Comments on a movie or a TV show, as on Twitter (developer's request, 30/11/2026; docs/social.md):
 * a member writes about the title, anyone answers any comment (a thread), J'aime them. The author
 * of the comment answered or liked is notified. Comments of blocked, suspended or private (not
 * followed) profiles are left out, and those hidden by the moderation.
 */
class TitleComments
{
    /** Comments per page (« Pages de 20 »). */
    public const PAGE = 20;

    /** Comments above a reply shown with it, at most. */
    public const ANCESTORS = 20;

    public function __construct(
        private Audience $audience,
        private SocialNotifications $notifications,
        private TitleSnapshots $snapshots,
    ) {}

    /**
     * A page of the comments on a title (not the replies): `popular` (the most liked, then the
     * most answered, then the most recent) or `recent`.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, total: int}}
     */
    public function page(?Profile $viewer, MediaType $type, int $id, string $sort, int $page): array
    {
        $query = $this->visible($viewer)->where('media_type', $type->value)->where('tmdb_id', $id)->whereNull('parent_id');
        if ($sort === 'recent') {
            $query->orderByDesc('id');
        } else {
            $query->orderByDesc('likes_count')->orderByDesc('replies_count')->orderByDesc('id');
        }

        return $this->paginated($query->with('profile')->paginate(self::PAGE, ['*'], 'page', max(1, $page)), $viewer);
    }

    /**
     * A page of the replies to [comment], the oldest first (the conversation in its order).
     *
     * @return array{data: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, total: int}}
     */
    public function replies(?Profile $viewer, TitleComment $comment, int $page): array
    {
        $query = $this->visible($viewer)->where('parent_id', $comment->id)->orderBy('id');

        return $this->paginated($query->with('profile')->paginate(self::PAGE, ['*'], 'page', max(1, $page)), $viewer);
    }

    /**
     * [comment] and the comments it answers (the first one first, those [viewer] can't see left
     * out), with its title.
     *
     * @return array{data: array<string, mixed>, ancestors: list<array<string, mixed>>, title: array{type: string, id: int, title: string|null}}
     */
    public function thread(?Profile $viewer, TitleComment $comment): array
    {
        $ancestors = [];
        $parentId = $comment->parent_id;
        while ($parentId !== null && count($ancestors) < self::ANCESTORS) {
            $parent = TitleComment::query()->with('profile')->find($parentId);
            if ($parent === null) {
                break;
            }
            array_unshift($ancestors, $parent);
            $parentId = $parent->parent_id;
        }
        $visible = array_values(array_filter(
            $ancestors,
            fn (TitleComment $c) => $c->hidden_at === null && $this->audience->canSee($viewer, $c->profile),
        ));
        $cards = $this->cards(new Collection([...$visible, $comment]), $viewer);
        $card = array_pop($cards);

        return [
            'data' => $card,
            'ancestors' => $cards,
            'title' => [
                'type' => (string) $comment->media_type,
                'id' => (int) $comment->tmdb_id,
                'title' => $comment->title,
            ],
        ];
    }

    /** Comments on a title, replies included (the number of « Commentaires » on its page). */
    public function count(MediaType $type, int $id): int
    {
        return TitleComment::query()->where('media_type', $type->value)->where('tmdb_id', $id)
            ->whereNull('hidden_at')->count();
    }

    /**
     * [author] comments the title, or answers [parent] (a comment on the same title it can see:
     * 404 otherwise). The author of [parent] is notified.
     */
    public function add(Profile $author, MediaType $type, int $id, string $body, bool $spoilers, ?TitleComment $parent = null): TitleComment
    {
        if ($parent !== null) {
            $parent->loadMissing('profile');
            abort_if(
                $parent->hidden_at !== null
                    || $parent->media_type !== $type->value
                    || (int) $parent->tmdb_id !== $id
                    || ! $this->audience->canSee($author, $parent->profile),
                404,
            );
        }
        $title = $parent?->title ?? ($this->snapshots->of(["{$type->value}:{$id}"])["{$type->value}:{$id}"]['title'] ?? null);

        $comment = DB::transaction(function () use ($author, $type, $id, $body, $spoilers, $parent, $title) {
            $comment = TitleComment::query()->create([
                'profile_id' => $author->id,
                'media_type' => $type->value,
                'tmdb_id' => $id,
                'parent_id' => $parent?->id,
                'title' => $title !== null && $title !== '' ? mb_substr($title, 0, 255) : null,
                'body' => $body,
                'contains_spoilers' => $spoilers,
            ]);
            if ($parent !== null) {
                TitleComment::query()->whereKey($parent->id)->increment('replies_count');
            }

            return $comment;
        });
        $comment->setRelation('profile', $author);
        if ($parent !== null) {
            $this->notifications->notify($parent->profile, $author, SocialNotification::TITLE_COMMENT_REPLY, titleComment: $comment);
        }

        return $comment;
    }

    /**
     * Its author only (403 otherwise); its replies go with it, the deepest first (MySQL cascades
     * 15 levels at most), with their J'aime and notifications.
     */
    public function delete(Profile $profile, TitleComment $comment): void
    {
        abort_unless((int) $comment->profile_id === (int) $profile->id, 403, __('You cannot delete this comment.'));
        DB::transaction(function () use ($comment) {
            if ($comment->parent_id !== null) {
                TitleComment::query()->whereKey($comment->parent_id)->where('replies_count', '>', 0)->decrement('replies_count');
            }
            $levels = [];
            $ids = [(int) $comment->id];
            while ($ids !== []) {
                $levels[] = $ids;
                $ids = TitleComment::query()->whereIn('parent_id', $ids)->pluck('id')->map(fn (mixed $id) => (int) $id)->all();
            }
            foreach (array_reverse($levels) as $level) {
                foreach (array_chunk($level, 500) as $chunk) {
                    TitleComment::query()->whereKey($chunk)->delete();
                }
            }
        });
    }

    /**
     * [profile] likes [comment] (once), or no longer does; its author is notified of a new J'aime.
     *
     * @return array{liked: bool, likes_count: int}
     */
    public function like(Profile $profile, TitleComment $comment, bool $liked): array
    {
        $comment->loadMissing('profile');
        if ($liked) {
            $like = TitleCommentLike::query()->firstOrCreate(
                ['title_comment_id' => $comment->id, 'profile_id' => $profile->id],
                ['created_at' => now()],
            );
            if ($like->wasRecentlyCreated) {
                TitleComment::query()->whereKey($comment->id)->increment('likes_count');
                $this->notifications->notify($comment->profile, $profile, SocialNotification::TITLE_COMMENT_LIKE, titleComment: $comment);
            }
        } elseif (TitleCommentLike::query()->where('title_comment_id', $comment->id)->where('profile_id', $profile->id)->delete() > 0) {
            TitleComment::query()->whereKey($comment->id)->where('likes_count', '>', 0)->decrement('likes_count');
            $this->notifications->forget($comment->profile, $profile, [SocialNotification::TITLE_COMMENT_LIKE], titleComment: $comment);
        }

        return [
            'liked' => $liked,
            'likes_count' => (int) TitleComment::query()->whereKey($comment->id)->value('likes_count'),
        ];
    }

    /**
     * The comments [viewer] sees: not hidden, by a member it may see.
     *
     * @return Builder<TitleComment>
     */
    private function visible(?Profile $viewer): Builder
    {
        return $this->audience->constrain(TitleComment::query()->whereNull('hidden_at'), $viewer);
    }

    /**
     * @param  LengthAwarePaginator<int, TitleComment>  $page
     * @return array{data: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, total: int}}
     */
    private function paginated(LengthAwarePaginator $page, ?Profile $viewer): array
    {
        return [
            'data' => $this->cards(new Collection($page->items()), $viewer),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ];
    }

    /**
     * The cards of [comments] (their profiles loaded), with what [viewer] liked: one query.
     *
     * @param  Collection<int, TitleComment>  $comments
     * @return list<array<string, mixed>>
     */
    private function cards(Collection $comments, ?Profile $viewer): array
    {
        $liked = $viewer === null || $comments->isEmpty() ? [] : TitleCommentLike::query()
            ->where('profile_id', $viewer->id)->whereIn('title_comment_id', $comments->modelKeys())
            ->pluck('title_comment_id')->map(fn (mixed $id) => (int) $id)->all();

        return $comments->map(fn (TitleComment $c) => SocialCards::titleComment($c, $viewer, in_array((int) $c->id, $liked, true)))
            ->values()->all();
    }
}
