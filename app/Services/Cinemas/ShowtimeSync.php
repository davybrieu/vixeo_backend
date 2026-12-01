<?php

namespace App\Services\Cinemas;

use App\Models\Cinema;
use App\Models\CinemaArea;
use App\Models\CinemaMovie;
use App\Models\CinemaShowtime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The copy of API Cinéma's cinemas and showtimes (docs/cinemas.md), one run of `cinemas:sync`
 * every 30 minutes (and right after a look at a place never copied), as many requests as
 * [ApiCinema::allowance] gives. Old showtimes cleaned first (before today), films shown nowhere
 * forgotten. Then, by `services.api_cinema.scope`:
 *
 * - `nearby` (by default: the free plan's 100 requests a week can't copy a country): the places
 *   the apps looked at (CinemaAreas), one after the other, the never copied first: their cinemas
 *   (`near`, `radius_km`, every week), then a **walk** of their showtimes from now to the end of
 *   the `services.api_cinema.days` days, page by page (cursor kept between runs): new ones added,
 *   known ones updated; at its end, the showtimes of its cinemas and days it didn't see are
 *   deleted (cancelled or removed). A place is walked again after `refresh_hours`.
 * - `country`: the catalogue of cinemas walked every week, then a **full walk** of every showtime
 *   of the country, from now to the end of the days, ended the same way. Then **incremental**
 *   walks (`updated_since`, the `syncedAt` of the previous walk): only what changed, removed
 *   showtimes included (`removedAt`). A plan without `updated_since` (403 `plan_required`), or a
 *   checkpoint older than API Cinéma keeps removals (30 days), goes back to full walks.
 *
 * Every write is an upsert by API Cinéma's id: a page read twice changes nothing. Walks are
 * numbered by one counter (`walks`), so a showtime's `walk` says which walk saw it last.
 */
class ShowtimeSync
{
    /** The catalogue of cinemas is walked again after this many days. */
    public const CINEMAS_EVERY_DAYS = 7;

    /** API Cinéma keeps removed showtimes 30 days: an older checkpoint needs a full walk. */
    public const INCREMENTAL_MAX_DAYS = 29;

    /** API Cinéma's largest page: it brings it down to the plan's maximum without an error. */
    public const PAGE_SIZE = 1000;

    public const VERSIONS = ['VF', 'VO', 'VOST', 'VFST', 'DUB', 'UNKNOWN'];

    public const FORMATS = ['2D', '3D', 'IMAX', '4DX', 'DOLBY', 'SCREENX', 'RPX', 'XD', 'PLF', 'UNKNOWN'];

    public function __construct(
        private ApiCinema $api,
        private SyncState $state,
    ) {}

    /**
     * One run. [maxRequests]: at most this many requests (default: the ones earned,
     * ApiCinema::allowance); [restart]: new walks of the showtimes.
     *
     * @return array{requests: int, cinemas: int, showtimes: int, removed: int, cleaned: int, areas: int, mode: string|null, completed: bool, stopped: string|null}
     */
    public function run(?int $maxRequests = null, bool $restart = false): array
    {
        $stats = [
            'requests' => 0,
            'cinemas' => 0,
            'showtimes' => 0,
            'removed' => 0,
            'cleaned' => $this->cleanup(),
            'areas' => 0,
            'mode' => null,
            'completed' => false,
            'stopped' => null,
        ];

        if (! ApiCinema::configured()) {
            $stats['stopped'] = 'no-key';

            return $stats;
        }

        // One run at a time (the schedule, and the one after a look at a new place).
        $lock = Cache::lock('cinemas-sync', 1800);
        if (! $lock->get()) {
            $stats['stopped'] = 'busy';

            return $stats;
        }
        try {
            if (self::scope() === 'nearby') {
                $this->runNearby($maxRequests, $restart, $stats);
            } else {
                $this->runCountry($maxRequests, $restart, $stats);
            }
        } finally {
            $lock->release();
        }

        return $stats;
    }

    /** `nearby` (the places the apps looked at) or `country` (every showtime of the country). */
    public static function scope(): string
    {
        return config('services.api_cinema.scope') === 'country' ? 'country' : 'nearby';
    }

