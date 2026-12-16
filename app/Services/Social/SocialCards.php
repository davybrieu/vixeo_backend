<?php

namespace App\Services\Social;

use App\Http\Resources\V1\Tmdb\RatedItemResource;
use App\Models\ListLike;
use App\Models\Profile;
use App\Models\ProfileList;
use App\Models\ProfileListItem;
use App\Models\ReviewLike;
use App\Models\SocialComment;
use App\Models\TitleComment;
use App\Models\TmdbRating;
use App\Services\Tmdb\TmdbFormat as F;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * The same shapes everywhere the social network shows something (feed, title page, member page,
 * review and list pages, messages): a profile, a review, a list, a comment. Each batch costs a
 * fixed number of queries.
 */
class SocialCards
{
    /**
     * A profile in a list or on a card: who it is.
     *
     * @return array{id: int, username: string, name: string, avatar: string|null, photo_url: string|null, bio: string|null, is_private: bool}
     */
    public static function identity(Profile $profile): array
    {
        return [
            'id' => (int) $profile->id,
            'username' => (string) $profile->username,
            'name' => (string) $profile->name,
            'avatar' => $profile->avatar === null ? null : (string) $profile->avatar,
            /** Its own photo, shown instead of the avatar; null = the avatar. */
            'photo_url' => $profile->photoUrl(),
            'bio' => $profile->bio === null ? null : (string) $profile->bio,
            /** Private account: what it publishes is seen by its accepted followers only. */
            'is_private' => (bool) $profile->is_private,
        ];
    }

    /**
     * Reviews with their author, likes and comments, as [viewer] sees them.
     *
     * @param  Collection<int, TmdbRating>  $reviews
     * @return list<array<string, mixed>>
     */
    public function reviews(Collection $reviews, ?Profile $viewer): array
    {
        if ($reviews->isEmpty()) {
            return [];
        }
        $reviews = new EloquentCollection($reviews->values()->all());
        $reviews->loadMissing('profile')->loadCount([
            'likes',
            'comments' => fn ($q) => $q->whereNull('hidden_at'),
        ]);
        $liked = $viewer === null ? [] : ReviewLike::query()->where('profile_id', $viewer->id)
            ->whereIn('tmdb_rating_id', $reviews->modelKeys())->pluck('tmdb_rating_id')->map(intval(...))->all();
        $request = request();
        // Since 09/12/2026 a review of a film or a show is written as a comment on the title with a
        // rating (TitleComments): its text and spoilers, read in one query (feed, developer's
        // request, 16/12/2026: « afficher les reviews »).
        $written = [];
        $titled = $reviews->filter(fn (TmdbRating $r) => $r->season_number === null);
        if ($titled->isNotEmpty()) {
            TitleComment::query()->whereIn('profile_id', $titled->pluck('profile_id')->unique()->values())
                ->whereIn('tmdb_id', $titled->pluck('tmdb_id')->unique()->values())
                ->whereNull('parent_id')->whereNull('tmdb_rating_id')->whereNotNull('rating')->whereNull('hidden_at')
                ->orderBy('id')->get(['id', 'profile_id', 'media_type', 'tmdb_id', 'body', 'contains_spoilers'])
                ->each(function (TitleComment $c) use (&$written) {
                    $written["{$c->profile_id}:{$c->media_type}:{$c->tmdb_id}"] = $c;
                });
        }
        $commentOf = fn (TmdbRating $r): ?TitleComment => $r->season_number === null
            ? ($written["{$r->profile_id}:".($r->type->value === 'movie' ? 'movie' : 'tv').":{$r->tmdb_id}"] ?? null)
            : null;

        return $reviews->map(fn (TmdbRating $review) => [
            ...(new RatedItemResource($review))->toArray($request),
            ...(($c = $commentOf($review)) !== null && trim((string) $c->body) !== '' && trim((string) $review->comment) === ''
                ? ['comment' => (string) $c->body] : []),
            /** The comment on the title that holds this review (since 09/12/2026), null: none. */
            'title_comment_id' => ($c = $commentOf($review)) === null ? null : (int) $c->id,
            'author' => self::identity($review->profile),
            /** Hidden behind « Afficher » until the reader asks. */
            'contains_spoilers' => (bool) $review->contains_spoilers || (bool) ($commentOf($review)?->contains_spoilers),
            'liked' => in_array((int) $review->id, $liked, true),
            'comments_count' => (int) ($review->comments_count ?? 0),
            'is_mine' => $viewer !== null && (int) $review->profile_id === (int) $viewer->id,
        ])->values()->all();
    }

