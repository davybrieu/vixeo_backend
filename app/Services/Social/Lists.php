<?php

namespace App\Services\Social;

use App\Models\ListLike;
use App\Models\Profile;
use App\Models\ProfileList;
use App\Models\ProfileListItem;
use App\Models\SocialNotification;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * The lists of a profile (docs/social.md): a title, a description and up to 100 titles in the
 * chosen order, with likes. A title is kept with what the list shows of it (TitleSnapshots), so
 * showing a list never asks TMDb. A list goes to the feed once it has a title.
 *
 * Its options (developer's request, 15/12/2026, like another app's lists): a banner (automatic: the
 * backdrops of its first titles; or the backdrop of a chosen title), the type of titles it takes
 * (`all`, `tv`, `movie`) and `open_to_all` (any member who sees it adds titles, and removes those
 * they added).
 */
class Lists
{
    public function __construct(
        private TitleSnapshots $snapshots,
        private Activities $activities,
        private SocialNotifications $notifications,
        private Audience $audience,
        private ListBanners $banners,
    ) {}

    /** The types of titles a list takes. */
    public const TITLE_TYPES = ['all', 'tv', 'movie'];

    /**
     * @param  list<string>  $itemIds  `movie:550`, in order
     * @param  array{title_type?: string, open_to_all?: bool, banner?: string|null, banner_image?: string|null}  $options
     */
    public function create(Profile $profile, string $title, ?string $description, array $itemIds = [], array $options = []): ProfileList
    {
        $list = DB::transaction(function () use ($profile, $title, $description, $itemIds, $options) {
            $list = new ProfileList([
                'profile_id' => $profile->id,
                'title' => $title,
                'description' => $description,
            ]);
            $this->applyOptions($list, $options);
            $list->save();
            $this->replaceItems($list, $itemIds);

            return $list;
        });
        $this->published($list);

        return $list;
    }

    /**
     * Changes the title, the description, the options given and, when given, the titles (in their
     * new order).
     *
     * @param  list<string>|null  $itemIds
     * @param  array{title_type?: string, open_to_all?: bool, banner?: string|null, banner_image?: string|null}  $options
     */
    public function update(ProfileList $list, string $title, ?string $description, ?array $itemIds, array $options = []): ProfileList
    {
        DB::transaction(function () use ($list, $title, $description, $itemIds, $options) {
            $list->fill(['title' => $title, 'description' => $description]);
            $this->applyOptions($list, $options);
            if ($itemIds !== null) {
                $this->replaceItems($list, $itemIds);
            }
            $list->save();
            $list->touch();
        });
        $this->published($list);

        return $list;
    }

    /**
     * The type of titles, « ajouts de tous » and the banner (`movie:550`: its backdrop, kept so
     * that showing the list never asks TMDb; null: automatic).
     *
     * @param  array{title_type?: string, open_to_all?: bool, banner?: string|null, banner_image?: string|null}  $options
     */
    private function applyOptions(ProfileList $list, array $options): void
    {
        if (isset($options['title_type']) && in_array($options['title_type'], self::TITLE_TYPES, true)) {
            $list->title_type = $options['title_type'];
        }
        if (array_key_exists('open_to_all', $options)) {
            $list->open_to_all = (bool) $options['open_to_all'];
        }
        if (array_key_exists('banner', $options)) {
            $banner = $options['banner'];
            $image = $options['banner_image'] ?? null;
            if ($banner === null) {
                // Automatic, unless an imported image stays (`banner_file`, changed by its own route).
                $list->banner_item = null;
                $list->banner_path = null;
            } elseif ($banner !== $list->banner_item || ($image !== null && $image !== $list->banner_path)) {
                if ($image === null) {
                    $snapshot = $this->snapshots->of([$banner])[$banner] ?? null;
                    abort_if($snapshot === null, 422, __('This title cannot be found.'));
                    $image = $snapshot['backdrop_path'] ?? $snapshot['poster_path'] ?? null;
                }
                $list->banner_item = $banner;
                $list->banner_path = $image;
                // A title's image replaces an imported one.
                $this->forgetFile($list);
            }
        }
    }

    /** Whether [list] takes [itemId] (its type of titles). */
    public static function takes(ProfileList $list, string $itemId): bool
    {
        $type = (string) ($list->title_type ?? 'all');

        return $type === 'all' || str_starts_with($itemId, "{$type}:");
    }

    public function delete(ProfileList $list): void
    {
        $file = $list->banner_file;
        $list->delete();
        $this->banners->forget([$file]);
    }

    /** [file] becomes the banner of [list], instead of a title's image or the automatic one. */
    public function importBanner(ProfileList $list, UploadedFile $file): void
    {
        $this->banners->store($list, $file);
        $list->forceFill(['banner_item' => null, 'banner_path' => null])->save();
        $list->touch();
    }

