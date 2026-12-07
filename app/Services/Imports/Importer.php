<?php

namespace App\Services\Imports;

use App\Enums\MediaType;
use App\Models\Profile;
use App\Models\ProfileImport;
use App\Services\ProfileSync;
use App\Services\Social\Activities;
use App\Services\Social\Diary;
use App\Services\Tmdb\RatingTarget;
use App\Services\TmdbRatings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Imports another app's history into a profile (docs/import.md, developer's request, 07/12/2026,
 * like Bingers): the file sent by the app is read (ImportReader), each title found on TMDb
 * (TitleMatcher), then written as the app itself would: watched, « À voir », J'aime (ProfileSync),
 * episodes watched (synced and in the diary), ratings and reviews (TmdbRatings). Nothing goes to
 * the followers' feed (an old history is not news). Run by `vixeo:imports`.
 */
class Importer
{
    /** Changes per push to ProfileSync. */
    private const CHUNK = 500;

    public function __construct(
        private ProfileSync $sync,
        private TmdbRatings $ratings,
        private Diary $diary,
        private TitleMatcher $matcher,
    ) {}

    /** The import waiting the longest, run; false when none waits. */
    public function next(): bool
    {
        $import = ProfileImport::query()->where('status', ProfileImport::PENDING)->orderBy('id')->first();
        if ($import === null) {
            return false;
        }
        // Taken by this run only.
        $taken = ProfileImport::query()->whereKey($import->id)->where('status', ProfileImport::PENDING)
            ->update(['status' => ProfileImport::RUNNING, 'started_at' => now()]);
        if ($taken === 1) {
            $this->run($import->refresh());
        }

        return true;
    }

    public function run(ProfileImport $import): void
    {
        $profile = Profile::query()->find($import->profile_id);
        $disk = Storage::disk('local');
        try {
            if ($profile === null || $import->file_path === null || ! $disk->exists($import->file_path)) {
                throw new \RuntimeException('missing');
            }
            $reader = new ImportReader;
            $records = $reader->read($disk->path($import->file_path), (string) $import->file_name, $import->source);
            $counts = Activities::quietly(fn () => $this->write($profile, $records));
            $import->forceFill([
                'status' => ProfileImport::DONE,
                'counts' => ['rows' => $reader->counts()['rows'], ...$counts],
                'finished_at' => now(),
                'error' => null,
            ])->save();
        } catch (Throwable $e) {
            report($e);
            $import->forceFill([
                'status' => ProfileImport::FAILED,
                'error' => $e->getMessage() === 'missing'
                    ? __('The file of this import is no longer available.')
                    : __('This file could not be read. Check that it is the export of the chosen app.'),
                'finished_at' => now(),
            ])->save();
        } finally {
            if ($import->file_path !== null) {
                $disk->delete($import->file_path);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array<string, int>
     */
    private function write(Profile $profile, array $records): array
    {
        $counts = ['found' => 0, 'not_found' => 0, 'watched' => 0, 'episodes' => 0, 'ratings' => 0, 'watchlist' => 0, 'liked' => 0];
        $changes = [];
        $episodes = [];
        $ratings = [];
        $now = CarbonImmutable::now();
        foreach ($records as $record) {
            $match = $this->matcher->match($record);
            if ($match === null) {
                $counts['not_found']++;

                continue;
            }
            $counts['found']++;
            [$type, $id] = $match;
            $at = ($record['at'] instanceof CarbonImmutable ? $record['at'] : $now)->toIso8601String();
            $title = (string) ($record['title'] ?? '');
            $title = $title === '' ? "{$type}:{$id}" : $title;

            if ($record['kind'] === 'rating') {
                $ratings[] = [$type, $id, $record];

                continue;
            }
            if ($record['episode'] !== null && $type === 'tv') {
                if ($record['kind'] !== 'watched') {
                    continue;
                }
                $item = "episode:{$id}:{$record['season']}:{$record['episode']}";
                $changes[$item] = [
                    'source' => 'tmdb', 'item_id' => $item, 'type' => 'episode', 'title' => $title,
                    'parent_item_id' => "tv:{$id}", 'season_number' => $record['season'], 'episode_number' => $record['episode'],
                    'watched' => ['value' => true, 'at' => $at],
                ];
                $episodes[$item] = [$id, (int) $record['season'], (int) $record['episode'], $record['at']];

                continue;
            }
            $item = "{$type}:{$id}";
            $change = $changes[$item] ?? ['source' => 'tmdb', 'item_id' => $item, 'type' => $type, 'title' => $title, 'year' => $record['year']];
            $group = match ($record['kind']) {
                'watchlist' => 'favorite',
                'liked' => 'liked',
                default => 'watched',
            };
            $change[$group] = ['value' => true, 'at' => $at];
            $changes[$item] = $change;
        }

        foreach (array_chunk(array_values($changes), self::CHUNK) as $chunk) {
            $this->sync->push($profile, $chunk);
        }
        foreach ($changes as $change) {
            if ($change['type'] === 'episode') {
                $counts['episodes']++;
            }
            foreach (['watched' => 'watched', 'favorite' => 'watchlist', 'liked' => 'liked'] as $group => $count) {
                if ($change['type'] !== 'episode' && isset($change[$group])) {
                    $counts[$count]++;
                }
            }
        }
        // The episodes in the diary too: the profile's figures count them.
        foreach ($episodes as [$show, $season, $episode, $watchedAt]) {
            try {
                $this->diary->log($profile, "tv:{$show}", $season, $episode, $watchedAt instanceof CarbonImmutable ? $watchedAt : null);
            } catch (Throwable) {
                // TMDb unavailable for that show: the episode stays watched.
            }
        }
        foreach ($ratings as [$type, $id, $record]) {
            try {
                $target = $record['episode'] !== null && $type === 'tv'
                    ? RatingTarget::episode($id, (int) $record['season'], (int) $record['episode'])
                    : RatingTarget::title($type === 'movie' ? MediaType::Movie : MediaType::Tv, $id);
                $comment = $record['comment'] ?? null;
                $this->ratings->save($profile, $target, (float) $record['rating'], $comment !== null, $comment);
                $counts['ratings']++;
            } catch (Throwable) {
                // A title TMDb no longer gives.
            }
        }

        return $counts;
    }
}