    /**
     * Lists with their author, cover (the first 4 posters), likes and comments.
     *
     * @param  Collection<int, ProfileList>  $lists
     * @return list<array<string, mixed>>
     */
    public function lists(Collection $lists, ?Profile $viewer): array
    {
        if ($lists->isEmpty()) {
            return [];
        }
        $lists = new EloquentCollection($lists->values()->all());
        $lists->loadMissing(['profile', 'items' => fn ($q) => $q->where('position', '<', 4)])->loadCount([
            'likes',
            'comments' => fn ($q) => $q->whereNull('hidden_at'),
        ]);
        $liked = $viewer === null ? [] : ListLike::query()->where('profile_id', $viewer->id)
            ->whereIn('profile_list_id', $lists->modelKeys())->pluck('profile_list_id')->map(intval(...))->all();
        // Movies and TV shows of each list (« 5 séries • 1 film »), in one query.
        $types = [];
        foreach (ProfileListItem::query()->whereIn('profile_list_id', $lists->modelKeys())
            ->groupBy('profile_list_id', 'media_type')->selectRaw('profile_list_id, media_type, COUNT(*) AS total')
            ->toBase()->get() as $row) {
            $types[(int) $row->profile_list_id][(string) $row->media_type] = (int) $row->total;
        }

        return $lists->map(fn (ProfileList $list) => [
            'id' => (int) $list->id,
            'author' => self::identity($list->profile),
            'title' => (string) $list->title,
            'description' => $list->description === null ? null : (string) $list->description,
            'items_count' => (int) $list->items_count,
            'movies_count' => (int) ($types[(int) $list->id]['movie'] ?? 0),
            'shows_count' => (int) ($types[(int) $list->id]['tv'] ?? 0),
            /**
             * Posters of the first 4 titles, w342.
             *
             * @var list<string>
             */
            'cover' => $list->items->take(4)->map(fn ($item) => F::image($item->poster_path, 'w342'))->filter()->values()->all(),
            /**
             * The automatic banner: the backdrops of the first 3 titles (their poster without one),
             * w780, side by side on a slant.
             *
             * @var list<string>
             */
            'backdrops' => $list->items->take(3)->map(fn ($item) => F::image($item->backdrop_path ?? $item->poster_path, 'w780'))->filter()->values()->all(),
            /**
             * The banner: the image imported, else the image of `banner_item` chosen (w1280); null:
             * automatic.
             */
            'banner_url' => ListBanners::url($list->banner_file) ?? F::image($list->banner_path, 'w1280'),
            /** An image imported from the device (`POST /social/lists/{id}/banner`). */
            'banner_imported' => $list->banner_file !== null,
            /** Its page, to share (« Partager »). */
            'share_url' => config('vixeo.app_url').'/lists/'.(int) $list->id,
            /** The title of the banner chosen (`movie:550`); null: automatic. */
            'banner_item' => $list->banner_item === null ? null : (string) $list->banner_item,
            /** The titles it takes: `all`, `tv` or `movie`. */
            'title_type' => (string) ($list->title_type ?? 'all'),
            /** « Autoriser les ajouts de tous ». */
            'open_to_all' => (bool) $list->open_to_all,
            /** The active profile may add titles: its list, or one open to all. */
            'can_add' => $viewer !== null && ((int) $list->profile_id === (int) $viewer->id || ((bool) $list->open_to_all && $viewer->username !== null)),
            'likes_count' => (int) ($list->likes_count ?? 0),
            'liked' => in_array((int) $list->id, $liked, true),
            'comments_count' => (int) ($list->comments_count ?? 0),
            'is_mine' => $viewer !== null && (int) $list->profile_id === (int) $viewer->id,
            'created_at' => (string) $list->created_at?->toIso8601String(),
            'updated_at' => (string) $list->updated_at?->toIso8601String(),
        ])->values()->all();
    }

