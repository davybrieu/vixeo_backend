<?php

namespace App\Services\Social;

use App\Enums\MediaType;
use App\Models\Profile;
use App\Models\SocialNotification;
use App\Models\TitleComment;
use App\Models\TitleCommentHide;
use App\Models\TitleCommentLike;
use App\Services\Tmdb\RatingTarget;
use App\Services\TmdbRatings;
use App\Services\Translation\DeepL;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Comments on a movie or a TV show, or on a review, as on Twitter and Bingers (developer's
 * requests, 30/11/2026 and 01/12/2026; docs/social.md): a member writes, with a photo or a GIF if it
 * wants; anyone answers any comment (a thread) and J'aime them. A comment in another language is
 * translated into French once (DeepL). The author of the comment answered or liked is notified,
 * and the author of the review commented. Comments of blocked, suspended or private (not followed)
 * profiles are left out, those hidden by the moderation, and those the reader hid for itself.
 */
class TitleComments
{
    /** Comments per page (« Pages de 20 »). */
    public const PAGE = 20;

    /** Comments above a reply shown with it, at most. */
    public const ANCESTORS = 20;

    /** Members mentioned (« @lea ») and notified in one comment, at most. */
    public const MENTIONS = 10;

    public function __construct(
        private Audience $audience,
        private SocialNotifications $notifications,
        private TitleSnapshots $snapshots,
        private CommentPhotos $photos,
        private DeepL $deepl,
    ) {}

    /**
     * A page of the comments on [target] (not the replies): `popular` (the most liked, then the
     * most answered, then the most recent), `recent`, `rating` (the best rated first) or
     * `rating_asc` (the worst first; comments without a rating at the end); [following]: only those
     * of the profiles [viewer] follows, and its own (« Abonnements »); [reviews]: `with` (only the
     * comments with a rating, at least [minRating]) or `without` (only those without), null: all.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, total: int}}
     */
    public function page(
        ?Profile $viewer,
        CommentTarget $target,
        string $sort,
        int $page,
        bool $following = false,
        ?string $reviews = null,
        ?float $minRating = null,
    ): array {
        $query = $target->constrain($this->visible($viewer))->whereNull('parent_id');
        if ($reviews === 'with') {
            $query->whereNotNull('rating')->when($minRating !== null, fn (Builder $q) => $q->where('rating', '>=', $minRating));
        } elseif ($reviews === 'without') {
            $query->whereNull('rating');
        }
        if ($following && $viewer !== null) {
            $query->where(fn (Builder $q) => $q->where('profile_id', $viewer->id)
                ->orWhereIn('profile_id', DB::table('profile_follows')->select('followed_profile_id')
                    ->where('follower_profile_id', $viewer->id)->whereNotNull('accepted_at')));
        }
        if ($sort === 'recent') {
            $query->orderByDesc('id');
        } elseif ($sort === 'rating' || $sort === 'rating_asc') {
            // Without a rating at the end, on every database (NULLS LAST isn't on MySQL).
            $query->orderByRaw('CASE WHEN rating IS NULL THEN 1 ELSE 0 END')
                ->orderBy('rating', $sort === 'rating' ? 'desc' : 'asc')->orderByDesc('id');
        } else {
            $query->orderByDesc('likes_count')->orderByDesc('replies_count')->orderByDesc('id');
        }

        return $this->paginated($query->with('profile')->paginate(self::PAGE, ['*'], 'page', max(1, $page)), $viewer);
    }

