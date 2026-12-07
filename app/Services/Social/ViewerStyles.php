<?php

namespace App\Services\Social;

use App\Models\DiaryEntry;
use App\Models\TmdbRating;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The « styles » of a viewer, like Bingers (developer's request, 07/12/2026): « Cinéphile » when a
 * profile watches more movies than TV shows, « Oiseau de nuit » when it watches at night… each
 * with where it stands among the viewers of Vixeo: « Top 3 % des utilisateurs de Vixeo ».
 *
 * The figures of every profile (same period) are read from the diary in one pass and kept
 * [CACHE_SECONDS] (docs/social.md, « Statistiques »).
 */
class ViewerStyles
{
    public const CACHE_SECONDS = 3 * 3600;

    /** Entries a profile needs before it has a style (and counts in the comparisons). */
    public const MINIMUM_ENTRIES = 5;

    /** Styles given at most. */
    public const SHOWN = 8;

    private const COLUMNS = ['id', 'profile_id', 'media_type', 'tmdb_id', 'episode_number', 'year', 'watched_at', 'rewatch', 'runtime', 'genres'];

    /**
     * The styles of a profile whose [entries] (of the period) and [reviews] count are given, the
     * best placed first.
     *
     * @param  Collection<int, DiaryEntry>  $entries
     * @return list<array{key: string, name: string, emoji: string, description: string, top_percent: int}>
     */
    public function for(Collection $entries, int $reviews, ?int $year): array
    {
        if ($entries->count() < self::MINIMUM_ENTRIES) {
            return [];
        }
        $mine = self::metrics($entries, $reviews);
        $everyone = $this->distribution($year);

        $styles = [];
        foreach (self::rules() as $key => [$metric, $applies]) {
            $value = $mine[$metric] ?? null;
            if ($value === null || ! $applies($mine)) {
                continue;
            }
            $values = $everyone[$metric] ?? [];
            $greater = count(array_filter($values, fn (float $other) => $other > $value + 1e-9));
            $total = max(count($values), $greater + 1);
            $styles[] = [
                'key' => $key,
                ...self::describe($key, $mine['top_genre']),
                /** « Top 3 % des utilisateurs de Vixeo »: 1 to 100. */
                'top_percent' => (int) max(1, min(100, (int) ceil(100 * ($greater + 1) / $total))),
            ];
        }
        usort($styles, fn (array $a, array $b) => $a['top_percent'] <=> $b['top_percent']);

        return array_slice($styles, 0, self::SHOWN);
    }

    /**
     * What the styles compare, for one profile.
     *
     * @param  Collection<int, DiaryEntry>  $entries
     * @return array{movies: float, shows: float, episodes: float, minutes: float, night: float|null, morning: float|null, weekend: float|null, reviews: float, genres: float, genre_share: float|null, top_genre: string|null, old: float|null, rewatches: float, binge: float}
     */
    public static function metrics(Collection $entries, int $reviews): array
    {
        $movies = $entries->where('media_type', 'movie')->whereNull('episode_number');
        $episodes = $entries->whereNotNull('episode_number');
        $timed = $entries->filter(fn (DiaryEntry $e) => $e->watched_at->format('H:i:s') !== '00:00:00');
        $hour = fn (DiaryEntry $e) => (int) $e->watched_at->setTimezone(ProfileStatistics::TIMEZONE)->format('G');
        $night = $timed->filter(fn (DiaryEntry $e) => $hour($e) >= 22 || $hour($e) <= 4)->count();
        $morning = $timed->filter(fn (DiaryEntry $e) => $hour($e) >= 5 && $hour($e) <= 9)->count();
        $weekend = $entries->filter(fn (DiaryEntry $e) => (int) $e->watched_at->setTimezone(ProfileStatistics::TIMEZONE)->format('N') >= 6)->count();

        $genres = [];
        $withGenres = 0;
        foreach ($entries as $entry) {
            $names = array_values(array_filter($entry->genres ?? [], 'is_string'));
            if ($names !== []) {
                $withGenres++;
            }
            foreach ($names as $name) {
                $genres[$name] = ($genres[$name] ?? 0) + 1;
            }
        }
        arsort($genres);
        $topGenre = array_key_first($genres);

        $titles = $entries->unique(fn (DiaryEntry $e) => $e->media_type.$e->tmdb_id)
            ->filter(fn (DiaryEntry $e) => $e->year !== null && $e->year > 1880);
        $old = $titles->filter(fn (DiaryEntry $e) => $e->year < 2000)->count();
        $perDay = $episodes->countBy(fn (DiaryEntry $e) => $e->watched_at->setTimezone(ProfileStatistics::TIMEZONE)->toDateString());

        return [
            'movies' => (float) $movies->unique('tmdb_id')->count(),
            'shows' => (float) $entries->where('media_type', 'tv')->unique('tmdb_id')->count(),
            'episodes' => (float) $episodes->count(),
            'minutes' => (float) $entries->sum(fn (DiaryEntry $e) => $e->media_type === 'tv' && $e->episode_number === null ? 0 : (int) $e->runtime),
            'night' => $timed->count() >= 10 ? $night / $timed->count() : null,
            'morning' => $timed->count() >= 10 ? $morning / $timed->count() : null,
            'weekend' => $entries->count() >= 10 ? $weekend / $entries->count() : null,
            'reviews' => (float) $reviews,
            'genres' => (float) count($genres),
            'genre_share' => $topGenre === null || $withGenres < 10 ? null : $genres[$topGenre] / $withGenres,
            'top_genre' => $topGenre === null ? null : (string) $topGenre,
            'old' => $titles->count() >= 10 ? $old / $titles->count() : null,
            'rewatches' => (float) $entries->where('rewatch', true)->count(),
            'binge' => (float) ($perDay->max() ?? 0),
        ];
    }

    /**
     * Each style: the figure it compares, and when a profile has it.
     *
     * @return array<string, array{0: string, 1: callable(array<string, mixed>): bool}>
     */
    private static function rules(): array
    {
        return [
            // More movies than TV shows: a cinephile (developer's example).
            'cinephile' => ['movies', fn (array $m) => $m['movies'] >= 3 && $m['movies'] > $m['shows']],
            'series_addict' => ['episodes', fn (array $m) => $m['shows'] >= 1 && $m['shows'] >= $m['movies'] && $m['episodes'] >= 5],
            'binge_watcher' => ['binge', fn (array $m) => $m['binge'] >= 4],
            'marathoner' => ['minutes', fn (array $m) => $m['minutes'] >= 600],
            'night_owl' => ['night', fn (array $m) => ($m['night'] ?? 0) >= 0.35],
            'early_bird' => ['morning', fn (array $m) => ($m['morning'] ?? 0) >= 0.25],
            'weekend_watcher' => ['weekend', fn (array $m) => ($m['weekend'] ?? 0) >= 0.5],
            'critic' => ['reviews', fn (array $m) => $m['reviews'] >= 3],
            'explorer' => ['genres', fn (array $m) => $m['genres'] >= 8],
            'genre_fan' => ['genre_share', fn (array $m) => ($m['genre_share'] ?? 0) >= 0.4],
            'nostalgic' => ['old', fn (array $m) => ($m['old'] ?? 0) >= 0.4],
            'rewatcher' => ['rewatches', fn (array $m) => $m['rewatches'] >= 3],
        ];
    }

    /**
     * The figures of every profile with [MINIMUM_ENTRIES] entries in the period, per metric
     * (nulls left out), read in one pass over the diary and kept [CACHE_SECONDS].
     *
     * @return array<string, list<float>>
     */
    private function distribution(?int $year): array
    {
        return Cache::remember('viewer-styles:'.($year ?? 'all'), self::CACHE_SECONDS, function () use ($year) {
            $reviews = TmdbRating::query()
                ->when($year !== null, fn ($query) => $query->whereYear('rated_at', $year))
                ->selectRaw('profile_id, count(*) as aggregate')->groupBy('profile_id')
                ->pluck('aggregate', 'profile_id');
            $values = [];
            $add = function (Collection $entries) use (&$values, $reviews) {
                if ($entries->count() < self::MINIMUM_ENTRIES) {
                    return;
                }
                $metrics = self::metrics($entries, (int) ($reviews[$entries->first()->profile_id] ?? 0));
                foreach ($metrics as $metric => $value) {
                    if (is_float($value)) {
                        $values[$metric][] = $value;
                    }
                }
            };

            $current = null;
            $group = collect();
            $query = DiaryEntry::query()->select(self::COLUMNS)
                ->when($year !== null, fn ($q) => $q
                    ->where('watched_at', '>=', CarbonImmutable::create($year, 1, 1, 0, 0, 0, 'UTC'))
                    ->where('watched_at', '<', CarbonImmutable::create($year + 1, 1, 1, 0, 0, 0, 'UTC')))
                ->orderBy('profile_id')->orderBy('id');
            foreach ($query->lazy(2000) as $entry) {
                if ($current !== null && $entry->profile_id !== $current) {
                    $add($group);
                    $group = collect();
                }
                $current = $entry->profile_id;
                $group->push($entry);
            }
            $add($group);

            return $values;
        });
    }

    /** @return array{name: string, emoji: string, description: string} */
    private static function describe(string $key, ?string $genre): array
    {
        return match ($key) {
            'cinephile' => ['name' => 'Cinéphile', 'emoji' => '🎬', 'description' => 'Vous regardez plus de films que de séries.'],
            'series_addict' => ['name' => 'Sériephile', 'emoji' => '📺', 'description' => 'Les séries avant tout : vous enchaînez les saisons.'],
            'binge_watcher' => ['name' => 'Binge-watcheur', 'emoji' => '🍿', 'description' => 'Quand une série vous tient, vous regardez plusieurs épisodes d’affilée.'],
            'marathoner' => ['name' => 'Marathonien', 'emoji' => '⏱️', 'description' => 'Vous cumulez les heures devant l’écran.'],
            'night_owl' => ['name' => 'Oiseau de nuit', 'emoji' => '🦉', 'description' => 'Vos visionnages commencent quand tout le monde dort.'],
            'early_bird' => ['name' => 'Lève-tôt', 'emoji' => '🌅', 'description' => 'Vous regardez volontiers le matin.'],
            'weekend_watcher' => ['name' => 'Spectateur du week-end', 'emoji' => '🛋️', 'description' => 'Le week-end, c’est canapé et écran.'],
            'critic' => ['name' => 'Critique', 'emoji' => '✍️', 'description' => 'Vous notez et commentez ce que vous regardez.'],
            'explorer' => ['name' => 'Explorateur', 'emoji' => '🧭', 'description' => 'Aucun genre ne vous fait peur : vous goûtez à tout.'],
            'genre_fan' => [
                'name' => $genre === null ? 'Fan d’un genre' : 'Fan de '.mb_strtolower($genre),
                'emoji' => '❤️',
                'description' => $genre === null ? 'Un genre domine vos visionnages.' : 'Le genre « '.$genre.' » domine vos visionnages.',
            ],
            'nostalgic' => ['name' => 'Nostalgique', 'emoji' => '📼', 'description' => 'Vous aimez les classiques d’avant 2000.'],
            default => ['name' => 'Fidèle', 'emoji' => '🔁', 'description' => 'Vous revoyez volontiers vos films et séries préférés.'],
        };
    }
}
