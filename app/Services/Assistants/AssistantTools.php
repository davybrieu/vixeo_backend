<?php

namespace App\Services\Assistants;

use App\Enums\ItemType;
use App\Enums\MediaType;
use App\Enums\RatedType;
use App\Enums\SearchType;
use App\Models\Profile;
use App\Models\ProfileItem;
use App\Models\TmdbRating;
use App\Services\ProfileSync;
use App\Services\Social\Audience;
use App\Services\Tmdb\TitleSummaries;
use App\Services\Tmdb\TmdbCatalog;
use App\Services\Tmdb\TmdbClient;
use App\Services\Tmdb\TmdbFormat;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * The tools of the MCP server (docs/assistants-ia.md): what an AI assistant connected to a member's
 * account reads and does. Names and parameters in English (« movie », « tv »), texts from TMDb in
 * French. Everything goes through the services of the apps: the library is written by ProfileSync
 * only, another member is seen only as the apps see them (Audience: public account or accepted
 * follower, never a blocked one).
 */
class AssistantTools
{
    /** Titles of a page of the library. */
    public const PAGE = 50;

    /** Changes of one mark_watched call (ProfileSync::MAX_PUSH). */
    private const MAX_EPISODES = 500;

    public function __construct(
        private TmdbCatalog $catalog,
        private TmdbClient $tmdb,
        private TitleSummaries $summaries,
        private ProfileSync $sync,
        private Audience $audience,
    ) {}

    /** @return list<array<string, mixed>> the tools, as tools/list gives them */
    public static function definitions(): array
    {
        $type = ['type' => 'string', 'enum' => ['movie', 'tv'], 'description' => '"movie" or "tv" (a TV show).'];
        $id = ['type' => 'integer', 'description' => 'TMDb id of the movie or TV show (from search_titles).'];
        $read = ['readOnlyHint' => true, 'openWorldHint' => false];
        $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];