    /** Around each place, the radius asked of API Cinéma (above 10 km: Pro plan). */
    public static function radiusKm(): int
    {
        return max(1, min(100, (int) config('services.api_cinema.radius_km', 10)));
    }

    /**
     * Scope `nearby`: the places due, one after the other, while requests are left.
     *
     * @param  array<string, mixed>  $stats
     */
    private function runNearby(?int $maxRequests, bool $restart, array &$stats): void
    {
        $stats['mode'] = 'nearby';
        if ($restart) {
            CinemaArea::query()->update(['walk' => null, 'cursor' => null, 'completed_at' => null]);
        }
        $done = [];
        // A place never copied (someone is waiting for it): what is left, at once.
        $urgent = CinemaArea::query()
            ->where('requested_at', '>=', now()->subDays(CinemaAreas::ACTIVE_DAYS))
            ->whereNull('completed_at')
            ->exists();
        $allowance = $maxRequests ?? $this->api->allowance(urgent: $urgent);
        while ($stats['requests'] < $allowance) {
            $area = $this->nextArea($done);
            if ($area === null) {
                $stats['completed'] = true;

                return;
            }
            $stats['requests']++;
            $result = $this->needsCinemas($area) ? $this->areaCinemaPage($area, $stats) : $this->areaShowtimePage($area, $stats);
            if ($result === 'failed') {
                $stats['stopped'] = 'api';

                return;
            }
            if ($result === 'done') {
                $done[] = $area->id;
                $stats['areas']++;
            }
        }
        $stats['stopped'] = $this->nextArea($done) === null ? null : 'budget';
        $stats['completed'] = $stats['stopped'] === null;
    }

    /**
     * The next place to copy, among those looked at lately: its walk in progress, else one never
     * copied, else the one copied longest ago once `refresh_hours` passed. Null: nothing to do.
     *
     * @param  list<int>  $except  places done in this run
     */
    private function nextArea(array $except): ?CinemaArea
    {
        $refresh = max(1, (int) config('services.api_cinema.refresh_hours', 12));

        return CinemaArea::query()
            ->whereNotIn('id', $except)
            ->where('requested_at', '>=', now()->subDays(CinemaAreas::ACTIVE_DAYS))
            ->where(fn ($query) => $query->whereNotNull('walk')
                ->orWhereNull('completed_at')
                ->orWhere('completed_at', '<', now()->subHours($refresh)))
            ->orderByRaw('case when walk is not null then 0 when completed_at is null then 1 else 2 end')
            ->orderBy('completed_at')
            ->orderByDesc('requested_at')
            ->first();
    }

    /**
     * One page of the cinemas around a place (their coordinates, for the distances), read again
     * every week.
     *
     * @param  array<string, mixed>  $stats
     */
    private function areaCinemaPage(CinemaArea $area, array &$stats): string
    {
        try {
            $body = $this->api->get('cinemas', [
                'near' => self::near($area),
                'radius_km' => self::radiusKm(),
                'limit' => self::PAGE_SIZE,
                'offset' => $area->cinemas_offset,
            ]);
        } catch (InvalidRequest|PlanRequired $e) {
            // Refused as asked (a radius the plan doesn't allow…): its showtimes go on meanwhile.
            Log::warning('API Cinéma refused the cinemas of a place', ['error' => $e->getMessage()]);
            $area->forceFill(['cinemas_checked_at' => now(), 'cinemas_offset' => 0])->save();

            return 'failed';
        }
        if ($body === null) {
            return 'failed';
        }

        $items = self::items($body);
        $stats['cinemas'] += $this->storeCinemas($items);
        $meta = is_array($body['meta'] ?? null) ? $body['meta'] : [];
        $next = $area->cinemas_offset + count($items);
        $complete = $items === []
            || count($items) < max(1, (int) ($meta['limit'] ?? count($items)))
            || (isset($meta['total']) && $next >= (int) $meta['total']);
        $area->forceFill($complete
            ? ['cinemas_checked_at' => now(), 'cinemas_offset' => 0]
            : ['cinemas_offset' => $next])->save();

        return 'continue';
    }