    /** The imported banner is removed: automatic again. */
    public function removeBanner(ProfileList $list): void
    {
        $this->banners->remove($list);
    }

    private function forgetFile(ProfileList $list): void
    {
        $file = $list->banner_file;
        if ($file !== null) {
            $list->banner_file = null;
            $this->banners->forget([$file]);
        }
    }

    /**
     * Adds a title at the end, by [by] (its author, or anyone when it is open to all); 422 when the
     * list is full, takes another type of titles, or TMDb doesn't know it.
     */
    public function add(ProfileList $list, string $itemId, ?Profile $by = null): ProfileList
    {
        abort_unless(self::takes($list, $itemId), 422, $list->title_type === 'movie'
            ? __('This list only takes movies.')
            : __('This list only takes TV shows.'));
        $current = $list->items()->get()->map(fn (ProfileListItem $item) => $item->itemId())->all();
        if (! in_array($itemId, $current, true)) {
            abort_if(count($current) >= ProfileList::MAX_ITEMS, 422, __('A list has 100 titles at most.'));
            $addedBy = $by !== null && (int) $by->id !== (int) $list->profile_id ? (int) $by->id : null;
            DB::transaction(function () use ($list, $current, $itemId, $addedBy) {
                $this->replaceItems($list, [...$current, $itemId], [$itemId => $addedBy]);
                $list->touch();
            });
            $this->published($list);
        }

        return $list;
    }

    /** Whether [profile] may remove [itemId] from [list]: its author, or who added it. */
    public function canRemove(ProfileList $list, string $itemId, Profile $profile): bool
    {
        if ((int) $list->profile_id === (int) $profile->id) {
            return true;
        }
        $title = TitleSnapshots::parse($itemId);

        return $title !== null && ProfileListItem::query()->where('profile_list_id', $list->id)
            ->where('media_type', $title[0]->value)->where('tmdb_id', $title[1])
            ->where('added_by', $profile->id)->exists();
    }

    public function remove(ProfileList $list, string $itemId): ProfileList
    {
        $current = $list->items()->get()->map(fn (ProfileListItem $item) => $item->itemId())->all();
        if (in_array($itemId, $current, true)) {
            DB::transaction(function () use ($list, $current, $itemId) {
                $this->replaceItems($list, array_values(array_diff($current, [$itemId])));
                $list->touch();
            });
        }

        return $list;
    }

    public function like(Profile $profile, ProfileList $list): void
    {
        $like = ListLike::query()->firstOrCreate(
            ['profile_id' => $profile->id, 'profile_list_id' => $list->id],
            ['created_at' => now()],
        );
        if ($like->wasRecentlyCreated) {
            $this->notifications->notify($list->profile, $profile, SocialNotification::LIST_LIKE, list: $list);
        }
    }

    public function unlike(Profile $profile, ProfileList $list): void
    {
        ListLike::query()->where('profile_id', $profile->id)->where('profile_list_id', $list->id)->delete();
        $this->notifications->forget($list->profile, $profile, [SocialNotification::LIST_LIKE], list: $list);
    }

    /**
     * A page of the lists of [profile], the most recently changed first, or by [sort].
     *
     * @return LengthAwarePaginator<int, ProfileList>
     */
    public function of(Profile $profile, int $perPage = 20, string $sort = 'recent'): LengthAwarePaginator
    {
        return self::sorted(ProfileList::query()->where('profile_id', $profile->id)->whereNull('hidden_at'), $sort)
            ->paginate($perPage);
    }

    /** Days during which J'aime and comments count more for the trending lists. */
    public const TRENDING_DAYS = 30;

    /**
     * The lists « en tendance » for [viewer] (developer's request, 11/12/2026): those it can see,
     * not its own nor those of muted profiles, 3 titles at least; the J'aime (×3) and comments (×2)
     * of the last [TRENDING_DAYS] days, then all J'aime, then the latest changed.
     *
     * @return Builder<ProfileList>
     */
    public function trending(Profile $viewer): Builder
    {
        $since = now()->subDays(self::TRENDING_DAYS);
        $muted = $this->audience->muted($viewer);

        return $this->audience->constrain(ProfileList::query(), $viewer)
            ->whereNull('hidden_at')->where('items_count', '>=', 3)
            ->where('profile_id', '!=', $viewer->id)
            ->when($muted !== [], fn ($q) => $q->whereNotIn('profile_id', $muted))
            ->withCount('likes as all_likes_count')
            // Subqueries rather than the aliases of withCount: PostgreSQL refuses an alias in an
            // expression of ORDER BY.
            ->orderByRaw(
                '(select count(*) from list_likes where list_likes.profile_list_id = profile_lists.id and list_likes.created_at >= ?) * 3'
                .' + (select count(*) from social_comments where social_comments.profile_list_id = profile_lists.id'
                .' and social_comments.hidden_at is null and social_comments.created_at >= ?) * 2 desc',
                [$since, $since],
            )
            ->orderByDesc('all_likes_count')
            ->latest('updated_at')->latest('id');
    }