        return [
            [
                'name' => 'search_titles',
                'title' => 'Search movies and TV shows',
                'description' => 'Searches movies and TV shows by title. Returns their TMDb ids, needed by the other tools.',
                'inputSchema' => self::schema([
                    'query' => ['type' => 'string', 'description' => 'Title or part of it.'],
                    'type' => ['type' => 'string', 'enum' => ['movie', 'tv'], 'description' => 'Only movies or only TV shows (optional).'],
                ], ['query']),
                'annotations' => $read,
            ],
            [
                'name' => 'get_title',
                'title' => 'Details of a movie or TV show',
                'description' => 'Details of a movie or TV show (overview, genres, rating, runtime or seasons, next episode) and its status for the member: in their watchlist (« À voir »), watched, liked, their rating.',
                'inputSchema' => self::schema(['type' => $type, 'id' => $id], ['type', 'id']),
                'annotations' => $read,
            ],
            [
                'name' => 'get_season',
                'title' => 'Episodes of a season',
                'description' => 'The episodes of a season of a TV show, each with whether the member watched it.',
                'inputSchema' => self::schema([
                    'tv_id' => ['type' => 'integer', 'description' => 'TMDb id of the TV show.'],
                    'season' => ['type' => 'integer', 'description' => 'Season number.'],
                ], ['tv_id', 'season']),
                'annotations' => $read,
            ],
            [
                'name' => 'get_watch_providers',
                'title' => 'Where to watch',
                'description' => 'The streaming platforms (subscription, free, with ads, rent, buy) of a movie or TV show in a country, from JustWatch.',
                'inputSchema' => self::schema([
                    'type' => $type,
                    'id' => $id,
                    'country' => ['type' => 'string', 'description' => 'ISO 3166-1 country code, e.g. "FR" (default).'],
                ], ['type', 'id']),
                'annotations' => $read,
            ],
            [
                'name' => 'get_my_library',
                'title' => 'My library',
                'description' => 'The member\'s titles, the most recent first: their watchlist (« À voir »), the titles they watched, the titles they liked, or what they are watching (« Continuer à regarder »).',
                'inputSchema' => self::schema([
                    'collection' => ['type' => 'string', 'enum' => ['watchlist', 'watched', 'liked', 'continue_watching']],
                    'type' => ['type' => 'string', 'enum' => ['movie', 'tv'], 'description' => 'Only movies or only TV shows (optional).'],
                    'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Page of '.self::PAGE.' titles (default 1).'],
                ], ['collection']),
                'annotations' => $read,
            ],
            [
                'name' => 'get_shows_in_progress',
                'title' => 'TV shows in progress',
                'description' => 'The TV shows the member started and did not finish, with the next episode to watch and how many aired episodes remain.',
                'inputSchema' => self::schema([]),
                'annotations' => $read,
            ],
            [
                'name' => 'get_my_ratings',
                'title' => 'My ratings',
                'description' => 'The member\'s ratings of movies and TV shows, out of 5 (half stars), with their comment, the most recent first.',
                'inputSchema' => self::schema([
                    'type' => ['type' => 'string', 'enum' => ['movie', 'tv'], 'description' => 'Only movies or only TV shows (optional).'],
                    'page' => ['type' => 'integer', 'minimum' => 1],
                ]),
                'annotations' => $read,
            ],
            [
                'name' => 'get_recommendations',
                'title' => 'What to watch',
                'description' => 'Movies and TV shows the member has not watched yet, chosen from the titles they liked, rated well and watched. With with_username: for the member and a friend together (titles neither has watched, from both their tastes).',
                'inputSchema' => self::schema([
                    'type' => ['type' => 'string', 'enum' => ['movie', 'tv'], 'description' => 'Only movies or only TV shows (optional).'],
                    'with_username' => ['type' => 'string', 'description' => 'Username of another member to watch with (optional; their account must be visible to the member).'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'description' => 'How many (default 10).'],
                ]),
                'annotations' => $read,
            ],
            [
                'name' => 'get_member',
                'title' => 'A member\'s public profile',
                'description' => 'Another Vixeo member\'s profile, as the member sees it in the app: their recent ratings, liked and watched titles, and watchlist. Private accounts are visible only to their accepted followers.',
                'inputSchema' => self::schema([
                    'username' => ['type' => 'string', 'description' => 'Their username, with or without « @ ».'],
                ], ['username']),
                'annotations' => $read,
            ],
            [
                'name' => 'mark_watched',
                'title' => 'Mark as watched',
                'description' => 'Marks a movie, a whole TV show, a season (all its aired episodes) or an episode as watched, or not watched (watched=false). With include_previous, an episode and all the episodes before it are marked.',
                'inputSchema' => self::schema([
                    'type' => $type,
                    'id' => $id,
                    'season' => ['type' => 'integer', 'description' => 'TV show: the season (optional).'],
                    'episode' => ['type' => 'integer', 'description' => 'TV show: the episode of the season (optional).'],
                    'include_previous' => ['type' => 'boolean', 'description' => 'With season and episode: also every episode before (default false).'],
                    'watched' => ['type' => 'boolean', 'description' => 'false to mark as not watched (default true).'],
                ], ['type', 'id']),
                'annotations' => $write,
            ],
            [
                'name' => 'set_watchlist',
                'title' => 'Add to or remove from the watchlist',
                'description' => 'Adds a movie or TV show to the member\'s watchlist (« À voir »), or removes it (in_watchlist=false).',
                'inputSchema' => self::schema([
                    'type' => $type,
                    'id' => $id,
                    'in_watchlist' => ['type' => 'boolean', 'description' => 'Default true.'],
                ], ['type', 'id']),
                'annotations' => $write,
            ],
            [
                'name' => 'set_liked',
                'title' => 'Like a title',
                'description' => 'Likes a movie or TV show (« J\'aime », seen by the member\'s followers), or no longer (liked=false).',
                'inputSchema' => self::schema([
                    'type' => $type,
                    'id' => $id,
                    'liked' => ['type' => 'boolean', 'description' => 'Default true.'],
                ], ['type', 'id']),
                'annotations' => $write,
            ],
        ];
    }

    /** The names of the tools that change the member's library. */
    public const WRITES = ['mark_watched', 'set_watchlist', 'set_liked'];

    /**
     * Runs a tool for [profile]. Throws AssistantToolError for a mistake of the assistant (shown
     * to it), never for a fault of Vixeo.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function call(Profile $profile, string $name, array $arguments): array
    {
        $args = new ToolArguments($arguments);

        return match ($name) {
            'search_titles' => $this->search($args->string('query', max: 200), $args->type(required: false)),
            'get_title' => $this->title($profile, $args->type(), $args->id()),
            'get_season' => $this->season($profile, $args->int('tv_id', min: 1), $args->int('season', min: 0)),
            'get_watch_providers' => $this->providers($args->type(), $args->id(), $args->country()),
            'get_my_library' => $this->library($profile, $args->enum('collection', ['watchlist', 'watched', 'liked', 'continue_watching']), $args->type(required: false), $args->page()),
            'get_shows_in_progress' => $this->showsInProgress($profile),
            'get_my_ratings' => $this->ratings($profile, $args->type(required: false), $args->page()),
            'get_recommendations' => $this->recommendations($profile, $args->type(required: false), $args->optionalString('with_username'), $args->int('limit', min: 1, max: 20, default: 10)),
            'get_member' => $this->member($profile, $args->string('username', max: 31)),
            'mark_watched' => $this->markWatched($profile, $args->type(), $args->id(), $args->optionalInt('season', min: 0), $args->optionalInt('episode', min: 1), $args->bool('include_previous', false), $args->bool('watched', true)),
            'set_watchlist' => $this->setGroup($profile, $args->type(), $args->id(), 'favorite', $args->bool('in_watchlist', true)),
            'set_liked' => $this->setGroup($profile, $args->type(), $args->id(), 'liked', $args->bool('liked', true)),
            default => throw new AssistantToolError("Unknown tool: {$name}."),
        };
    }

    /** @return array<string, mixed> */
    private function search(string $query, ?MediaType $type): array
    {
        $types = $type === null ? [MediaType::Movie, MediaType::Tv] : [$type];
        $results = [];
        foreach ($types as $kind) {
            $page = $this->catalog->searchType(SearchType::from($kind->value), $query);
            foreach (array_slice($page['results'], 0, 10) as $item) {
                $results[] = self::brief($item, $kind);
            }
        }

        return ['results' => $results];
    }

    /** @return array<string, mixed> */
    private function title(Profile $profile, MediaType $type, int $id): array
    {
        $title = $this->details($type, $id);
        $items = $this->items($profile, ["{$type->value}:{$id}"]);
        $item = $items->first();
        $rating = TmdbRating::query()->where('profile_id', $profile->id)
            ->where('type', $type === MediaType::Movie ? RatedType::Movie : RatedType::Tv)
            ->where('tmdb_id', $id)->first();

        $data = [
            ...self::brief($title, $type),
            'original_title' => TmdbFormat::string($title, $type === MediaType::Movie ? 'original_title' : 'original_name'),
            'overview' => TmdbFormat::string($title, 'overview'),
            'genres' => array_values(array_filter(array_map(
                fn (mixed $genre) => is_array($genre) ? TmdbFormat::string($genre, 'name') : null,
                TmdbFormat::array($title, 'genres'),
            ))),
            'tagline' => TmdbFormat::string($title, 'tagline'),
            'link' => rtrim((string) config('vixeo.app_url', 'https://vixeo.app'), '/')."/title/{$type->value}/{$id}",
        ];
        if ($type === MediaType::Movie) {
            $data['runtime_minutes'] = TmdbFormat::int($title, 'runtime') ?: null;
        } else {
            $data += self::showFacts($title);
        }
        $data['me'] = [
            'in_watchlist' => (bool) $item?->is_favorite,
            'watched' => (bool) $item?->is_watched,
            'liked' => (bool) $item?->is_liked,
            'my_rating_out_of_5' => $rating === null ? null : round($rating->value / 2, 1),
        ];

        return $data;
    }

    /** @return array<string, mixed> */
    private function season(Profile $profile, int $showId, int $number): array
    {
        $season = $this->tmdbOr404(fn () => $this->catalog->season($showId, $number));
        $watched = $this->watchedEpisodes($profile, [$showId])[$showId] ?? [];
        $today = now()->toDateString();

        return [
            'tv_id' => $showId,
            'season' => $number,
            'name' => TmdbFormat::string($season, 'name'),
            'episodes' => array_map(fn (array $episode) => [
                'episode' => TmdbFormat::int($episode, 'episode_number'),
                'name' => TmdbFormat::string($episode, 'name'),
                'air_date' => TmdbFormat::string($episode, 'air_date'),
                'aired' => ($date = TmdbFormat::string($episode, 'air_date')) !== null && $date <= $today,
                'runtime_minutes' => TmdbFormat::int($episode, 'runtime') ?: null,
                'overview' => self::short(TmdbFormat::string($episode, 'overview')),
                'watched' => isset($watched[$number.':'.TmdbFormat::int($episode, 'episode_number')]),
            ], array_values(array_filter(TmdbFormat::array($season, 'episodes'), 'is_array'))),
        ];
    }

    /** @return array<string, mixed> */
    private function providers(MediaType $type, int $id, string $country): array
    {
        $providers = $this->tmdbOr404(fn () => $this->tmdb->get("{$type->value}/{$id}/watch/providers", [], 'details'));
        $region = $providers['results'][$country] ?? [];
        $region = is_array($region) ? $region : [];
        $names = fn (string $kind) => array_values(array_filter(array_map(
            fn (mixed $provider) => is_array($provider) ? TmdbFormat::string($provider, 'provider_name') : null,
            is_array($region[$kind] ?? null) ? $region[$kind] : [],
        )));

        return [
            'type' => $type->value,
            'id' => $id,
            'country' => $country,
            'subscription' => $names('flatrate'),
            'free' => $names('free'),
            'with_ads' => $names('ads'),
            'rent' => $names('rent'),
            'buy' => $names('buy'),
            'source' => 'JustWatch',
        ];
    }

    /** @return array<string, mixed> */
    private function library(Profile $profile, string $collection, ?MediaType $type, int $page): array
    {
        $query = ProfileItem::query()->where('profile_id', $profile->id)->where('source', 'tmdb')
            ->whereIn('type', $type === null ? [ItemType::Movie, ItemType::Tv] : [ItemType::from($type->value)]);
        match ($collection) {
            'watchlist' => $query->where('is_favorite', true)->orderByDesc('favorited_at'),
            'watched' => $query->where('is_watched', true)->orderByDesc('watched_at'),
            'liked' => $query->where('is_liked', true)->orderByDesc('liked_at'),
            default => $query->continueWatching(),
        };
        $total = (clone $query)->count();
        $items = $query->orderByDesc('id')->forPage($page, self::PAGE)->get();

        return [
            'collection' => $collection,
            'page' => $page,
            'total' => $total,
            'has_more' => $page * self::PAGE < $total,
            'titles' => $items->map(fn (ProfileItem $item) => [
                ...self::itemRef($item),
                'title' => $item->title,
                'year' => $item->year,
                'added_at' => match ($collection) {
                    'watchlist' => $item->favorited_at?->toIso8601String(),
                    'watched' => $item->watched_at?->toIso8601String(),
                    'liked' => $item->liked_at?->toIso8601String(),
                    default => $item->last_engaged_at?->toIso8601String(),
                },
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function showsInProgress(Profile $profile): array
    {
        // Each show with episodes watched, the most recent first.
        $latest = ProfileItem::query()->where('profile_id', $profile->id)->where('type', ItemType::Episode)
            ->where('is_watched', true)->where('parent_item_id', 'like', 'tv:%')
            ->selectRaw('parent_item_id, max(watched_at) as last_watched_at')
            ->groupBy('parent_item_id')->orderByDesc('last_watched_at')->limit(40)->get();
        $ids = $latest->map(fn ($row) => (int) substr((string) $row->parent_item_id, 3))->filter()->values()->all();
        if ($ids === []) {
            return ['shows' => []];
        }
        // A show marked watched as a whole is finished.
        $finished = ProfileItem::query()->where('profile_id', $profile->id)->where('type', ItemType::Tv)
            ->where('is_watched', true)->whereIn('item_id', array_map(fn (int $id) => "tv:{$id}", $ids))
            ->pluck('item_id')->all();
        $watched = $this->watchedEpisodes($profile, $ids);
        $details = $this->summaries->shows($ids);

        $shows = [];
        foreach ($latest as $row) {
            $id = (int) substr((string) $row->parent_item_id, 3);
            $show = $details[$id] ?? null;
            if ($show === null || in_array("tv:{$id}", $finished, true)) {
                continue;
            }
            $aired = self::airedEpisodes($show);
            $seen = $watched[$id] ?? [];
            $remaining = array_values(array_filter($aired, fn (string $key) => ! isset($seen[$key])));
            if ($remaining === []) {
                continue;
            }
            [$season, $episode] = array_map('intval', explode(':', $remaining[0]));
            $shows[] = [
                'type' => 'tv',
                'id' => $id,
                'title' => TmdbFormat::string($show, 'name'),
                'status' => TmdbFormat::string($show, 'status'),
                'watched_episodes' => count(array_intersect_key($seen, array_flip($aired))),
                'aired_episodes' => count($aired),
                'remaining_episodes' => count($remaining),
                'next_episode' => ['season' => $season, 'episode' => $episode],
                'last_watched_at' => $row->last_watched_at === null ? null : now()->parse($row->last_watched_at)->toIso8601String(),
            ];
            if (count($shows) === 20) {
                break;
            }
        }

        return ['shows' => $shows];
    }

    /** @return array<string, mixed> */
    private function ratings(Profile $profile, ?MediaType $type, int $page): array
    {
        $query = TmdbRating::query()->where('profile_id', $profile->id)
            ->whereIn('type', $type === null ? [RatedType::Movie, RatedType::Tv] : [RatedType::from($type->value)])
            ->orderByDesc('rated_at');
        $total = (clone $query)->count();

        return [
            'page' => $page,
            'total' => $total,
            'has_more' => $page * self::PAGE < $total,
            'ratings' => $query->forPage($page, self::PAGE)->get()->map(fn (TmdbRating $rating) => [
                'type' => $rating->type->value,
                'id' => $rating->tmdb_id,
                'title' => $rating->title,
                'rating_out_of_5' => round($rating->value / 2, 1),
                'comment' => $rating->comment,
                'rated_at' => $rating->rated_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function recommendations(Profile $profile, ?MediaType $type, ?string $withUsername, int $limit): array
    {
        $profiles = [$profile];
        if ($withUsername !== null) {
            $profiles[] = $this->visibleMember($profile, $withUsername);
        }

        // Seeds: liked titles, titles rated 4/5 or more, then the latest watched ones.
        $seeds = [];
        $seen = [];
        foreach ($profiles as $who) {
            $liked = ProfileItem::query()->where('profile_id', $who->id)->where('source', 'tmdb')
                ->whereIn('type', [ItemType::Movie, ItemType::Tv])->where('is_liked', true)
                ->orderByDesc('liked_at')->limit(6)->get();
            $rated = TmdbRating::query()->where('profile_id', $who->id)->whereIn('type', [RatedType::Movie, RatedType::Tv])
                ->where('value', '>=', 8)->orderByDesc('rated_at')->limit(6)->get();
            $recent = ProfileItem::query()->where('profile_id', $who->id)->where('source', 'tmdb')
                ->whereIn('type', [ItemType::Movie, ItemType::Tv])->where('is_watched', true)
                ->orderByDesc('watched_at')->limit(4)->get();
            foreach ([...$liked, ...$rated, ...$recent] as $source) {
                $key = $source instanceof TmdbRating ? $source->type->value.':'.$source->tmdb_id : $source->item_id;
                $seeds[$key] ??= ['key' => $key, 'title' => (string) $source->title, 'weight' => $source instanceof ProfileItem && $source->is_watched && ! $source->is_liked ? 1 : 2];
            }
            // What either of them watched is not proposed.
            foreach (ProfileItem::query()->where('profile_id', $who->id)->where('source', 'tmdb')
                ->whereIn('type', [ItemType::Movie, ItemType::Tv])->where('is_watched', true)->pluck('item_id') as $watched) {
                $seen[$watched] = true;
            }
        }
        $seeds = array_slice(array_values($seeds), 0, 10);

        if ($seeds === []) {
            return ['based_on' => [], 'note' => 'No liked, rated or watched title yet: these are this week\'s trends.', 'titles' => $this->trending($type, $limit, $seen)];
        }

        $scores = [];
        foreach ($seeds as $seed) {
            [$kind, $id] = explode(':', $seed['key']);
            try {
                $page = $this->catalog->recommendations(MediaType::from($kind), (int) $id);
            } catch (Throwable) {
                continue;
            }
            foreach (array_slice($page['results'], 0, 20) as $rank => $item) {
                $itemType = TmdbFormat::mediaType($item['media_type'] ?? $kind);
                $key = $itemType->value.':'.(int) ($item['id'] ?? 0);
                if (isset($seen[$key]) || ($type !== null && $itemType !== $type)) {
                    continue;
                }
                $scores[$key] ??= ['item' => $item, 'type' => $itemType, 'score' => 0.0, 'because' => []];
                $scores[$key]['score'] += $seed['weight'] * (1 - $rank / 40);
                if (! in_array($seed['title'], $scores[$key]['because'], true) && count($scores[$key]['because']) < 3) {
                    $scores[$key]['because'][] = $seed['title'];
                }
            }
        }
        uasort($scores, fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return [
            'based_on' => array_column($seeds, 'title'),
            'titles' => array_values(array_map(fn (array $entry) => [
                ...self::brief($entry['item'], $entry['type']),
                'overview' => self::short(TmdbFormat::string($entry['item'], 'overview')),
                'because_of' => $entry['because'],
            ], array_slice($scores, 0, $limit))),
        ];
    }

    /** @return array<string, mixed> */
    private function member(Profile $viewer, string $username): array
    {
        $member = $this->visibleMember($viewer, $username);
        $titles = fn (string $column, string $date, int $limit) => ProfileItem::query()
            ->where('profile_id', $member->id)->where('source', 'tmdb')->whereIn('type', [ItemType::Movie, ItemType::Tv])
            ->where($column, true)->orderByDesc($date)->limit($limit)->get()
            ->map(fn (ProfileItem $item) => [...self::itemRef($item), 'title' => $item->title, 'year' => $item->year])->all();

        return [
            'username' => $member->username,
            'name' => $member->name,
            'bio' => $member->bio,
            'is_private' => (bool) $member->is_private,
            'watched_count' => ProfileItem::query()->where('profile_id', $member->id)
                ->whereIn('type', [ItemType::Movie, ItemType::Tv])->where('is_watched', true)->count(),
            'recent_ratings' => TmdbRating::query()->where('profile_id', $member->id)
                ->whereIn('type', [RatedType::Movie, RatedType::Tv])->whereNull('hidden_at')
                ->orderByDesc('rated_at')->limit(20)->get()
                ->map(fn (TmdbRating $rating) => [
                    'type' => $rating->type->value,
                    'id' => $rating->tmdb_id,
                    'title' => $rating->title,
                    'rating_out_of_5' => round($rating->value / 2, 1),
                    // A spoiler stays hidden, as in the apps.
                    'comment' => $rating->contains_spoilers ? null : $rating->comment,
                ])->all(),
            'liked' => $titles('is_liked', 'liked_at', 30),
            'recently_watched' => $titles('is_watched', 'watched_at', 30),
            'watchlist' => $titles('is_favorite', 'favorited_at', 30),
            'link' => rtrim((string) config('vixeo.app_url', 'https://vixeo.app'), '/').'/member/'.$member->username,
        ];
    }

    /** @return array<string, mixed> */
    private function markWatched(Profile $profile, MediaType $type, int $id, ?int $season, ?int $episode, bool $includePrevious, bool $watched): array
    {
        $title = $this->details($type, $id);
        $snapshot = self::snapshot($title, $type);
        $at = now()->toIso8601String();
        $groups = ['watched' => ['value' => $watched, 'at' => $at]];
        if ($watched) {
            // A finished title leaves « Continuer à regarder », as in the apps.
            $groups['progress'] = ['position_ms' => 0, 'continue_watching' => false, 'at' => $at];
        }

        if ($type === MediaType::Movie || $season === null) {
            if ($episode !== null) {
                throw new AssistantToolError('An episode needs its season.');
            }
            $this->sync->push($profile, [[...$snapshot, 'source' => 'tmdb', 'item_id' => "{$type->value}:{$id}", 'type' => $type->value, ...$groups]]);

            return ['done' => true, 'marked' => $snapshot['title'], 'watched' => $watched];
        }

        $episodes = match (true) {
            $episode === null => $this->seasonEpisodes($id, $season),
            $includePrevious => self::airedEpisodes($title, upTo: [$season, $episode]),
            default => ["{$season}:{$episode}"],
        };
        if ($episode !== null && $includePrevious && ! in_array("{$season}:{$episode}", $episodes, true)) {
            $episodes[] = "{$season}:{$episode}";
        }
        if ($episodes === []) {
            throw new AssistantToolError('This season has no aired episode.');
        }
        $episodes = array_slice($episodes, -self::MAX_EPISODES);

        $this->sync->push($profile, array_map(function (string $key) use ($snapshot, $id, $groups) {
            [$s, $e] = array_map('intval', explode(':', $key));

            return [
                ...$snapshot,
                'source' => 'tmdb',
                'item_id' => "episode:{$id}:{$s}:{$e}",
                'type' => 'episode',
                'parent_item_id' => "tv:{$id}",
                'season_number' => $s,
                'episode_number' => $e,
                ...$groups,
            ];
        }, $episodes));

        return ['done' => true, 'show' => $snapshot['title'], 'episodes_marked' => count($episodes), 'watched' => $watched];
    }

    /** @return array<string, mixed> */
    private function setGroup(Profile $profile, MediaType $type, int $id, string $group, bool $value): array
    {
        $snapshot = self::snapshot($this->details($type, $id), $type);
        $this->sync->push($profile, [[
            ...$snapshot,
            'source' => 'tmdb',
            'item_id' => "{$type->value}:{$id}",
            'type' => $type->value,
            $group => ['value' => $value, 'at' => now()->toIso8601String()],
        ]]);

        return ['done' => true, 'title' => $snapshot['title'], $group === 'favorite' ? 'in_watchlist' : 'liked' => $value];
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** A member the active profile sees, as in the apps (404: unknown, suspended or blocked; private). */
    private function visibleMember(Profile $viewer, string $username): Profile
    {
        $member = Profile::query()->where('username', mb_strtolower(ltrim(trim($username), '@')))
            ->whereNull('suspended_at')->first();
        if ($member === null || $this->audience->isBlocked($viewer, $member) || ! $member->isSocial()) {
            throw new AssistantToolError("No member @{$username}.");
        }
        if (! $this->audience->canSee($viewer, $member)) {
            throw new AssistantToolError("@{$member->username} has a private account: only their accepted followers see it.");
        }

        return $member;
    }

    /** TMDb details of a title (cached, with the IMDb rating). @return array<string, mixed> */
    private function details(MediaType $type, int $id): array
    {
        $title = $this->tmdbOr404(fn () => $this->summaries->titles([[$type, $id]])[0] ?? null);
        if (! is_array($title)) {
            throw new AssistantToolError("No {$type->value} with the TMDb id {$id}.");
        }

        return $title;
    }

    /** @template T @param callable(): T $call @return T */
    private function tmdbOr404(callable $call): mixed
    {
        try {
            return $call();
        } catch (NotFoundHttpException) {
            throw new AssistantToolError('TMDb does not know this title or season.');
        }
    }

    /**
     * @param  list<string>  $itemIds
     * @return Collection<int, ProfileItem>
     */
    private function items(Profile $profile, array $itemIds): Collection
    {
        return ProfileItem::query()->where('profile_id', $profile->id)->where('source', 'tmdb')->whereIn('item_id', $itemIds)->get();
    }

    /**
     * Episodes watched of each show, as "season:episode" keys.
     *
     * @param  list<int>  $showIds
     * @return array<int, array<string, true>>
     */
    private function watchedEpisodes(Profile $profile, array $showIds): array
    {
        $episodes = [];
        ProfileItem::query()->where('profile_id', $profile->id)->where('type', ItemType::Episode)->where('is_watched', true)
            ->whereIn('parent_item_id', array_map(fn (int $id) => "tv:{$id}", $showIds))
            ->select(['parent_item_id', 'season_number', 'episode_number'])
            ->each(function (ProfileItem $item) use (&$episodes) {
                $episodes[(int) substr((string) $item->parent_item_id, 3)][$item->season_number.':'.$item->episode_number] = true;
            });

        return $episodes;
    }

    /** @return list<string> the aired episodes of a season, "season:episode" */
    private function seasonEpisodes(int $showId, int $number): array
    {
        $season = $this->tmdbOr404(fn () => $this->catalog->season($showId, $number));
        $today = now()->toDateString();

        return array_values(array_filter(array_map(function (mixed $episode) use ($number, $today) {
            $date = is_array($episode) ? TmdbFormat::string($episode, 'air_date') : null;
            $n = is_array($episode) ? TmdbFormat::int($episode, 'episode_number') : null;

            return $date !== null && $date <= $today && $n !== null ? "{$number}:{$n}" : null;
        }, TmdbFormat::array($season, 'episodes'))));
    }

    /**
     * The aired episodes of a show from its details (seasons and last episode aired; specials left
     * out), in order, as "season:episode"; up to [upTo] when given.
     *
     * @param  array<string, mixed>  $show
     * @param  array{int, int}|null  $upTo
     * @return list<string>
     */
    private static function airedEpisodes(array $show, ?array $upTo = null): array
    {
        $last = is_array($show['last_episode_to_air'] ?? null) ? $show['last_episode_to_air'] : null;
        $limit = $upTo ?? ($last === null ? null : [(int) ($last['season_number'] ?? 0), (int) ($last['episode_number'] ?? 0)]);
        if ($limit === null) {
            return [];
        }
        $seasons = array_values(array_filter(TmdbFormat::array($show, 'seasons'), fn (mixed $season) => is_array($season) && (int) ($season['season_number'] ?? 0) >= 1));
        usort($seasons, fn (array $a, array $b) => (int) $a['season_number'] <=> (int) $b['season_number']);

        $keys = [];
        foreach ($seasons as $season) {
            $number = (int) $season['season_number'];
            if ($number > $limit[0]) {
                break;
            }
            $count = $number === $limit[0] ? $limit[1] : (int) ($season['episode_count'] ?? 0);
            for ($episode = 1; $episode <= $count && count($keys) < self::MAX_EPISODES * 4; $episode++) {
                $keys[] = "{$number}:{$episode}";
            }
        }

        return $keys;
    }

    /** @param array<string, mixed> $show @return array<string, mixed> */
    private static function showFacts(array $show): array
    {
        $next = is_array($show['next_episode_to_air'] ?? null) ? $show['next_episode_to_air'] : null;

        return [
            'status' => TmdbFormat::string($show, 'status'),
            'number_of_seasons' => TmdbFormat::int($show, 'number_of_seasons'),
            'number_of_episodes' => TmdbFormat::int($show, 'number_of_episodes'),
            'seasons' => array_values(array_map(fn (array $season) => [
                'season' => (int) ($season['season_number'] ?? 0),
                'name' => TmdbFormat::string($season, 'name'),
                'episode_count' => TmdbFormat::int($season, 'episode_count'),
                'air_date' => TmdbFormat::string($season, 'air_date'),
            ], array_filter(TmdbFormat::array($show, 'seasons'), 'is_array'))),
            'next_episode_to_air' => $next === null ? null : [
                'season' => TmdbFormat::int($next, 'season_number'),
                'episode' => TmdbFormat::int($next, 'episode_number'),
                'name' => TmdbFormat::string($next, 'name'),
                'air_date' => TmdbFormat::string($next, 'air_date'),
            ],
        ];
    }

    /** What a list says of a title. @param array<string, mixed> $item @return array<string, mixed> */
    private static function brief(array $item, MediaType $type): array
    {
        $date = TmdbFormat::string($item, $type === MediaType::Movie ? 'release_date' : 'first_air_date');
        $imdb = is_array($item['imdb_rating'] ?? null) ? $item['imdb_rating'] : null;
        $tmdb = (float) ($item['vote_average'] ?? 0);

        return [
            'type' => $type->value,
            'id' => (int) ($item['id'] ?? 0),
            'title' => TmdbFormat::string($item, $type === MediaType::Movie ? 'title' : 'name'),
            'year' => TmdbFormat::year($date),
            'rating' => is_numeric($imdb['rating'] ?? null)
                ? ['source' => 'IMDb', 'value' => (float) $imdb['rating'], 'out_of' => 10]
                : ($tmdb > 0 ? ['source' => 'TMDb', 'value' => round($tmdb, 1), 'out_of' => 10] : null),
        ];
    }

    /** What the library keeps of a title (ProfileSync's display snapshot). @param array<string, mixed> $title @return array<string, mixed> */
    private static function snapshot(array $title, MediaType $type): array
    {
        $date = TmdbFormat::string($title, $type === MediaType::Movie ? 'release_date' : 'first_air_date');

        return array_filter([
            'title' => TmdbFormat::string($title, $type === MediaType::Movie ? 'title' : 'name') ?? 'Sans titre',
            'year' => TmdbFormat::year($date),
            'poster_url' => TmdbFormat::image(TmdbFormat::string($title, 'poster_path'), 'w342'),
            'backdrop_url' => TmdbFormat::image(TmdbFormat::string($title, 'backdrop_path'), 'w780'),
        ], fn ($value) => $value !== null);
    }

    /** @return array{type: string, id: int} */
    private static function itemRef(ProfileItem $item): array
    {
        [$type, $id] = array_pad(explode(':', $item->item_id, 2), 2, '0');

        return ['type' => $type, 'id' => (int) $id];
    }

    /**
     * @param  array<string, true>  $exclude
     * @return list<array<string, mixed>>
     */
    private function trending(?MediaType $type, int $limit, array $exclude): array
    {
        $kind = $type?->value ?? 'all';
        $page = $this->tmdb->get("trending/{$kind}/week", [], 'lists');
        $titles = [];
        foreach (is_array($page['results'] ?? null) ? $page['results'] : [] as $item) {
            if (! is_array($item) || ! in_array($item['media_type'] ?? $kind, ['movie', 'tv'], true)) {
                continue;
            }
            $itemType = MediaType::from((string) ($item['media_type'] ?? $kind));
            if (isset($exclude[$itemType->value.':'.(int) ($item['id'] ?? 0)])) {
                continue;
            }
            $titles[] = [...self::brief($item, $itemType), 'overview' => self::short(TmdbFormat::string($item, 'overview'))];
            if (count($titles) === $limit) {
                break;
            }
        }

        return $titles;
    }

    private static function short(?string $text, int $max = 300): ?string
    {
        return $text === null ? null : (mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)).'…' : $text);
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private static function schema(array $properties, array $required = []): array
    {
        return array_filter([
            'type' => 'object',
            'properties' => (object) $properties,
            'required' => $required,
            'additionalProperties' => false,
        ], fn ($value) => $value !== []);
    }
}