    /**
     * One page of the showtimes around a place, from now to the end of the days; at the walk's
     * end, what it didn't see of its cinemas and days is deleted.
     *
     * @param  array<string, mixed>  $stats
     */
    private function areaShowtimePage(CinemaArea $area, array &$stats): string
    {
        if ($area->walk === null || $area->walk_from === null || $area->walk_to === null) {
            [$from, $to] = self::walkDays();
            $area->forceFill(['walk' => $this->nextWalk(), 'walk_from' => $from, 'walk_to' => $to, 'cursor' => null])->save();
        }

        try {
            $body = $this->api->get('showtimes', [
                'near' => self::near($area),
                'radius_km' => self::radiusKm(),
                'from' => $area->walk_from,
                'to' => $area->walk_to,
                'limit' => self::PAGE_SIZE,
                'cursor' => $area->cursor,
                'include' => 'movie,cinema',
            ]);
        } catch (InvalidRequest|PlanRequired $e) {
            // A cursor API Cinéma no longer knows, a radius the plan doesn't allow: the place is
            // walked again later.
            Log::warning('API Cinéma refused the showtimes of a place', ['error' => $e->getMessage()]);
            $area->forceFill(['walk' => null, 'cursor' => null, 'completed_at' => now()])->save();

            return 'failed';
        }
        if ($body === null) {
            return 'failed';
        }

        $items = self::items($body);
        [$stored, $removed] = $this->store($items, (int) $area->walk);
        $stats['showtimes'] += $stored;
        $stats['removed'] += $removed;

        $meta = is_array($body['meta'] ?? null) ? $body['meta'] : [];
        $next = $meta['nextCursor'] ?? null;
        if (is_string($next) && $next !== '' && $items !== []) {
            $area->forceFill(['cursor' => $next])->save();

            return 'continue';
        }

        $stats['removed'] += $this->forgetUnseenAround($area);
        $area->forceFill(['walk' => null, 'cursor' => null, 'completed_at' => now()])->save();

        return 'done';
    }

    /**
     * After a place's walk: deletes the showtimes of its days at its cinemas that the walk didn't
     * see (last seen by an older walk). Only cinemas well inside its radius: one on the edge may
     * be on the other side of it for API Cinéma.
     */
    private function forgetUnseenAround(CinemaArea $area): int
    {
        $ids = $this->cinemasAround($area, self::radiusKm() - 0.5);

        $deleted = 0;
        [$first, $last] = self::walkBounds((string) $area->walk_from, (string) $area->walk_to);
        foreach (array_chunk($ids, 500) as $chunk) {
            $deleted += CinemaShowtime::query()
                ->whereIn('cinema_id', $chunk)
                ->whereBetween('starts_at', [$first, $last])
                ->where('walk', '<', (int) $area->walk)
                ->delete();
        }

        return $deleted;
    }

    /**
     * What `cinemas:sync --status` shows of a place: its cinemas (copied, within the radius) and
     * their showtimes to come.
     *
     * @return array{cinemas: int, showtimes: int, first: string|null, last: string|null}
     */
    public function areaSummary(CinemaArea $area): array
    {
        $ids = $this->cinemasAround($area, self::radiusKm());
        $showtimes = CinemaShowtime::query()
            ->whereIn('cinema_id', $ids)
            ->where('starts_at', '>=', CarbonImmutable::now(self::timezone())->format('Y-m-d H:i:s'));

        return [
            'cinemas' => count($ids),
            'showtimes' => (clone $showtimes)->count(),
            'first' => ($first = (clone $showtimes)->min('starts_at')) === null ? null : (string) $first,
            'last' => ($last = (clone $showtimes)->max('starts_at')) === null ? null : (string) $last,
        ];
    }