    /**
     * A page of [author]'s reviews (« Commentaires et avis », developer's request, 09/12/2026): its
     * comments on titles with a rating, those [viewer] may see; filtered by the title's type, genre
     * and year and by the rating, sorted (« Mes avis », 09/12/2026). `meta.genres`: the genres of
     * all its reviews, to choose from.
     *
     * @param  array{type?: string|null, genre?: string|null, min_rating?: float|null, max_rating?: float|null, year_from?: int|null, year_to?: int|null, sort?: string}  $filters
     * @return array{data: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, total: int, genres: list<string>}}
     */
    public function reviewsOf(?Profile $viewer, Profile $author, int $page, array $filters = []): array
    {
        $this->rememberTitleFacts($author);
        $reviews = fn () => $this->visible($viewer)->where('profile_id', $author->id)->whereNull('parent_id')
            ->whereNull('tmdb_rating_id')->whereNotNull('rating');
        $query = $reviews();
        if (($type = $filters['type'] ?? null) !== null) {
            $query->where('media_type', $type);
        }
        if (($genre = $filters['genre'] ?? null) !== null && $genre !== '') {
            $query->where('title_genres', 'like', '%|'.str_replace(['%', '_', '|'], '', $genre).'|%');
        }
        if (($min = $filters['min_rating'] ?? null) !== null) {
            $query->where('rating', '>=', $min);
        }
        if (($max = $filters['max_rating'] ?? null) !== null) {
            $query->where('rating', '<=', $max);
        }
        if (($from = $filters['year_from'] ?? null) !== null) {
            $query->where('title_year', '>=', $from);
        }
        if (($to = $filters['year_to'] ?? null) !== null) {
            $query->where('title_year', '<=', $to);
        }
        match ($filters['sort'] ?? 'recent') {
            'oldest' => $query->orderBy('id'),
            'rating' => $query->orderByDesc('rating'),
            'rating_asc' => $query->orderBy('rating'),
            // Without a year at the end, on every database (NULLS LAST isn't on MySQL).
            'year' => $query->orderByRaw('CASE WHEN title_year IS NULL THEN 1 ELSE 0 END')->orderByDesc('title_year'),
            'year_asc' => $query->orderByRaw('CASE WHEN title_year IS NULL THEN 1 ELSE 0 END')->orderBy('title_year'),
            'comments' => $query->orderByDesc('replies_count'),
            'likes' => $query->orderByDesc('likes_count'),
            'views' => $query->orderByDesc('views_count'),
            default => null,
        };
        $query->orderByDesc('id');

        $result = $this->paginated($query->with('profile')->paginate(self::PAGE, ['*'], 'page', max(1, $page)), $viewer);
        $genres = [];
        foreach ($reviews()->whereNotNull('title_genres')->pluck('title_genres') as $list) {
            foreach (explode('|', (string) $list) as $name) {
                if ($name !== '') {
                    $genres[$name] = true;
                }
            }
        }
        $genres = array_keys($genres);
        sort($genres);
        $result['meta']['genres'] = array_values(array_map('strval', $genres));

        return $result;
    }

    /**
     * The year and genres of the titles of [author]'s reviews that don't have them yet (TMDb's
     * cache, one request for many titles; 300 at most at once). Kept for next time when TMDb is
     * down.
     */
    private function rememberTitleFacts(Profile $author): void
    {
        $missing = TitleComment::query()->where('profile_id', $author->id)->whereNull('parent_id')
            ->whereNull('tmdb_rating_id')->whereNotNull('rating')->whereNull('title_genres')
            ->limit(300)->get(['id', 'media_type', 'tmdb_id']);
        if ($missing->isEmpty()) {
            return;
        }
        $snapshots = $this->snapshots->of($missing->map(fn (TitleComment $c) => $c->media_type.':'.$c->tmdb_id)->all());
        if ($snapshots === []) {
            return;
        }
        foreach ($missing as $comment) {
            $snapshot = $snapshots[$comment->media_type.':'.$comment->tmdb_id] ?? null;
            $genres = $snapshot === null ? [] : array_filter($snapshot['genres'], fn (string $g) => $g !== '');
            TitleComment::query()->whereKey($comment->id)->toBase()->update([
                'title_year' => $snapshot['year'] ?? null,
                'title_genres' => $genres === [] ? '' : '|'.implode('|', str_replace('|', '', $genres)).'|',
            ]);
        }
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
     * out), with its title and, on a review, the review's id and author.
     *
     * @return array{data: array<string, mixed>, ancestors: list<array<string, mixed>>, title: array{type: string, id: int, title: string|null}, review: array{id: int, author: array<string, mixed>}|null}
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
        $review = $comment->tmdb_rating_id === null ? null : $comment->review()->with('profile')->first();

