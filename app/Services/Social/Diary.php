<?php

namespace App\Services\Social;

use App\Models\DiaryEntry;
use App\Models\Profile;
use App\Models\ProfileItem;
use App\Models\TmdbRating;
use App\Services\Tmdb\TmdbFormat as F;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The viewings of a profile (docs/social.md): each movie, TV show or episode watched, on its day.
 * Written by itself when a title becomes watched (the synchronisation: the player at the end, or
 * the « Vu » button) and when the app logs an episode or another viewing (`rewatch`). Each entry
 * goes to the feed and to the « Activité » of the profile; the « Bilan de l'année » counts them.
 * The app no longer shows them as a « Journal » (developer's request, 23/11/2026).
 */
class Diary
{
    public function __construct(private TitleSnapshots $snapshots, private Activities $activities) {}

    /**
     * Movies and TV shows that just became watched (App\Services\ProfileSync).
     *
     * @param  list<ProfileItem>  $items
     */
    public function watched(Profile $profile, array $items): void
    {
        $items = array_values(array_filter($items, fn (ProfileItem $item) => $item->source === 'tmdb'
            && TitleSnapshots::parse((string) $item->item_id) !== null && $item->watched_at !== null));
        if ($items === []) {
            return;
        }
        $snapshots = $this->snapshots->of(array_map(fn (ProfileItem $item) => (string) $item->item_id, $items));
        foreach ($items as $item) {
            $snapshot = $snapshots[$item->item_id] ?? null;
            [$type, $id] = TitleSnapshots::parse((string) $item->item_id);
            $this->write($profile, [
                'media_type' => $type->value,
                'tmdb_id' => $id,
                'title' => $snapshot['title'] ?? (string) $item->title,
                'year' => $snapshot['year'] ?? $item->year,
                'poster_url' => $snapshot === null ? $item->poster_url : F::image($snapshot['poster_path'], 'w342'),
                'runtime' => $snapshot['runtime'] ?? null,
                'genres' => $snapshot['genres'] ?? null,
            ], CarbonImmutable::instance($item->watched_at), null);
        }
    }

    /**
     * Another viewing logged by the app (« Revu »), or a past one; `rewatch` by itself when the
     * diary already has the title (or the episode).
     */
    public function log(Profile $profile, string $itemId, ?int $season, ?int $episode, ?CarbonImmutable $at, ?string $episodeName = null): DiaryEntry
    {
        [$type, $id] = TitleSnapshots::parse($itemId) ?? abort(422, __('Unknown title.'));
        $snapshot = $this->snapshots->of([$itemId])[$itemId] ?? abort(503, __('The catalog is not available right now.'));

        return $this->write($profile, [
            'media_type' => $type->value,
            'tmdb_id' => $id,
            'season_number' => $season,
            'episode_number' => $episode,
            'episode_name' => $episodeName,
            'title' => $snapshot['title'],
            'year' => $snapshot['year'],
            'poster_url' => F::image($snapshot['poster_path'], 'w342'),
            'runtime' => $snapshot['runtime'],
            'genres' => $snapshot['genres'],
        ], $at ?? CarbonImmutable::now(), null);
    }

    /**
     * An entry as the app shows it, with the profile's rating of the title (or episode).
     *
     * @param  Collection<int, DiaryEntry>  $entries
     * @return list<array<string, mixed>>
     */
    public function cards(Profile $profile, Collection $entries): array
    {
        $ratings = TmdbRating::query()->where('profile_id', $profile->id)
            ->whereIn('tmdb_id', $entries->pluck('tmdb_id')->unique()->all())->get()
            ->keyBy(fn (TmdbRating $r) => self::key($r->type->value === 'movie' ? 'movie' : 'tv', $r->tmdb_id, $r->season_number, $r->episode_number));

        return $entries->map(fn (DiaryEntry $entry) => [
            'id' => (int) $entry->id,
            'type' => (string) $entry->media_type,
            'tmdb_id' => (int) $entry->tmdb_id,
            'item_id' => "{$entry->media_type}:{$entry->tmdb_id}",
            'title' => (string) $entry->title,
            'year' => $entry->year === null ? null : (int) $entry->year,
            'season_number' => $entry->season_number === null ? null : (int) $entry->season_number,
            'episode_number' => $entry->episode_number === null ? null : (int) $entry->episode_number,
            'episode_name' => $entry->episode_name === null ? null : (string) $entry->episode_name,
            'poster_url' => $entry->poster_url === null ? null : (string) $entry->poster_url,
            /** When it was watched, ISO 8601. */
            'watched_at' => (string) $entry->watched_at->toIso8601String(),
            /** Watched again. */
            'rewatch' => (bool) $entry->rewatch,
            /** The profile's rating of the title (or episode), 0.5 to 10. */
            'rating' => ($r = $ratings->get(self::key($entry->media_type, $entry->tmdb_id, $entry->season_number, $entry->episode_number))) === null ? null : (float) $r->value,
        ])->values()->all();
    }

    /** @param  array<string, mixed>  $fields */
    private function write(Profile $profile, array $fields, CarbonImmutable $at, ?bool $rewatch): DiaryEntry
    {
        $same = DiaryEntry::query()->where('profile_id', $profile->id)
            ->where('media_type', $fields['media_type'])->where('tmdb_id', $fields['tmdb_id'])
            ->where('season_number', $fields['season_number'] ?? null)->where('episode_number', $fields['episode_number'] ?? null);
        // Written twice (a sync sent again): the same entry.
        $existing = (clone $same)->where('watched_at', $at)->first();
        if ($existing !== null) {
            return $existing;
        }
        $entry = DiaryEntry::query()->create([
            ...$fields,
            'profile_id' => $profile->id,
            'title' => mb_substr((string) $fields['title'], 0, 255),
            'watched_at' => $at,
            'rewatch' => $rewatch ?? (clone $same)->where('watched_at', '<', $at)->exists(),
            'created_at' => now(),
        ]);
        $this->activities->watched($entry);

        return $entry;
    }

    private static function key(string $type, int $id, ?int $season, ?int $episode): string
    {
        return "{$type}:{$id}:{$season}:{$episode}";
    }
}