    /**
     * The ids of the cinemas within [radius] km of a place.
     *
     * @return list<string>
     */
    private function cinemasAround(CinemaArea $area, float $radius): array
    {
        $dLat = $radius / 111.32;
        $dLng = $radius / max(0.01, 111.32 * cos(deg2rad($area->lat)));

        return Cinema::query()
            ->whereBetween('lat', [$area->lat - $dLat, $area->lat + $dLat])
            ->whereBetween('lng', [$area->lng - $dLng, $area->lng + $dLng])
            ->get(['id', 'lat', 'lng'])
            ->filter(fn (Cinema $cinema) => NearbyCinemas::distance($area->lat, $area->lng, (float) $cinema->lat, (float) $cinema->lng) <= $radius)
            ->pluck('id')
            ->values()
            ->all();
    }

    /**
     * Scope `country`: the catalogue of cinemas, then the showtimes of the country.
     *
     * @param  array<string, mixed>  $stats
     */
    private function runCountry(?int $maxRequests, bool $restart, array &$stats): void
    {
        if ($restart) {
            $showtimes = $this->state->get('showtimes');
            $this->state->put('showtimes', ['mode' => null, 'walk' => (int) ($showtimes['walk'] ?? 0)]
                + array_intersect_key($showtimes, ['incremental' => true]));
        }

        $allowance = $maxRequests ?? $this->api->allowance();
        while ($stats['requests'] < $allowance) {
            $stats['requests']++;
            $result = $this->needsCatalogue() ? $this->cinemaPage($stats) : $this->showtimePage($stats);
            if ($result === 'failed') {
                $stats['stopped'] = 'api';
                break;
            }
            if ($result === 'done') {
                // A walk is over: the next one only makes sense later.
                $stats['completed'] = true;
                break;
            }
        }
        if ($stats['requests'] >= $allowance && ! $stats['completed'] && $stats['stopped'] === null) {
            $stats['stopped'] = 'budget';
        }
    }

