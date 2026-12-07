<?php

namespace App\Services\Imports;

use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Reads the export of another app (docs/import.md): a ZIP, a CSV or a JSON file, as Letterboxd,
 * Trakt, TV Time, Simkl, BetaSeries, Refract… give them. Every row becomes the same records,
 * whatever the app: what was watched (a movie, a TV show, an episode), rated, put on the
 * watchlist or liked, with the ids it gives (TMDb, IMDb, TheTVDB) or its title and year.
 *
 * A record: `kind` (watched, rating, watchlist, liked), `type` (movie, tv or null), `tmdb`, `imdb`,
 * `tvdb`, `title`, `year`, `season`, `episode`, `rating` (0.5 to 10), `comment`, `at`.
 */
class ImportReader
{
    /** At most this many records are read from a file. */
    public const MAX_RECORDS = 20000;

    /** Sources the apps offer (docs/import.md); `other`: any CSV or JSON. */
    public const SOURCES = ['letterboxd', 'trakt', 'tvtime', 'simkl', 'betaseries', 'refract', 'imdb', 'other'];

    private const KEYS = [
        'tmdb' => ['tmdb', 'tmdb_id', 'tmdbid', 'ids_tmdb', 'the_movie_db_id', 'themoviedb_id', 'tmdb_movie_id', 'tmdb_show_id'],
        'imdb' => ['imdb', 'imdb_id', 'imdbid', 'ids_imdb', 'const', 'imdb_tconst'],
        'tvdb' => ['tvdb', 'tvdb_id', 'tvdbid', 'thetvdb_id', 'thetvdb', 'ids_tvdb', 'tv_show_id', 'show_tvdb_id', 'series_tvdb_id'],
        'title' => ['title', 'name', 'film', 'film_title', 'movie', 'movie_title', 'movie_name', 'tv_show_name', 'series_name', 'show_name', 'show_title', 'show', 'serie', 'series', 'original_title', 'titre'],
        'year' => ['year', 'release_year', 'annee', 'year_released'],
        'released' => ['release_date', 'released', 'first_air_date', 'date_de_sortie'],
        'type' => ['type', 'media_type', 'kind', 'entity_type', 'title_type', 'category'],
        'season' => ['season', 'season_number', 'episode_season_number', 'season_num', 'saison'],
        'episode' => ['episode', 'episode_number', 'number', 'episode_num', 'ep'],
        'rating' => ['rating', 'user_rating', 'my_rating', 'your_rating', 'note', 'score', 'rating10', 'stars'],
        'at' => ['watched_at', 'watched_date', 'last_watched_at', 'date_watched', 'seen_at', 'watched_on', 'date_rated', 'rated_at', 'listed_at', 'added_at', 'date_added', 'date', 'created', 'created_at', 'updated_at', 'vu_le'],
        'status' => ['status', 'list', 'watchlist', 'state', 'statut', 'watch_status'],
        'comment' => ['review', 'comment', 'commentaire', 'critique'],
    ];

    /** @var array<string, int> */
    private array $counts = ['rows' => 0];

    /**
     * The records of [path] (its original name: [name]).
     *
     * @return list<array<string, mixed>>
     */
    public function read(string $path, string $name, string $source): array
    {
        $records = [];
        foreach ($this->files($path, $name) as [$file, $contents]) {
            foreach ($this->rows($file, $contents) as [$row, $hint]) {
                $this->counts['rows']++;
                foreach ($this->records($row, $hint ?? self::hintOf($file), $source) as $record) {
                    $records[self::identity($record)] = $record;
                    if (count($records) >= self::MAX_RECORDS) {
                        return array_values($records);
                    }
                }
            }
        }

        return array_values($records);
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        return $this->counts;
    }