    /**
     * [query] of lists sorted (developer's request, 09/12/2026): `recent` (most recently changed),
     * `oldest` (created first), `title` (A to Z), `items` (most titles), `likes`, `comments`.
     *
     * @param  Builder<ProfileList>  $query
     * @return Builder<ProfileList>
     */
    public static function sorted(Builder $query, string $sort): Builder
    {
        match ($sort) {
            'oldest' => $query->oldest('created_at')->oldest('id'),
            'title' => $query->orderBy('title'),
            'items' => $query->orderByDesc('items_count'),
            'likes' => $query->withCount('likes')->orderByDesc('likes_count'),
            'comments' => $query->withCount(['comments' => fn ($q) => $q->whereNull('hidden_at')])->orderByDesc('comments_count'),
            default => null,
        };

        return $query->latest('updated_at')->latest('id');
    }

    /**
     * Ids of the lists of [profile] that have [itemId].
     *
     * @return list<int>
     */
    public function containing(Profile $profile, string $itemId): array
    {
        $title = TitleSnapshots::parse($itemId);
        if ($title === null) {
            return [];
        }

        return ProfileListItem::query()->whereIn('profile_list_id', ProfileList::query()->select('id')->where('profile_id', $profile->id))
            ->where('media_type', $title[0]->value)->where('tmdb_id', $title[1])
            ->pluck('profile_list_id')->map(intval(...))->all();
    }

    /**
     * Sets the titles of [list] in this order, keeping what is known of those already in it.
     *
     * @param  list<string>  $itemIds
     * @param  array<string, int|null>  $addedBy  who added the new titles (null: the author)
     */
    private function replaceItems(ProfileList $list, array $itemIds, array $addedBy = []): void
    {
        $itemIds = array_values(array_unique(array_filter($itemIds, fn (string $id) => TitleSnapshots::parse($id) !== null)));
        abort_if(count($itemIds) > ProfileList::MAX_ITEMS, 422, __('A list has 100 titles at most.'));

        $known = $list->exists
            ? ProfileListItem::query()->where('profile_list_id', $list->id)->get()->keyBy(fn (ProfileListItem $i) => $i->itemId())
            : collect();
        // A new title of another type than the list takes is left out.
        $itemIds = array_values(array_filter($itemIds, fn (string $id) => $known->has($id) || self::takes($list, $id)));
        $missing = array_values(array_filter($itemIds, fn (string $id) => ! $known->has($id)));
        $fetched = $this->snapshots->of($missing);
        abort_if($missing !== [] && $fetched === [] && $known->isEmpty() && $itemIds !== [], 503, __('The catalog is not available right now.'));

        $rows = [];
        foreach ($itemIds as $itemId) {
            $snapshot = $known->has($itemId) ? $known[$itemId]->only(['title', 'year', 'poster_path', 'backdrop_path']) : ($fetched[$itemId] ?? null);
            if ($snapshot === null) {
                continue;
            }
            [$type, $id] = TitleSnapshots::parse($itemId);
            $rows[] = [
                'profile_list_id' => $list->id,
                'position' => count($rows),
                'media_type' => $type->value,
                'tmdb_id' => $id,
                'title' => mb_substr((string) $snapshot['title'], 0, 255),
                'year' => $snapshot['year'] ?? null,
                'poster_path' => $snapshot['poster_path'] ?? null,
                'backdrop_path' => $snapshot['backdrop_path'] ?? null,
                'created_at' => $known->has($itemId) ? $known[$itemId]->created_at : now(),
                'added_by' => $known->has($itemId) ? $known[$itemId]->added_by : ($addedBy[$itemId] ?? null),
            ];
        }

        ProfileListItem::query()->where('profile_list_id', $list->id)->delete();
        foreach (array_chunk($rows, 100) as $chunk) {
            ProfileListItem::query()->insert($chunk);
        }
        $list->items_count = count($rows);
        $list->save();
        $list->unsetRelation('items');
    }

    /** Its first title: the list goes to the feed. */
    private function published(ProfileList $list): void
    {
        if ($list->items_count > 0 && $list->published_at === null) {
            $list->forceFill(['published_at' => now()])->save();
            $this->activities->list($list);
        }
    }
}