        return [
            'data' => $card,
            'ancestors' => $cards,
            'title' => [
                'type' => (string) $comment->media_type,
                'id' => (int) $comment->tmdb_id,
                'title' => $comment->title,
            ],
            /** The review commented; null: a comment on the title. */
            'review' => $review === null ? null : [
                'id' => (int) $review->id,
                'author' => SocialCards::identity($review->profile),
            ],
        ];
    }

    /** Comments on a title, replies included, not those of its reviews (« Commentaires » of its page). */
    public function count(CommentTarget $target): int
    {
        return $target->constrain(TitleComment::query())->whereNull('hidden_at')->count();
    }

    /**
     * [author] comments [target], or answers [parent] (a comment of the same target it can see:
     * 404 otherwise), with maybe a photo or a GIF ([attachment]). The author of [parent] is
     * notified, else the author of the review commented. A text is translated after the response.
     * With a [rating] (a comment on the title, not a reply): also [author]'s review of the title
     * (its rating; its text kept), which marks the title watched.
     *
     * @param  array<string, mixed>|null  $attachment  from CommentPhotos::store or Giphy::find
     */
    public function add(
        Profile $author,
        CommentTarget $target,
        string $body,
        bool $spoilers,
        ?TitleComment $parent = null,
        ?array $attachment = null,
        ?float $rating = null,
    ): TitleComment {
        if ($parent !== null || $target->review !== null) {
            $rating = null;
        }
        // One review per member and title (developer's request, 09/12/2026): the next is an edit.
        if ($rating !== null && $this->myReview($author, $target) !== null) {
            abort(422, __('You have already reviewed this title: edit your review.'));
        }
        if ($parent !== null) {
            $parent->loadMissing('profile');
            abort_if(
                $parent->hidden_at !== null || ! $target->contains($parent) || ! $this->audience->canSee($author, $parent->profile),
                404,
            );
        }
        $key = "{$target->type->value}:{$target->id}";
        $title = $parent?->title ?? $target->review?->title ?? ($this->snapshots->of([$key])[$key]['title'] ?? null);

        $comment = DB::transaction(function () use ($author, $target, $body, $spoilers, $parent, $title, $attachment, $rating) {
            $comment = TitleComment::query()->create([
                'profile_id' => $author->id,
                'media_type' => $target->type->value,
                'tmdb_id' => $target->id,
                'tmdb_rating_id' => $target->review?->id,
                'parent_id' => $parent?->id,
                'title' => $title !== null && $title !== '' ? mb_substr((string) $title, 0, 255) : null,
                'body' => $body,
                'contains_spoilers' => $spoilers,
                'rating' => $rating,
                'attachment' => $attachment,
            ]);
            if ($parent !== null) {
                TitleComment::query()->whereKey($parent->id)->increment('replies_count');
            }

            return $comment;
        });
        $comment->setRelation('profile', $author);
        if ($rating !== null) {
            app(TmdbRatings::class)->save($author, RatingTarget::title($target->type, $target->id), $rating, false, null);
        }
        $notified = [(int) $author->id];
        if ($parent !== null) {
            $this->notifications->notify($parent->profile, $author, SocialNotification::TITLE_COMMENT_REPLY, titleComment: $comment);
            $notified[] = (int) $parent->profile_id;
        } elseif ($target->review !== null) {
            $target->review->loadMissing('profile');
            $this->notifications->notify(
                $target->review->profile, $author, SocialNotification::REVIEW_COMMENT, rating: $target->review, titleComment: $comment,
            );
            $notified[] = (int) $target->review->profile_id;
        }
        $this->notifyMentions($author, $comment, $body, $notified);
        if ($body !== '' && $this->deepl->available()) {
            $id = (int) $comment->id;
            dispatch(fn () => app(self::class)->translate($id))->afterResponse();
        }

        return $comment;
    }

    /**
     * [author]'s review of the title of [target]: its comment on the title with a rating (one per
     * member and title, developer's request, 09/12/2026); null: none.
     */
    public function myReview(Profile $author, CommentTarget $target): ?TitleComment
    {
        if ($target->review !== null) {
            return null;
        }

        return TitleComment::query()->where('profile_id', $author->id)->where('media_type', $target->type->value)
            ->where('tmdb_id', $target->id)->whereNull('parent_id')->whereNull('tmdb_rating_id')
            ->whereNotNull('rating')->whereNull('hidden_at')->latest('id')->first();
    }

    /**
     * [author] edits its [comment] (developer's request, 09/12/2026: a review is edited, not written
     * again): its text, spoilers and rating (on the title only; null: a comment without a review), its
     * attachment kept, removed or replaced by a GIF. The new text is translated again; a rating is
     * also its review's (TmdbRatings).
     *
     * @param  array<string, mixed>|null  $gif  from Giphy::find, replaces the attachment
     */
    public function update(
        Profile $author,
        TitleComment $comment,
        string $body,
        bool $spoilers,
        ?float $rating,
        bool $removeAttachment = false,
        ?array $gif = null,
    ): TitleComment {
        abort_unless((int) $comment->profile_id === (int) $author->id, 403, __('You cannot edit this comment.'));
        if ($comment->parent_id !== null || $comment->tmdb_rating_id !== null) {
            $rating = null;
        }
        if ($rating !== null) {
            $other = TitleComment::query()->where('profile_id', $author->id)->where('media_type', $comment->media_type)
                ->where('tmdb_id', $comment->tmdb_id)->whereNull('parent_id')->whereNull('tmdb_rating_id')
                ->whereNotNull('rating')->whereNull('hidden_at')->whereKeyNot($comment->id)->exists();
            abort_if($other, 422, __('You have already reviewed this title: edit your review.'));
        }
        $old = $comment->attachment;
        $attachment = $gif ?? ($removeAttachment ? null : $old);
        abort_if(
            $body === '' && $attachment === null && $rating === null,
            422,
            __('Write a comment, or add a rating, a photo or a GIF.'),
        );
        $changed = $body !== (string) $comment->body;
        $comment->forceFill([
            'body' => $body,
            'contains_spoilers' => $spoilers,
            'rating' => $rating,
            'attachment' => $attachment,
        ] + ($changed ? ['language' => null, 'translation' => null] : []))->save();
        if ($old !== null && $old !== $attachment) {
            $this->photos->forget([$old]);
        }
        if ($rating !== null) {
            app(TmdbRatings::class)->save(
                $author, RatingTarget::title(MediaType::from((string) $comment->media_type), (int) $comment->tmdb_id), $rating, false, null,
            );
        }
        if ($changed && $body !== '' && $this->deepl->available()) {
            $id = (int) $comment->id;
            dispatch(fn () => app(self::class)->translate($id))->afterResponse();
        }

        return $comment->setRelation('profile', $author);
    }

    /**
     * The usernames mentioned in [body] (« @lea », developer's request, 02/12/2026), lowercase, each
     * once, [MENTIONS] at most; not an address (« lea@example.com »).
     *
     * @return list<string>
     */
    public static function mentions(string $body): array
    {
        preg_match_all('/(?<![A-Za-z0-9_@.])@([A-Za-z0-9_]{3,30})(?![A-Za-z0-9_])/u', $body, $matches);

        return array_slice(array_values(array_unique(array_map(mb_strtolower(...), $matches[1]))), 0, self::MENTIONS);
    }

    /**
     * Notifies the members mentioned in [comment] (`title_comment_mention`), except [notified]
     * (the author, and who already has a reply or a comment on its review) and those who may not
     * see the author (blocked, a private account they don't follow, suspended).
     *
     * @param  list<int>  $notified
     */
    private function notifyMentions(Profile $author, TitleComment $comment, string $body, array $notified): void
    {
        $names = self::mentions($body);
        if ($names === []) {
            return;
        }
        $mentioned = Profile::query()->whereIn(DB::raw('LOWER(username)'), $names)
            ->whereNotIn('id', $notified)->whereNull('suspended_at')->get();
        foreach ($mentioned as $profile) {
            if ($this->audience->canSee($profile, $author)) {
                $this->notifications->notify($profile, $author, SocialNotification::TITLE_COMMENT_MENTION, titleComment: $comment);
            }
        }
    }

    /**
     * The comment [id] translated into French by DeepL, once: `language` is the language DeepL
     * detected, `translation` the French text (null when the comment is in French). Nothing when
     * DeepL can't answer.
     */
    public function translate(int $id): void
    {
        $comment = TitleComment::query()->find($id);
        if ($comment === null || $comment->language !== null || trim((string) $comment->body) === '') {
            return;
        }
        $result = $this->deepl->translate((string) $comment->body, 'FR');
        if ($result === null) {
            return;
        }
        $comment->timestamps = false;
        $comment->forceFill([
            'language' => $result['language'],
            'translation' => $result['language'] === 'fr' || $result['text'] === $comment->body ? null : $result['text'],
        ])->save();
    }

    /**
     * Its author, or the author of the review it is on (403 otherwise); its replies go with it, the
     * deepest first (MySQL cascades 15 levels at most), with their J'aime, notifications and photos.
     */
    public function delete(Profile $profile, TitleComment $comment): void
    {
        $allowed = (int) $comment->profile_id === (int) $profile->id
            || ($comment->tmdb_rating_id !== null && (int) $comment->review()->value('profile_id') === (int) $profile->id);
        abort_unless($allowed, 403, __('You cannot delete this comment.'));
        $attachments = [];
        DB::transaction(function () use ($comment, &$attachments) {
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
                    array_push($attachments, ...TitleComment::query()->whereKey($chunk)->whereNotNull('attachment')->pluck('attachment')->all());
                    TitleComment::query()->whereKey($chunk)->delete();
                }
            }
        });
        $this->photos->forget($attachments);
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
     * « Masquer le commentaire »: [profile] no longer sees [comment] (nor its replies) in the
     * comments it reads; [hidden] false shows it again. The others still see it.
     */
    public function hide(Profile $profile, TitleComment $comment, bool $hidden): void
    {
        if ($hidden) {
            TitleCommentHide::query()->firstOrCreate(
                ['profile_id' => $profile->id, 'title_comment_id' => $comment->id],
                ['created_at' => now()],
            );
        } else {
            TitleCommentHide::query()->where('profile_id', $profile->id)->where('title_comment_id', $comment->id)->delete();
        }
    }

    /**
     * The comments [viewer] sees: not hidden (by the moderation or by itself), by a member it may see.
     *
     * @return Builder<TitleComment>
     */
    private function visible(?Profile $viewer): Builder
    {
        return $this->audience->constrain(TitleComment::query()->whereNull('hidden_at'), $viewer)
            ->when($viewer !== null, fn (Builder $q) => $q->whereNotIn(
                'id',
                TitleCommentHide::query()->select('title_comment_id')->where('profile_id', $viewer->id),
            ));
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
     * The cards of [comments] (their profiles loaded), with what [viewer] liked and the reviews it
     * wrote (it may delete their comments): three queries (with the views).
     *
     * @param  Collection<int, TitleComment>  $comments
     * @return list<array<string, mixed>>
     */
    private function cards(Collection $comments, ?Profile $viewer): array
    {
        // Shown to [viewer]: one view more for each comment of another (one query).
        $seen = $comments->filter(fn (TitleComment $c) => $viewer === null || (int) $c->profile_id !== (int) $viewer->id);
        if ($seen->isNotEmpty()) {
            TitleComment::query()->whereKey($seen->modelKeys())->toBase()->increment('views_count');
            $seen->each(fn (TitleComment $c) => $c->views_count = (int) $c->views_count + 1);
        }
        $liked = $viewer === null || $comments->isEmpty() ? [] : TitleCommentLike::query()
            ->where('profile_id', $viewer->id)->whereIn('title_comment_id', $comments->modelKeys())
            ->pluck('title_comment_id')->map(fn (mixed $id) => (int) $id)->all();
        $reviewIds = $comments->pluck('tmdb_rating_id')->filter()->unique()->values()->all();
        $myReviews = $viewer === null || $reviewIds === [] ? [] : DB::table('tmdb_ratings')
            ->whereIn('id', $reviewIds)->where('profile_id', $viewer->id)->pluck('id')->map(fn (mixed $id) => (int) $id)->all();

        return $comments->map(fn (TitleComment $c) => SocialCards::titleComment(
            $c,
            $viewer,
            in_array((int) $c->id, $liked, true),
            $c->tmdb_rating_id !== null && in_array((int) $c->tmdb_rating_id, $myReviews, true),
        ))->values()->all();
    }
}
