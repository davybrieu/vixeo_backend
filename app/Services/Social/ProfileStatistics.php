<?php

namespace App\Services\Social;

use App\Enums\RatedType;
use App\Models\DiaryEntry;
use App\Models\Profile;
use App\Models\ProfileItem;
use App\Models\TmdbRating;
use App\Services\Tmdb\TmdbFormat as F;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The statistics of a profile (developer's request, 07/12/2026; their own page since 16/12/2026):
 * what a profile watched (this week, this month, this year, one past year or ever; films, shows or
 * both), how, when, what it likes, and its « personnalité » of viewer drawn from these figures
 * (docs/social.md). Read from the diary (`diary_entries`), the reviews and the synced items: a fixed
 * number of queries.
 */
class ProfileStatistics
{
    public function __construct(private ViewerStyles $styles) {}

    /** Where the hours and days of the week are counted. */
    public const TIMEZONE = 'Europe/Paris';

    /** The periods: this week (from Monday), this month, this year, ever. */
    public const PERIODS = ['week', 'month', 'year', 'all'];

    /** Only films or only shows (default: both). */
    public const TYPES = ['movie', 'tv'];

    /**
     * Where a period starts (null: ever) and ends (null: now): a past [year], else [period] in
     * Paris, from the start of this week (Monday), month or year.
     *
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null}
     */
    public static function range(?int $year, ?string $period): array
    {
        if ($year !== null) {
            return [CarbonImmutable::create($year, 1, 1, 0, 0, 0, self::TIMEZONE)->utc(),
                CarbonImmutable::create($year + 1, 1, 1, 0, 0, 0, self::TIMEZONE)->utc()];
        }
        $now = CarbonImmutable::now(self::TIMEZONE);

        return match ($period) {
            'week' => [$now->startOfWeek(CarbonImmutable::MONDAY)->utc(), null],
            'month' => [$now->startOfMonth()->utc(), null],
            'year' => [$now->startOfYear()->utc(), null],
            default => [null, null],
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function for(Profile $profile, ?int $year = null, ?string $period = null, ?string $type = null): array
    {
        $period = $year !== null ? null : (in_array($period, self::PERIODS, true) ? $period : 'all');
        $type = in_array($type, self::TYPES, true) ? $type : null;
        [$from, $to] = self::range($year, $period);
        $within = fn ($query, string $column) => $query
            ->when($from !== null, fn ($q) => $q->where($column, '>=', $from))
            ->when($to !== null, fn ($q) => $q->where($column, '<', $to));

        // Every entry of the period: the styles describe the viewer, whatever the type shown.
        $all = $within(DiaryEntry::query()->where('profile_id', $profile->id), 'watched_at')
            ->orderBy('watched_at')
            ->get(['media_type', 'tmdb_id', 'season_number', 'episode_number', 'title', 'year', 'poster_url', 'watched_at', 'rewatch', 'runtime', 'genres']);
        $entries = $type === null ? $all : $all->where('media_type', $type)->values();
        $allReviews = $within(TmdbRating::query()->where('profile_id', $profile->id), 'rated_at')
            ->get(['type', 'tmdb_id', 'title', 'poster_path', 'value', 'comment', 'rated_at']);
        $reviews = match ($type) {
            'movie' => $allReviews->filter(fn (TmdbRating $r) => $r->type === RatedType::Movie)->values(),
            'tv' => $allReviews->filter(fn (TmdbRating $r) => $r->type !== RatedType::Movie)->values(),
            default => $allReviews,
        };
        $items = ProfileItem::query()->where('profile_id', $profile->id)->where('source', 'tmdb')
            ->where(fn ($query) => $query->where('is_liked', true)->orWhere('is_favorite', true))
            ->when($type !== null, fn ($query) => $query->where('item_id', 'like', $type.':%'))
            ->get(['is_liked', 'is_favorite']);

        $movies = $entries->where('media_type', 'movie')->whereNull('episode_number');
        $episodes = $entries->whereNotNull('episode_number');
        $shows = $entries->where('media_type', 'tv')->groupBy('tmdb_id');
        $minutes = (int) $entries->sum(fn (DiaryEntry $e) => $e->media_type === 'tv' && $e->episode_number === null ? 0 : (int) $e->runtime);
        $titleReviews = $reviews->filter(fn (TmdbRating $r) => $r->type !== RatedType::Episode);

        $genres = $this->genres($entries);
        $hours = $this->hours($entries);
        $weekdays = $this->weekdays($entries);
        $decades = $this->decades($entries);
        $activeDays = $entries->map(fn (DiaryEntry $e) => $e->watched_at->setTimezone(self::TIMEZONE)->toDateString())->unique()->values();

        $figures = [
            'titles' => (int) ($movies->unique('tmdb_id')->count() + $shows->count()),
            'movies' => (int) ($movies->unique('tmdb_id')->count()),
            'shows' => (int) ($shows->count()),
            'episodes' => (int) ($episodes->count()),
            'minutes' => $minutes,
            'rewatches' => (int) ($entries->where('rewatch', true)->count()),
            'reviews' => (int) ($titleReviews->count() + $reviews->where('type', RatedType::Episode)->count()),
            'comments' => (int) ($reviews->filter(fn (TmdbRating $r) => trim((string) $r->comment) !== '')->count()),
            'average_rating' => $reviews->isEmpty() ? null : round((float) $reviews->avg('value'), 1),
            'liked' => (int) ($items->where('is_liked', true)->count()),
            'to_watch' => (int) ($items->where('is_favorite', true)->count()),
            'active_days' => (int) ($activeDays->count()),
            'longest_streak' => (int) ($this->longestStreak($activeDays)),
        ];

        return [
            'year' => $year,
            /**
             * `week`, `month`, `year`, `all`; null for a past year.
             *
             * @var string|null
             */
            'period' => $period === null ? null : (string) $period,
            /**
             * `movie`, `tv`; null: both.
             *
             * @var string|null
             */
            'type' => $type === null ? null : (string) $type,
            'figures' => $figures,
            /** @var list<array{name: string, count: int, share: float}> */
            'genres' => $genres,
            /**
             * Entries per month: the 12 months of [year], else the last 12 months (oldest first).
             *
             * @var list<array{month: string, count: int}>
             */
            'months' => $this->months($entries, $year),
            /**
             * Entries over the period, oldest first: a day each this week (Monday to Sunday) or this
             * month, else a month each (the 12 months of this or a past year, else the last 12).
             *
             * @var list<array{date: string, count: int}>
             */
            'timeline' => $this->timeline($entries, $year, $period),
            /** `day` or `month`: what each point of the `timeline` is. */
            'timeline_unit' => in_array($period, ['week', 'month'], true) ? 'day' : 'month',
            /**
             * Entries per day of the week, Monday first.
             *
             * @var list<int>
             */
            'weekdays' => $weekdays,
            /**
             * Entries per hour of the day (Paris), 0 to 23; entries logged without a time are left out.
             *
             * @var list<int>
             */
            'hours' => $hours,
            /** @var list<array{decade: int, count: int}> */
            'decades' => $decades,
            /**
             * How many reviews give each mark, 1 to 10 (half points rounded up).
             *
             * @var list<int>
             */
            'ratings' => $this->ratingSpread($reviews),
            /** @var list<array{id: int, title: string, poster_url: string|null, episodes: int}> */
            'top_shows' => $shows->sortByDesc(fn (Collection $group) => $group->count())->take(5)->map(fn (Collection $group) => [
                'id' => (int) $group->first()->tmdb_id,
                'title' => (string) $group->first()->title,
                'poster_url' => $group->first()->poster_url === null ? null : (string) $group->first()->poster_url,
                'episodes' => (int) $group->whereNotNull('episode_number')->count(),
            ])->values()->all(),
            /** @var list<array{type: string, id: int, title: string, poster_url: string|null, value: float}> */
            'best_rated' => $titleReviews->sortBy([['value', 'desc'], ['rated_at', 'desc']])->take(5)->map(fn (TmdbRating $r) => [
                'type' => $r->type === RatedType::Movie ? 'movie' : 'tv',
                'id' => (int) $r->tmdb_id,
                'title' => (string) $r->title,
                'poster_url' => F::image($r->poster_path, 'w342'),
                'value' => (float) $r->value,
            ])->values()->all(),
            'personality' => $this->personality($figures, $genres, $hours, $weekdays, $decades),
            /**
             * The styles of the viewer, like Bingers (« Cinéphile », « Oiseau de nuit »…), each with
             * where the profile stands among the viewers of Vixeo (`top_percent`: « Top 3 % »), the
             * best placed first; empty below 5 entries.
             *
             * @var list<array{key: string, name: string, emoji: string, description: string, top_percent: int}>
             */
            'styles' => $this->styles->for($all, (int) $allReviews->count(), $from, $to),
        ];
    }

    /**
     * The genres seen most (8 at most), with their share of the entries that have genres.
     *
     * @param  Collection<int, DiaryEntry>  $entries
     * @return list<array{name: string, count: int, share: float}>
     */
    private function genres(Collection $entries): array
    {
        $counts = [];
        $counted = 0;
        foreach ($entries as $entry) {
            $genres = array_values(array_filter($entry->genres ?? [], 'is_string'));
            if ($genres === []) {
                continue;
            }
            $counted++;
            foreach ($genres as $genre) {
                $counts[$genre] = ($counts[$genre] ?? 0) + 1;
            }
        }
        arsort($counts);

        return array_values(array_map(
            fn (string $name, int $count) => ['name' => $name, 'count' => $count, 'share' => round($count / max(1, $counted), 3)],
            array_keys(array_slice($counts, 0, 8, true)),
            array_slice($counts, 0, 8, true),
        ));
    }

    /**
     * @param  Collection<int, DiaryEntry>  $entries
     * @return list<int>
     */
    private function hours(Collection $entries): array
    {
        $hours = array_fill(0, 24, 0);
        foreach ($entries as $entry) {
            // Logged with a date only (an import): no hour to count.
            if ($entry->watched_at->format('H:i:s') === '00:00:00') {
                continue;
            }
            $hours[(int) $entry->watched_at->setTimezone(self::TIMEZONE)->format('G')]++;
        }

        return $hours;
    }

    /**
     * @param  Collection<int, DiaryEntry>  $entries
     * @return list<int>
     */
    private function weekdays(Collection $entries): array
    {
        $days = array_fill(0, 7, 0);
        foreach ($entries as $entry) {
            $days[(int) $entry->watched_at->setTimezone(self::TIMEZONE)->format('N') - 1]++;
        }

        return $days;
    }

    /**
     * @param  Collection<int, DiaryEntry>  $entries
     * @return list<array{decade: int, count: int}>
     */
    private function decades(Collection $entries): array
    {
        $decades = [];
        // A title once (not each episode).
        foreach ($entries->unique(fn (DiaryEntry $e) => $e->media_type.$e->tmdb_id) as $entry) {
            if ($entry->year !== null && $entry->year > 1880) {
                $decade = intdiv((int) $entry->year, 10) * 10;
                $decades[$decade] = ($decades[$decade] ?? 0) + 1;
            }
        }
        ksort($decades);

        return array_values(array_map(fn (int $decade, int $count) => ['decade' => $decade, 'count' => $count], array_keys($decades), $decades));
    }

    /**
     * @param  Collection<int, DiaryEntry>  $entries
     * @return list<array{date: string, count: int}>
     */
    private function timeline(Collection $entries, ?int $year, ?string $period): array
    {
        if (! in_array($period, ['week', 'month'], true)) {
            $start = $year === null && $period === 'year'
                ? CarbonImmutable::now(self::TIMEZONE)->startOfYear()->year
                : $year;

            return array_map(fn (array $m) => ['date' => $m['month'], 'count' => $m['count']], $this->months($entries, $start));
        }
        $now = CarbonImmutable::now(self::TIMEZONE);
        $start = $period === 'week' ? $now->startOfWeek(CarbonImmutable::MONDAY) : $now->startOfMonth();
        $length = $period === 'week' ? 7 : $now->daysInMonth;
        $days = [];
        for ($i = 0; $i < $length; $i++) {
            $days[$start->addDays($i)->toDateString()] = 0;
        }
        foreach ($entries as $entry) {
            $key = $entry->watched_at->setTimezone(self::TIMEZONE)->toDateString();
            if (isset($days[$key])) {
                $days[$key]++;
            }
        }

        return array_values(array_map(fn (string $date, int $count) => ['date' => $date, 'count' => $count], array_keys($days), $days));
    }

    /**
     * @param  Collection<int, DiaryEntry>  $entries
     * @return list<array{month: string, count: int}>
     */
    private function months(Collection $entries, ?int $year): array
    {
        $start = $year !== null
            ? CarbonImmutable::create($year, 1, 1, 0, 0, 0, self::TIMEZONE)
            : CarbonImmutable::now(self::TIMEZONE)->startOfMonth()->subMonths(11);
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $months[$start->addMonths($i)->format('Y-m')] = 0;
        }
        foreach ($entries as $entry) {
            $key = $entry->watched_at->setTimezone(self::TIMEZONE)->format('Y-m');
            if (isset($months[$key])) {
                $months[$key]++;
            }
        }

        return array_values(array_map(fn (string $month, int $count) => ['month' => $month, 'count' => $count], array_keys($months), $months));
    }

    /**
     * @param  Collection<int, TmdbRating>  $reviews
     * @return list<int>
     */
    private function ratingSpread(Collection $reviews): array
    {
        $spread = array_fill(0, 10, 0);
        foreach ($reviews as $review) {
            $spread[max(1, min(10, (int) ceil((float) $review->value))) - 1]++;
        }

        return $spread;
    }

    /** @param  Collection<int, string>  $days  sorted dates (Y-m-d) */
    private function longestStreak(Collection $days): int
    {
        $best = 0;
        $run = 0;
        $previous = null;
        foreach ($days as $day) {
            $date = CarbonImmutable::parse($day);
            $run = $previous !== null && $previous->addDay()->equalTo($date) ? $run + 1 : 1;
            $best = max($best, $run);
            $previous = $date;
        }

        return $best;
    }

    /**
     * The viewer the figures draw: a main profile (the trait that stands out most) and up to 4
     * other traits. Null below 5 entries (nothing to say yet).
     *
     * @param  array<string, int|float|null>  $figures
     * @param  list<array{name: string, count: int, share: float}>  $genres
     * @param  list<int>  $hours
     * @param  list<int>  $weekdays
     * @param  list<array{decade: int, count: int}>  $decades
     * @return array{key: string, name: string, emoji: string, description: string, traits: list<array{key: string, name: string, emoji: string, description: string}>}|null
     */
    private function personality(array $figures, array $genres, array $hours, array $weekdays, array $decades): ?array
    {
        $entries = (int) $figures['movies'] + (int) $figures['episodes'] + (int) $figures['shows'];
        if ($entries < 5) {
            return null;
        }

        $scores = [];
        $timed = max(1, array_sum($hours));
        $night = ($hours[22] + $hours[23] + $hours[0] + $hours[1] + $hours[2] + $hours[3] + $hours[4]) / $timed;
        $morning = ($hours[5] + $hours[6] + $hours[7] + $hours[8] + $hours[9]) / $timed;
        $week = max(1, array_sum($weekdays));
        $weekend = ($weekdays[5] + $weekdays[6]) / $week;
        $episodes = (int) $figures['episodes'];
        $movies = (int) $figures['movies'];
        $perShow = (int) $figures['shows'] > 0 ? $episodes / (int) $figures['shows'] : 0;
        $perDay = (int) $figures['active_days'] > 0 ? ($movies + $episodes) / (int) $figures['active_days'] : 0;
        $titles = max(1, (int) $figures['titles']);
        $reviewed = (int) $figures['reviews'] / $titles;
        $average = $figures['average_rating'];
        $old = array_sum(array_map(fn (array $d) => $d['decade'] < 2000 ? $d['count'] : 0, $decades)) / max(1, array_sum(array_column($decades, 'count')));
        $topGenre = $genres[0] ?? null;

        if ($episodes >= 20 && $perDay >= 3) {
            $scores['binge_watcher'] = min(1, $perDay / 6);
        }
        if ($movies >= 10 && $movies >= $episodes / 4) {
            $scores['cinephile'] = min(1, $movies / 100 + 0.3);
        }
        if ($episodes >= 30 && $perShow >= 15) {
            $scores['series_addict'] = min(1, $perShow / 40 + 0.3);
        }
        if ($timed >= 10 && $night >= 0.35) {
            $scores['night_owl'] = $night;
        }
        if ($timed >= 10 && $morning >= 0.25) {
            $scores['early_bird'] = $morning + 0.1;
        }
        if ($week >= 10 && $weekend >= 0.5) {
            $scores['weekend_watcher'] = $weekend;
        }
        if ((int) $figures['reviews'] >= 5 && $reviewed >= 0.4) {
            $scores['critic'] = min(1, $reviewed);
        }
        if ($average !== null && (int) $figures['reviews'] >= 5 && $average >= 8) {
            $scores['enthusiast'] = ($average - 7) / 3 + 0.2;
        }
        if ($average !== null && (int) $figures['reviews'] >= 5 && $average <= 6) {
            $scores['demanding'] = (7 - $average) / 4 + 0.3;
        }
        if (count($genres) >= 7 && $topGenre !== null && $topGenre['share'] < 0.3) {
            $scores['explorer'] = 0.6;
        }
        if ($topGenre !== null && $topGenre['share'] >= 0.4) {
            $scores['genre_fan'] = $topGenre['share'];
        }
        if (array_sum(array_column($decades, 'count')) >= 10 && $old >= 0.4) {
            $scores['nostalgic'] = $old;
        }
        if ((int) $figures['rewatches'] >= 5) {
            $scores['rewatcher'] = min(1, (int) $figures['rewatches'] / max(1, $movies + $episodes) * 4);
        }
        if ((int) $figures['longest_streak'] >= 14) {
            $scores['regular'] = min(1, (int) $figures['longest_streak'] / 60 + 0.3);
        }
        if ((int) $figures['to_watch'] >= 30 && (int) $figures['to_watch'] > $titles) {
            $scores['collector'] = 0.5;
        }
        if ($scores === []) {
            $scores['casual'] = 0.1;
        }
        arsort($scores);
        $keys = array_keys($scores);
        $describe = fn (string $key) => ['key' => $key, ...$this->trait($key, $topGenre['name'] ?? null)];
        $main = $describe($keys[0]);

        return [...$main, 'traits' => array_map($describe, array_slice($keys, 1, 4))];
    }

    /** @return array{name: string, emoji: string, description: string} */
    private function trait(string $key, ?string $genre): array
    {
        return match ($key) {
            'binge_watcher' => ['name' => 'Binge-watcheur', 'emoji' => '🍿', 'description' => 'Quand une série vous tient, vous enchaînez les épisodes sans compter.'],
            'cinephile' => ['name' => 'Cinéphile', 'emoji' => '🎬', 'description' => 'Le grand écran avant tout : les films occupent une grande place dans vos soirées.'],
            'series_addict' => ['name' => 'Accro aux séries', 'emoji' => '📺', 'description' => 'Vous suivez vos séries jusqu’au bout, saison après saison.'],
            'night_owl' => ['name' => 'Oiseau de nuit', 'emoji' => '🦉', 'description' => 'Vos meilleurs visionnages commencent quand tout le monde dort.'],
            'early_bird' => ['name' => 'Lève-tôt', 'emoji' => '🌅', 'description' => 'Un épisode avec le café : vous regardez volontiers le matin.'],
            'weekend_watcher' => ['name' => 'Spectateur du week-end', 'emoji' => '🛋️', 'description' => 'Le week-end, c’est sacré : canapé et écran.'],
            'critic' => ['name' => 'Critique', 'emoji' => '✍️', 'description' => 'Vous notez et commentez presque tout ce que vous regardez.'],
            'enthusiast' => ['name' => 'Enthousiaste', 'emoji' => '🤩', 'description' => 'Vous êtes généreux avec vos notes : vous savez apprécier.'],
            'demanding' => ['name' => 'Exigeant', 'emoji' => '🧐', 'description' => 'Une bonne note se mérite : vous êtes difficile à convaincre.'],
            'explorer' => ['name' => 'Explorateur', 'emoji' => '🧭', 'description' => 'Aucun genre ne vous fait peur : vous goûtez à tout.'],
            'genre_fan' => ['name' => $genre === null ? 'Fan d’un genre' : 'Fan de '.mb_strtolower($genre), 'emoji' => '❤️', 'description' => $genre === null ? 'Un genre domine vos visionnages.' : 'Le genre « '.$genre.' » domine vos visionnages.'],
            'nostalgic' => ['name' => 'Nostalgique', 'emoji' => '📼', 'description' => 'Vous aimez les classiques : beaucoup de vos titres datent d’avant 2000.'],
            'rewatcher' => ['name' => 'Fidèle', 'emoji' => '🔁', 'description' => 'Vous revoyez volontiers vos films et séries préférés.'],
            'regular' => ['name' => 'Assidu', 'emoji' => '📅', 'description' => 'Vous regardez quelque chose presque tous les jours.'],
            'collector' => ['name' => 'Collectionneur', 'emoji' => '🗂️', 'description' => 'Votre liste « À voir » grandit plus vite que vous ne la videz.'],
            default => ['name' => 'Spectateur tranquille', 'emoji' => '🌱', 'description' => 'Vous regardez à votre rythme, sans excès.'],
        };
    }
}
