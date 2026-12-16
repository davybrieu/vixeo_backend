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
    public const SHOWN = 10;

    /** A genre style: this share of the entries (with genres) at least, and this many entries. */
    private const GENRE_SHARE = 0.2;

    private const GENRE_ENTRIES = 5;

    /**
     * The styles drawn from a genre (developer's request, 07/12/2026: « horreur, etc. »): the TMDb
     * genre names (French, movies and TV) each counts, and how the style is called.
     *
     * @var array<string, array{genres: list<string>, name: string, emoji: string, description: string}>
     */
    public const GENRES = [
        'horror' => ['genres' => ['Horreur'], 'name' => 'Amateur de frissons', 'emoji' => '👻', 'description' => 'Les films d’horreur ne vous font pas peur : vous en redemandez.'],
        'comedy' => ['genres' => ['Comédie'], 'name' => 'Bon public', 'emoji' => '😂', 'description' => 'Vous aimez rire : les comédies tiennent une belle place.'],
        'action' => ['genres' => ['Action', 'Action & Adventure'], 'name' => 'Accro à l’adrénaline', 'emoji' => '💥', 'description' => 'Explosions et poursuites : l’action, c’est votre truc.'],
        'scifi' => ['genres' => ['Science-Fiction', 'Science-Fiction & Fantastique'], 'name' => 'Voyageur des étoiles', 'emoji' => '🚀', 'description' => 'La science-fiction vous emmène loin, et vous adorez ça.'],
        'fantasy' => ['genres' => ['Fantastique'], 'name' => 'Rêveur', 'emoji' => '🧙', 'description' => 'Magie et mondes imaginaires : le fantastique vous attire.'],
        'animation' => ['genres' => ['Animation'], 'name' => 'Fan d’animation', 'emoji' => '🎨', 'description' => 'Dessins animés, animés, 3D : l’animation n’a pas d’âge.'],
        'drama' => ['genres' => ['Drame'], 'name' => 'Âme sensible', 'emoji' => '🎭', 'description' => 'Les drames vous touchent : vous aimez les histoires fortes.'],
        'thriller' => ['genres' => ['Thriller'], 'name' => 'Amateur de suspense', 'emoji' => '🔪', 'description' => 'Vous aimez avoir le cœur qui bat jusqu’à la dernière minute.'],
        'crime' => ['genres' => ['Crime'], 'name' => 'Détective', 'emoji' => '🕵️', 'description' => 'Polars et enquêtes criminelles : vous menez l’enquête.'],
        'mystery' => ['genres' => ['Mystère'], 'name' => 'Enquêteur', 'emoji' => '🔍', 'description' => 'Les mystères à résoudre vous captivent.'],
        'romance' => ['genres' => ['Romance'], 'name' => 'Romantique', 'emoji' => '💘', 'description' => 'Les histoires d’amour ont une place dans votre cœur.'],
        'documentary' => ['genres' => ['Documentaire'], 'name' => 'Curieux', 'emoji' => '📚', 'description' => 'Les documentaires nourrissent votre soif d’apprendre.'],
        'history' => ['genres' => ['Histoire', 'Guerre', 'War & Politics'], 'name' => 'Historien', 'emoji' => '🏛️', 'description' => 'Films d’époque et de guerre : l’histoire vous passionne.'],
        'adventure' => ['genres' => ['Aventure'], 'name' => 'Aventurier', 'emoji' => '🗺️', 'description' => 'Grands espaces et quêtes épiques : vous partez à l’aventure.'],
        'family' => ['genres' => ['Familial', 'Kids'], 'name' => 'Spectateur en famille', 'emoji' => '👨‍👩‍👧', 'description' => 'Vous choisissez souvent des films à voir en famille.'],
        'music' => ['genres' => ['Musique'], 'name' => 'Mélomane', 'emoji' => '🎵', 'description' => 'Films musicaux et biographies de musiciens : la musique avant tout.'],
        'western' => ['genres' => ['Western'], 'name' => 'Cow-boy', 'emoji' => '🤠', 'description' => 'Les grands espaces de l’Ouest vous appellent.'],
        'reality' => ['genres' => ['Reality'], 'name' => 'Fan de téléréalité', 'emoji' => '📱', 'description' => 'La téléréalité fait partie de vos rendez-vous.'],
    ];

    private const COLUMNS = ['id', 'profile_id', 'media_type', 'tmdb_id', 'episode_number', 'year', 'watched_at', 'rewatch', 'runtime', 'genres'];

    /**
     * The styles of a profile whose [entries] (of the period) and [reviews] count are given, the
     * best placed first.
     *
     * @param  Collection<int, DiaryEntry>  $entries
     * @return list<array{key: string, name: string, emoji: string, description: string, top_percent: int}>
     */
    public function for(Collection $entries, int $reviews, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        if ($entries->count() < self::MINIMUM_ENTRIES) {
            return [];
        }
        $mine = self::metrics($entries, $reviews);
        $everyone = $this->distribution($from, $to);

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
     * @return array<string, float|string|null> movies, shows, episodes, minutes, night, morning,
     *                                          weekend, reviews, genres, genre_share, top_genre, old,
     *                                          rewatches, binge, then genre_{style} and
     *                                          genre_{style}_share for each of [GENRES]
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
        $byStyle = [];
        foreach (self::GENRES as $key => $style) {
            $count = 0;
            foreach ($style['genres'] as $name) {
                $count += $genres[$name] ?? 0;
            }
            $byStyle["genre_{$key}"] = (float) $count;
            $byStyle["genre_{$key}_share"] = $withGenres > 0 ? $count / $withGenres : 0.0;
        }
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
            ...$byStyle,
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
            // A genre without a style of its own (the others: below).
            'genre_fan' => ['genre_share', fn (array $m) => ($m['genre_share'] ?? 0) >= 0.4 && ! self::hasGenreStyle($m['top_genre'])],
            'nostalgic' => ['old', fn (array $m) => ($m['old'] ?? 0) >= 0.4],
            'rewatcher' => ['rewatches', fn (array $m) => $m['rewatches'] >= 3],
            // One per genre (« Amateur de frissons » for horror…), compared on its entries.
            ...array_combine(
                array_map(fn (string $key) => "genre_{$key}", array_keys(self::GENRES)),
                array_map(fn (string $key) => ["genre_{$key}", fn (array $m) => $m["genre_{$key}"] >= self::GENRE_ENTRIES
                    && $m["genre_{$key}_share"] >= self::GENRE_SHARE], array_keys(self::GENRES)),
            ),
        ];
    }

    private static function hasGenreStyle(?string $genre): bool
    {
        foreach (self::GENRES as $style) {
            if (in_array($genre, $style['genres'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The figures of every profile with [MINIMUM_ENTRIES] entries in the period, per metric
     * (nulls left out), read in one pass over the diary and kept [CACHE_SECONDS].
     *
     * @return array<string, list<float>>
     */
    private function distribution(?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $key = 'viewer-styles:'.($from?->format('YmdHi') ?? 'all').':'.($to?->format('YmdHi') ?? 'now');

        return Cache::remember($key, self::CACHE_SECONDS, function () use ($from, $to) {
            $reviews = TmdbRating::query()
                ->when($from !== null, fn ($query) => $query->where('rated_at', '>=', $from))
                ->when($to !== null, fn ($query) => $query->where('rated_at', '<', $to))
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
                ->when($from !== null, fn ($q) => $q->where('watched_at', '>=', $from))
                ->when($to !== null, fn ($q) => $q->where('watched_at', '<', $to))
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
        if (str_starts_with($key, 'genre_') && isset(self::GENRES[substr($key, 6)])) {
            $style = self::GENRES[substr($key, 6)];

            return ['name' => $style['name'], 'emoji' => $style['emoji'], 'description' => $style['description']];
        }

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