    /**
     * The CSV and JSON files of a ZIP, or the file itself.
     *
     * @return iterable<array{0: string, 1: string}>
     */
    private function files(string $path, string $name): iterable
    {
        $head = (string) file_get_contents($path, false, null, 0, 4);
        if ($head === "PK\x03\x04") {
            $zip = new ZipArchive;
            if ($zip->open($path) !== true) {
                throw new RuntimeException('Unreadable ZIP file.');
            }
            try {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entry = (string) $zip->getNameIndex($i);
                    $base = strtolower(basename($entry));
                    // Letterboxd: its lists, deleted and orphaned entries, its profile; macOS leftovers.
                    if (! preg_match('/\.(csv|json|tsv)$/', $base) || str_starts_with($base, '._')
                        || preg_match('#(^|/)(lists|deleted|orphaned|__MACOSX)/#i', $entry)
                        || in_array($base, ['profile.csv', 'comments.csv', 'social.csv'], true)) {
                        continue;
                    }
                    $stat = $zip->statIndex($i);
                    if (is_array($stat) && ($stat['size'] ?? 0) > 100 * 1024 * 1024) {
                        continue;
                    }
                    yield [$entry, (string) $zip->getFromIndex($i)];
                }
            } finally {
                $zip->close();
            }

            return;
        }
        yield [$name, (string) file_get_contents($path)];
    }

    /**
     * The rows of a file: each an array of fields (their name made simple), with what its JSON
     * parents say about it (a watchlist…).
     *
     * @return iterable<array{0: array<string, mixed>, 1: string|null}>
     */
    private function rows(string $file, string $contents): iterable
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;
        $trimmed = ltrim($contents);
        if ($trimmed !== '' && ($trimmed[0] === '[' || $trimmed[0] === '{')) {
            $json = json_decode($contents, true);
            if (is_array($json)) {
                yield from $this->jsonRows($json, null);

                return;
            }
        }
        yield from $this->csvRows($contents);
    }

    /** @return iterable<array{0: array<string, mixed>, 1: null}> */
    private function csvRows(string $contents): iterable
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return;
        }
        fwrite($stream, $contents);
        rewind($stream);
        $first = (string) fgets($stream);
        rewind($stream);
        $delimiter = match (true) {
            substr_count($first, "\t") > substr_count($first, ',') => "\t",
            substr_count($first, ';') > substr_count($first, ',') => ';',
            default => ',',
        };
        $header = fgetcsv($stream, null, $delimiter, '"', '');
        if (! is_array($header)) {
            return;
        }
        $keys = array_map(fn ($key) => self::key((string) $key), $header);
        while (($line = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            if ($line === [null]) {
                continue;
            }
            $row = [];
            foreach ($keys as $i => $key) {
                if ($key !== '' && isset($line[$i]) && ! isset($row[$key])) {
                    $row[$key] = $line[$i];
                }
            }
            yield [$row, null];
        }
        fclose($stream);
    }

    /**
     * Trakt (`{"movie": {...}, "watched_at"}`, `{"show": {...}, "seasons": [...]}`), Simkl
     * (`{"movies": [...], "shows": [...]}`) and plain objects, at any depth.
     *
     * @param  array<array-key, mixed>  $node
     * @return iterable<array{0: array<string, mixed>, 1: string|null}>
     */
    private function jsonRows(array $node, ?string $hint): iterable
    {
        if (array_is_list($node)) {
            foreach ($node as $child) {
                if (is_array($child)) {
                    yield from $this->jsonRows($child, $hint);
                }
            }

            return;
        }
        $media = $node['movie'] ?? $node['show'] ?? $node['anime'] ?? null;
        $isTitle = is_array($media) || isset($node['ids']) || (isset($node['title']) && ! self::hasLists($node));
        if (! $isTitle) {
            foreach ($node as $key => $child) {
                if (is_array($child)) {
                    yield from $this->jsonRows($child, self::hintOf((string) $key) ?? $hint);
                }
            }

            return;
        }

        // The fields of the row: those of the title (title, year, ids) then those around it.
        $row = [];
        $type = isset($node['movie']) ? 'movie' : (isset($node['show']) || isset($node['anime']) ? 'tv' : null);
        foreach ([is_array($media) ? $media : [], $node] as $fields) {
            foreach (self::flatten($fields) as $key => $value) {
                $row[$key] ??= $value;
            }
        }
        if ($type !== null) {
            $row['type'] = $type;
        }
        $episode = $node['episode'] ?? null;
        if (is_array($episode)) {
            $row['type'] = 'tv';
            $row['season'] = $episode['season'] ?? null;
            $row['episode'] = $episode['number'] ?? null;
            yield [$row, $hint];

            return;
        }
        $seasons = $node['seasons'] ?? (is_array($media) ? ($media['seasons'] ?? null) : null);
        if (is_array($seasons) && $seasons !== []) {
            $any = false;
            foreach ($seasons as $season) {
                foreach (is_array($season) ? ($season['episodes'] ?? []) : [] as $ep) {
                    if (! is_array($ep)) {
                        continue;
                    }
                    $any = true;
                    yield [[
                        ...$row,
                        'type' => 'tv',
                        'season' => $season['number'] ?? null,
                        'episode' => $ep['number'] ?? null,
                        'watched_at' => $ep['last_watched_at'] ?? $ep['watched_at'] ?? $row['last_watched_at'] ?? null,
                        'rating' => $ep['rating'] ?? null,
                        'status' => null,
                    ], $hint];
                }
            }
            if ($any && ! isset($row['rating']) && ! isset($row['user_rating'])) {
                return;
            }
            $row['status'] ??= $hint === 'watchlist' ? 'watchlist' : 'watched';
        }
        yield [$row, $hint];
    }

    /** @param  array<array-key, mixed>  $node */
    private static function hasLists(array $node): bool
    {
        foreach ($node as $child) {
            if (is_array($child) && array_is_list($child) && $child !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Scalars of an object, nested objects joined by `_` (`ids.tmdb` → `ids_tmdb`).
     *
     * @param  array<array-key, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function flatten(array $fields, string $prefix = ''): array
    {
        $flat = [];
        foreach ($fields as $key => $value) {
            $name = self::key($prefix.$key);
            if (is_array($value)) {
                if (! array_is_list($value) && $prefix === '') {
                    $flat += self::flatten($value, $key.'_');
                }

                continue;
            }
            $flat[$name] = $value;
        }

        return $flat;
    }

    /**
     * The records of a row.
     *
     * @param  array<string, mixed>  $row
     * @return list<array<string, mixed>>
     */
    private function records(array $row, ?string $hint, string $source): array
    {
        $base = [
            'type' => self::type(self::pick($row, 'type'), $source),
            'tmdb' => self::positive(self::pick($row, 'tmdb')),
            'imdb' => self::imdb(self::pick($row, 'imdb')),
            'tvdb' => self::positive(self::pick($row, 'tvdb')),
            'title' => self::text(self::pick($row, 'title')),
            'year' => self::year(self::pick($row, 'year')) ?? self::year(self::pick($row, 'released')),
            'season' => null,
            'episode' => null,
            'at' => self::date(self::pick($row, 'at')),
        ];
        // The episode only with its season (« number » alone is often something else).
        $season = self::number(self::pick($row, 'season'));
        $episode = $season === null ? null : self::number(self::pick($row, 'episode'));
        if ($season !== null && $episode !== null) {
            $base['type'] = 'tv';
            $base['season'] = $season;
            $base['episode'] = $episode;
        }
        // IMDb's export (`Title Type`: movie, tvSeries, tvEpisode…).
        if ($base['type'] === null && is_string($row['title_type'] ?? null)) {
            $base['type'] = str_contains(strtolower($row['title_type']), 'tv') ? 'tv' : 'movie';
        }
        if ($base['tmdb'] === null && $base['imdb'] === null && $base['tvdb'] === null && $base['title'] === null) {
            return [];
        }

        $status = self::statusKind(self::pick($row, 'status'));
        $kind = $status ?? $hint ?? 'watched';
        if ($kind === 'skip') {
            return [];
        }
        $records = [];
        $rating = self::rating(self::pick($row, 'rating'), $source, $row);
        if ($kind === 'watchlist' || $kind === 'liked') {
            $records[] = ['kind' => $kind, ...$base];
        } elseif ($kind === 'rating') {
            if ($rating !== null) {
                $records[] = ['kind' => 'rating', ...$base, 'rating' => $rating, 'comment' => self::text(self::pick($row, 'comment'), 5000)];
            }
        } else {
            $records[] = ['kind' => 'watched', ...$base];
            if ($rating !== null) {
                $records[] = ['kind' => 'rating', ...$base, 'rating' => $rating, 'comment' => self::text(self::pick($row, 'comment'), 5000)];
            }
        }
        // Letterboxd's diary: a « Rewatch » is still one title watched; its likes are films.
        if (($row['liked'] ?? null) === true || in_array(strtolower((string) ($row['liked'] ?? $row['loved'] ?? '')), ['yes', 'true', '1'], true)) {
            $records[] = ['kind' => 'liked', ...$base];
        }

        return $records;
    }

    /** What a file or a JSON key says about its rows. */
    private static function hintOf(string $name): ?string
    {
        // The whole path: Letterboxd keeps its liked films in `likes/films.csv`.
        $name = strtolower($name);

        return match (true) {
            (bool) preg_match('/watch[\s_-]?list|plan[\s_-]?to|to[\s_-]?watch|a[\s_-]?voir|wishlist/', $name) => 'watchlist',
            (bool) preg_match('/rating|ratings|notes?\b|reviews?/', $name) => 'rating',
            (bool) preg_match('/like|loved|favou?rite/', $name) => 'liked',
            (bool) preg_match('/watched|history|diary|seen|completed|films|movies|shows|episodes|tracking/', $name) => 'watched',
            default => null,
        };
    }

    private static function statusKind(mixed $status): ?string
    {
        if (is_bool($status)) {
            return $status ? 'watchlist' : null;
        }
        $status = strtolower(trim((string) $status));

        return match (true) {
            $status === '' => null,
            (bool) preg_match('/plan|to[\s_-]?watch|watchlist|want|a voir|à voir|wish/', $status) => 'watchlist',
            (bool) preg_match('/drop|abandon|hold|pause/', $status) => 'skip',
            (bool) preg_match('/complet|watched|seen|watching|finished|vu|termin|en cours|current/', $status) => 'watched',
            default => null,
        };
    }

    /** @param  array<string, mixed>  $row */
    private static function pick(array $row, string $field): mixed
    {
        foreach (self::KEYS[$field] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') {
                return $row[$key];
            }
        }

        return null;
    }

    private static function key(string $key): string
    {
        $key = strtolower(trim($key));
        $key = strtr($key, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'û' => 'u', 'ô' => 'o', 'ç' => 'c']);

        return trim((string) preg_replace('/[^a-z0-9]+/', '_', $key), '_');
    }

    private static function type(mixed $value, string $source): ?string
    {
        $value = strtolower(trim((string) $value));

        return match (true) {
            (bool) preg_match('/^(movie|movies|film|films|feature)$/', $value) => 'movie',
            (bool) preg_match('/show|series|serie|tv|anime|episode/', $value) => 'tv',
            $source === 'letterboxd' => 'movie',
            $source === 'tvtime' || $source === 'betaseries' => 'tv',
            default => null,
        };
    }

    private static function positive(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private static function number(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value >= 0 && (int) $value < 100000 ? (int) $value : null;
    }

    private static function imdb(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\b(tt\d{5,10})\b/', $value, $match) === 1 ? $match[1] : null;
    }

    private static function text(mixed $value, int $max = 300): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private static function year(mixed $value): ?int
    {
        if (is_numeric($value) && (int) $value >= 1870 && (int) $value <= 2100) {
            return (int) $value;
        }

        return is_string($value) && preg_match('/\b(18[7-9]\d|19\d\d|20\d\d)\b/', $value, $match) === 1 ? (int) $match[1] : null;
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }
        try {
            $date = is_numeric($value) && (int) $value > 100000000
                ? CarbonImmutable::createFromTimestamp((int) ((int) $value > 100000000000 ? $value / 1000 : $value))
                : CarbonImmutable::parse((string) $value);
        } catch (Throwable) {
            return null;
        }

        return $date->year >= 1900 && $date->isPast() ? $date->utc() : null;
    }

    /**
     * A mark out of 10: Letterboxd and other 5-star scales are doubled.
     *
     * @param  array<string, mixed>  $row
     */
    private static function rating(mixed $value, string $source, array $row): ?float
    {
        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
            // « ★★★½ ».
            if (preg_match('/^[★☆½]+$/u', $value) === 1) {
                $value = mb_substr_count($value, '★') + (str_contains($value, '½') ? 0.5 : 0);
            }
        }
        if (! is_numeric($value) || (float) $value <= 0) {
            return null;
        }
        $value = (float) $value;
        $fiveStars = in_array($source, ['letterboxd', 'betaseries', 'refract'], true) || isset($row['stars']);
        if ($fiveStars && $value <= 5) {
            $value *= 2;
        } elseif ($value > 10 && $value <= 100) {
            $value /= 10;
        }

        return max(0.5, min(10.0, round($value * 2) / 2));
    }

    /** @param  array<string, mixed>  $record */
    private static function identity(array $record): string
    {
        $id = $record['tmdb'] ?? $record['imdb'] ?? $record['tvdb'] ?? mb_strtolower((string) $record['title']).'|'.$record['year'];

        return implode('|', [$record['kind'], $record['type'], $id, $record['season'], $record['episode']]);
    }
}