    /**
     * A comment with its author.
     *
     * @return array{id: int, author: array<string, mixed>, body: string, contains_spoilers: bool, created_at: string, is_mine: bool, can_delete: bool}
     */
    public static function comment(SocialComment $comment, ?Profile $viewer, bool $ownsSubject): array
    {
        $mine = $viewer !== null && (int) $comment->profile_id === (int) $viewer->id;

        return [
            'id' => (int) $comment->id,
            'author' => self::identity($comment->profile),
            'body' => (string) $comment->body,
            'contains_spoilers' => (bool) $comment->contains_spoilers,
            'created_at' => (string) $comment->created_at?->toIso8601String(),
            'is_mine' => $mine,
            /** Its author, or the author of the review or list. */
            'can_delete' => $mine || $ownsSubject,
        ];
    }

    /**
     * A comment on a title or on a review, or a reply (`parent_id`), as the apps show it: its
     * author, text (maybe with spoilers, maybe translated), photo or GIF, J'aime and replies.
     *
     * @return array<string, mixed>
     */
    public static function titleComment(TitleComment $comment, ?Profile $viewer, bool $liked, bool $ownsReview = false): array
    {
        $mine = $viewer !== null && (int) $comment->profile_id === (int) $viewer->id;

        return [
            'id' => (int) $comment->id,
            /** The comment it answers; null: a comment on the title or the review. */
            'parent_id' => $comment->parent_id === null ? null : (int) $comment->parent_id,
            /** The review it is on; null: a comment on the title. */
            'review_id' => $comment->tmdb_rating_id === null ? null : (int) $comment->tmdb_rating_id,
            'author' => self::identity($comment->profile),
            /** May be empty with a photo or a GIF. */
            'body' => (string) $comment->body,
            /** The language it is written in (`en`, `de`…), when it isn't French and was translated. */
            'language' => $comment->translation === null || $comment->language === null ? null : (string) $comment->language,
            /** Its text in French (DeepL), when it is written in another language. */
            'translation' => $comment->translation === null ? null : (string) $comment->translation,
            'attachment' => self::attachment($comment->attachment),
            'contains_spoilers' => (bool) $comment->contains_spoilers,
            /** Its author's rating of the title (0.5 to 10, « Commentaires et avis »); null: none. */
            'rating' => $comment->rating === null ? null : (float) $comment->rating,
            'created_at' => (string) $comment->created_at?->toIso8601String(),
            'likes_count' => (int) $comment->likes_count,
            'replies_count' => (int) $comment->replies_count,
            /** Times others were shown it (lists of comments, its thread), as on Twitter. */
            'views_count' => (int) $comment->views_count,
            /** The active profile likes it. */
            'liked' => $liked,
            'is_mine' => $mine,
            /** Its author, or the author of the review it is on. */
            'can_delete' => $mine || $ownsReview,
            /** Its page in the apps (« Partager le lien »). */
            'share_url' => config('vixeo.app_url').'/comments/'.(int) $comment->id,
            'title' => [
                'type' => (string) $comment->media_type,
                'id' => (int) $comment->tmdb_id,
                'title' => $comment->title,
            ],
        ];
    }

    /**
     * The photo or the GIF of a comment: its address and its size (the apps reserve its place).
     *
     * @return array{kind: string, url: string, width: int, height: int}|null
     */
    public static function attachment(mixed $attachment): ?array
    {
        if (! is_array($attachment)) {
            return null;
        }
        $kind = (string) ($attachment['kind'] ?? '');
        $url = match ($kind) {
            'photo' => is_string($attachment['name'] ?? null) ? CommentPhotos::url($attachment['name']) : null,
            'gif' => is_string($attachment['url'] ?? null) ? $attachment['url'] : null,
            default => null,
        };
        if ($url === null) {
            return null;
        }

        return [
            /** `photo` or `gif` (from GIPHY). */
            'kind' => $kind,
            'url' => (string) $url,
            'width' => (int) ($attachment['width'] ?? 0),
            'height' => (int) ($attachment['height'] ?? 0),
        ];
    }
}