    /**
     * Deletes the showtimes before today (in the configured timezone) and the films that no
     * showtime shows any more.
     */
    public function cleanup(): int
    {
        $today = CarbonImmutable::now(self::timezone())->startOfDay()->format('Y-m-d H:i:s');
        $deleted = CinemaShowtime::query()->where('starts_at', '<', $today)->delete();

        CinemaMovie::query()
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))
                ->from('cinema_showtimes')
                ->whereColumn('cinema_showtimes.movie_id', 'cinema_movies.id'))
            ->where('updated_at', '<', now()->subDays(7))
            ->delete();

        return $deleted;
    }

    /** When the catalogue of cinemas was last walked to its end (null: never). */
    public function cinemasCompletedAt(): ?string
    {
        $value = $this->state->get('cinemas')['completed_at'] ?? null;

        return is_string($value) ? $value : null;
    }

    /** When the showtimes were last brought up to date (the end of the last walk). */
    public function showtimesCompletedAt(): ?string
    {
        $value = $this->state->get('showtimes')['completed_at'] ?? null;

        return is_string($value) ? $value : null;
    }

    private function needsCatalogue(): bool
    {
        $completed = $this->cinemasCompletedAt();

        return $completed === null || CarbonImmutable::parse($completed)->lt(now()->subDays(self::CINEMAS_EVERY_DAYS));
    }

    private function needsCinemas(CinemaArea $area): bool
    {
        return $area->cinemas_checked_at === null || $area->cinemas_checked_at->lt(now()->subDays(self::CINEMAS_EVERY_DAYS));
    }

    /** A new walk's number: above every walk that wrote a showtime. */
    private function nextWalk(): int
    {
        $last = max(
            (int) ($this->state->get('walks')['last'] ?? 0),
            (int) ($this->state->get('showtimes')['walk'] ?? 0),
            (int) CinemaShowtime::query()->max('walk'),
        );
        $this->state->put('walks', ['last' => $last + 1]);

        return $last + 1;
    }

    /**
     * A walk's days: from now (the cinemas' clock, « 2026-11-30T21:15 »: no request spent on what
     * is over) to the day after its last day.
     *
     * @return array{0: string, 1: string}
     */
    private static function walkDays(): array
    {
        $now = CarbonImmutable::now(self::timezone());

        return [
            $now->format('Y-m-d\\TH:i'),
            $now->startOfDay()->addDays(max(1, (int) config('services.api_cinema.days', 7)))->toDateString(),
        ];
    }

    /**
     * The showtimes a walk covered entirely, as stored (wall clock): from its first moment to the
     * end of its last day.
     *
     * @return array{0: string, 1: string}
     */
    private static function walkBounds(string $from, string $to): array
    {
        return [
            self::wallClock($from) ?? $from.' 00:00:00',
            CarbonImmutable::parse($to)->subDay()->toDateString().' 23:59:59',
        ];
    }

    private static function near(CinemaArea $area): string
    {
        return round($area->lat, 4).','.round($area->lng, 4);
    }

    /**
     * Cinemas with their full record (a walk of cinemas): added or updated.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function storeCinemas(array $items): int
    {
        $now = now();
        $rows = [];
        foreach ($items as $item) {
            $row = self::cinemaRow($item, $now);
            if ($row !== null) {
                $rows[$row['id']] = $row;
            }
        }
        foreach (array_chunk(array_values($rows), 500) as $chunk) {
            DB::table('cinemas')->upsert($chunk, ['id'], array_values(array_diff(array_keys($chunk[0]), ['id', 'created_at'])));
        }

        return count($rows);
    }

    /**
     * One page of the catalogue of cinemas (offset kept between runs).
     *
     * @param  array<string, mixed>  $stats
     */
    private function cinemaPage(array &$stats): string
    {
        $state = $this->state->get('cinemas');
        $offset = (int) ($state['offset'] ?? 0);
        try {
            $body = $this->api->get('cinemas', [
                'country' => self::country(),
                'limit' => self::PAGE_SIZE,
                'offset' => $offset,
            ]);
        } catch (InvalidRequest|PlanRequired $e) {
            // Refused as asked: tried again next week, the showtimes go on meanwhile.
            Log::warning('API Cinéma refused the list of cinemas', ['error' => $e->getMessage()]);
            $this->state->put('cinemas', ['offset' => 0, 'completed_at' => now()->toIso8601String()]);

            return 'failed';
        }
        if ($body === null) {
            return 'failed';
        }

        $items = self::items($body);
        $stats['cinemas'] += $this->storeCinemas($items);

        $meta = is_array($body['meta'] ?? null) ? $body['meta'] : [];
        $limit = (int) ($meta['limit'] ?? count($items));
        $total = isset($meta['total']) ? (int) $meta['total'] : ($state['total'] ?? null);
        $next = $offset + count($items);
        $complete = $items === [] || count($items) < max(1, $limit) || ($total !== null && $next >= (int) $total);

        $this->state->put('cinemas', $complete
            ? ['offset' => 0, 'completed_at' => now()->toIso8601String()]
            : ['offset' => $next, 'total' => $total, 'completed_at' => $state['completed_at'] ?? null]);

        return 'continue';
    }

    /**
     * One page of showtimes: incremental when a checkpoint allows it, else full.
     *
     * @param  array<string, mixed>  $stats
     */
    private function showtimePage(array &$stats): string
    {
        $state = $this->state->get('showtimes');
        $since = is_string($state['updated_since'] ?? null) ? $state['updated_since'] : null;
        $usable = $since !== null
            && ($state['incremental'] ?? true) !== false
            && CarbonImmutable::parse($since)->gte(now()->subDays(self::INCREMENTAL_MAX_DAYS));

        if (($state['mode'] ?? null) === 'incremental' && $usable) {
            $stats['mode'] = 'incremental';

            return $this->incrementalPage($state, $stats);
        }

        $stats['mode'] = 'full';

        return $this->fullPage($state, $stats);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $stats
     */
    private function fullPage(array $state, array &$stats): string
    {
        if (($state['mode'] ?? null) !== 'full' || ! is_string($state['from'] ?? null)) {
            [$from, $to] = self::walkDays();
            $state = [
                'mode' => 'full',
                'walk' => $this->nextWalk(),
                'from' => $from,
                'to' => $to,
                'cursor' => null,
                'synced_at' => null,
            ] + array_intersect_key($state, ['incremental' => true, 'updated_since' => true, 'completed_at' => true]);
        }

        try {
            $body = $this->api->get('showtimes', [
                'country' => self::country(),
                'from' => $state['from'],
                'to' => $state['to'],
                'limit' => self::PAGE_SIZE,
                'cursor' => $state['cursor'] ?? null,
                'include' => 'movie,cinema',
            ]);
        } catch (InvalidRequest|PlanRequired $e) {
            // A cursor API Cinéma no longer knows: the walk reads its pages again.
            Log::warning('API Cinéma refused a page of showtimes', ['error' => $e->getMessage()]);
            $this->state->put('showtimes', ['cursor' => null, 'synced_at' => null] + $state);

            return 'failed';
        }
        if ($body === null) {
            $this->state->put('showtimes', $state);

            return 'failed';
        }

        $meta = is_array($body['meta'] ?? null) ? $body['meta'] : [];
        if (($state['cursor'] ?? null) === null) {
            $state['synced_at'] = is_string($meta['syncedAt'] ?? null) ? $meta['syncedAt'] : now()->toIso8601String();
        }
        $items = self::items($body);
        [$stored, $removed] = $this->store($items, (int) $state['walk']);
        $stats['showtimes'] += $stored;
        $stats['removed'] += $removed;

        $next = $meta['nextCursor'] ?? null;
        if (is_string($next) && $next !== '' && $items !== []) {
            $this->state->put('showtimes', ['cursor' => $next] + $state);

            return 'continue';
        }

        // The walk is over: what it didn't see in its days was cancelled or removed.
        $stats['removed'] += $this->forgetUnseen((string) $state['from'], (string) $state['to'], (int) $state['walk']);
        $this->state->put('showtimes', [
            'mode' => 'incremental',
            'cursor' => null,
            'updated_since' => $state['synced_at'],
            'pending_synced_at' => null,
            'completed_at' => now()->toIso8601String(),
        ] + $state);

        return 'done';
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $stats
     */
    private function incrementalPage(array $state, array &$stats): string
    {
        try {
            $body = $this->api->get('showtimes', [
                'country' => self::country(),
                'updated_since' => $state['updated_since'],
                'limit' => self::PAGE_SIZE,
                'cursor' => $state['cursor'] ?? null,
                'include' => 'movie,cinema',
            ]);
        } catch (PlanRequired) {
            // The plan doesn't include `updated_since`: full walks only.
            $this->state->put('showtimes', ['incremental' => false, 'mode' => null, 'cursor' => null] + $state);

            return 'continue';
        } catch (InvalidRequest $e) {
            Log::warning('API Cinéma refused a page of changes', ['error' => $e->getMessage()]);
            $this->state->put('showtimes', ['cursor' => null, 'pending_synced_at' => null] + $state);

            return 'failed';
        }
        if ($body === null) {
            return 'failed';
        }

        $meta = is_array($body['meta'] ?? null) ? $body['meta'] : [];
        if (($state['cursor'] ?? null) === null) {
            $state['pending_synced_at'] = is_string($meta['syncedAt'] ?? null) ? $meta['syncedAt'] : now()->toIso8601String();
        }
        $items = self::items($body);
        [$stored, $removed] = $this->store($items, (int) ($state['walk'] ?? 0));
        $stats['showtimes'] += $stored;
        $stats['removed'] += $removed;

        $next = $meta['nextCursor'] ?? null;
        if (is_string($next) && $next !== '' && $items !== []) {
            $this->state->put('showtimes', ['cursor' => $next] + $state);

            return 'continue';
        }

        $this->state->put('showtimes', [
            'cursor' => null,
            'updated_since' => $state['pending_synced_at'] ?? $state['updated_since'],
            'pending_synced_at' => null,
            'completed_at' => now()->toIso8601String(),
        ] + $state);

        return 'done';
    }

    /**
     * Writes a page: removed showtimes deleted, the others (with their films and cinemas) added or
     * updated.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{0: int, 1: int} showtimes written, showtimes deleted
     */
    private function store(array $items, int $walk): array
    {
        $now = now();
        $showtimes = [];
        $movies = [];
        $cinemas = [];
        $removed = [];
        foreach ($items as $item) {
            $id = self::text($item['id'] ?? null, 64);
            if ($id === null) {
                continue;
            }
            if (! empty($item['removedAt'])) {
                $removed[] = $id;

                continue;
            }
            $row = self::showtimeRow($item, $walk, $now);
            if ($row === null) {
                continue;
            }
            $showtimes[$id] = $row;
            if (is_array($item['movie'] ?? null) && ($movie = self::movieRow($item['movie'], $now)) !== null) {
                $movies[$movie['id']] = $movie;
            }
            if (is_array($item['cinema'] ?? null) && ($cinema = self::cinemaRow($item['cinema'], $now)) !== null) {
                $cinemas[$cinema['id']] = $cinema;
            }
        }

        $deleted = 0;
        DB::transaction(function () use ($showtimes, $movies, $cinemas, $removed, &$deleted) {
            foreach (array_chunk($removed, 500) as $ids) {
                $deleted += CinemaShowtime::query()->whereIn('id', $ids)->delete();
            }
            foreach (array_chunk(array_values($movies), 500) as $chunk) {
                DB::table('cinema_movies')->upsert($chunk, ['id'], array_values(array_diff(array_keys($chunk[0]), ['id', 'created_at'])));
            }
            // The cinemas' walk gives their full record: here, only the ones not known yet.
            foreach (array_chunk(array_values($cinemas), 500) as $chunk) {
                DB::table('cinemas')->insertOrIgnore($chunk);
            }
            foreach (array_chunk(array_values($showtimes), 500) as $chunk) {
                DB::table('cinema_showtimes')->upsert($chunk, ['id'], array_values(array_diff(array_keys($chunk[0]), ['id', 'created_at'])));
            }
        });

        return [count($showtimes), $deleted];
    }

    /**
     * After a full walk: deletes the showtimes of the days it covered entirely that it didn't see.
     */
    private function forgetUnseen(string $from, string $to, int $walk): int
    {
        [$first, $last] = self::walkBounds($from, $to);

        return CinemaShowtime::query()
            ->whereBetween('starts_at', [$first, $last])
            ->where('walk', '!=', $walk)
            ->delete();
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    public static function showtimeRow(array $item, int $walk, mixed $now): ?array
    {
        $id = self::text($item['id'] ?? null, 64);
        $cinema = self::text($item['cinemaId'] ?? (is_array($item['cinema'] ?? null) ? ($item['cinema']['id'] ?? null) : null), 64);
        $movie = self::text($item['movieId'] ?? (is_array($item['movie'] ?? null) ? ($item['movie']['id'] ?? null) : null), 64);
        $startsAt = self::wallClock($item['startsAt'] ?? null);
        if ($id === null || $cinema === null || $movie === null || $startsAt === null) {
            return null;
        }

        return [
            'id' => $id,
            'cinema_id' => $cinema,
            'movie_id' => $movie,
            'starts_at' => $startsAt,
            'version' => self::choice($item['version'] ?? null, self::VERSIONS),
            'audio_language' => self::text($item['audioLanguage'] ?? null, 8),
            'subtitle_language' => self::text($item['subtitleLanguage'] ?? null, 8),
            'format' => self::choice($item['format'] ?? null, self::FORMATS),
            'is_3d' => (bool) ($item['is3d'] ?? false),
            'room' => self::text($item['room'] ?? null, 100),
            'booking_url' => self::url($item['bookingUrl'] ?? null) ?? self::url($item['bookingLink'] ?? null),
            'source_updated_at' => self::text($item['updatedAt'] ?? null, 40),
            'walk' => $walk,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * @param  array<string, mixed>  $movie
     * @return array<string, mixed>|null
     */
    public static function movieRow(array $movie, mixed $now): ?array
    {
        $id = self::text($movie['id'] ?? null, 64);
        if ($id === null) {
            return null;
        }
        $genres = array_values(array_filter(
            is_array($movie['genres'] ?? null) ? $movie['genres'] : [],
            fn ($genre) => is_string($genre) && $genre !== '',
        ));

        return [
            'id' => $id,
            'title' => self::text($movie['title'] ?? null, 255) ?? self::text($movie['rawTitle'] ?? null, 255) ?? 'Film',
            'original_title' => self::text($movie['originalTitle'] ?? null, 255),
            'year' => self::integer($movie['year'] ?? null, 1870, 2200),
            'duration_min' => self::integer($movie['durationMin'] ?? null, 1, 1440),
            'director' => self::text($movie['director'] ?? null, 500),
            'poster_url' => self::url($movie['posterUrl'] ?? null),
            'tmdb_id' => self::integer($movie['tmdbId'] ?? null, 1, 4_000_000_000),
            'allocine_id' => self::text(is_scalar($movie['allocineId'] ?? null) ? (string) $movie['allocineId'] : null, 32),
            'genres' => $genres === [] ? null : json_encode(array_slice($genres, 0, 10)),
            'min_age' => self::integer($movie['minAge'] ?? null, 0, 21),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * @param  array<string, mixed>  $cinema
     * @return array<string, mixed>|null
     */
    public static function cinemaRow(array $cinema, mixed $now): ?array
    {
        $id = self::text($cinema['id'] ?? null, 64);
        $name = self::text($cinema['name'] ?? null, 255);
        if ($id === null || $name === null) {
            return null;
        }
        $checked = self::text($cinema['programmeCheckedAt'] ?? null, 40);
        try {
            $checked = $checked === null ? null : CarbonImmutable::parse($checked)->utc()->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            $checked = null;
        }

        return [
            'id' => $id,
            'slug' => self::text($cinema['slug'] ?? null, 191),
            'name' => $name,
            'address' => self::text($cinema['address'] ?? null, 255),
            'city' => self::text($cinema['city'] ?? null, 191),
            'postal_code' => self::text($cinema['postalCode'] ?? null, 16),
            'department' => self::text($cinema['department'] ?? null, 64),
            'region' => self::text($cinema['region'] ?? null, 128),
            'country' => self::text(is_string($cinema['country'] ?? null) ? strtoupper($cinema['country']) : null, 2),
            'timezone' => self::text($cinema['timezone'] ?? null, 64),
            'lat' => self::coordinate($cinema['lat'] ?? null, 90),
            'lng' => self::coordinate($cinema['lng'] ?? null, 180),
            'website' => self::url($cinema['website'] ?? null),
            'screens' => self::integer($cinema['screens'] ?? null, 0, 65535),
            'art_et_essai' => is_bool($cinema['artEtEssai'] ?? null) ? $cinema['artEtEssai'] : null,
            'ticketing_url' => self::url($cinema['ticketingUrl'] ?? null) ?? self::url($cinema['ticketingLink'] ?? null),
            'active' => ($cinema['active'] ?? true) !== false,
            'programme_checked_at' => $checked,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return list<array<string, mixed>>
     */
    private static function items(array $body): array
    {
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];

        return array_values(array_filter($data, 'is_array'));
    }

    /** « 2026-11-30T20:30:00 » (the cinema's wall clock) → « 2026-11-30 20:30:00 ». */
    public static function wallClock(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?/', $value, $m)) {
            return null;
        }

        return sprintf('%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4] ?? '00');
    }

    /** @param  list<string>  $choices */
    private static function choice(mixed $value, array $choices): string
    {
        $value = is_string($value) ? strtoupper(trim($value)) : '';

        return in_array($value, $choices, true) ? $value : 'UNKNOWN';
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim($value), 0, $max);
    }

    private static function url(mixed $value): ?string
    {
        $value = self::text($value, 1000);

        return $value !== null && preg_match('#^https?://#i', $value) ? $value : null;
    }

    private static function integer(mixed $value, int $min, int $max): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }
        $value = (int) $value;

        return $value >= $min && $value <= $max ? $value : null;
    }

    private static function coordinate(mixed $value, int $limit): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }
        $value = (float) $value;

        return abs($value) <= $limit ? round($value, 7) : null;
    }

    private static function country(): ?string
    {
        $country = strtoupper(trim((string) config('services.api_cinema.country', 'FR')));

        return $country === '' ? null : $country;
    }

    public static function timezone(): string
    {
        return (string) config('services.api_cinema.timezone', 'Europe/Paris');
    }
}
