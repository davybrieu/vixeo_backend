<?php

namespace App\Services\Imports;

use App\Services\Tmdb\TmdbClient;
use Throwable;

/**
 * The TMDb title of an imported record (docs/import.md): its TMDb id when the app gives it, else
 * through TMDb's « find » (IMDb, TheTVDB ids), else a search of its title (and year). Each identity
 * is looked up once per import; TMDb's answers are cached by TmdbClient.
 */
class TitleMatcher
{
    /** @var array<string, array{0: string, 1: int}|null> */
    private array $known = [];

    public function __construct(private TmdbClient $tmdb) {}

    /**
     * `[type, id]` (`movie` or `tv`), or null when TMDb doesn't know it.
     *
     * @param  array<string, mixed>  $record
     * @return array{0: string, 1: int}|null
     */
    public function match(array $record): ?array
    {
        $type = $record['type'];
        $episode = $record['episode'] !== null;
        $key = implode('|', [$type, $record['tmdb'], $record['imdb'], $record['tvdb'], mb_strtolower((string) $record['title']), $record['year'], $episode ? 'e' : '']);
        if (array_key_exists($key, $this->known)) {
            return $this->known[$key];
        }

        return $this->known[$key] = $this->lookup($record, $type, $episode);
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array{0: string, 1: int}|null
     */
    private function lookup(array $record, ?string $type, bool $episode): ?array
    {
        if ($record['tmdb'] !== null && $type !== null) {
            return [$type, (int) $record['tmdb']];
        }
        foreach (['imdb' => 'imdb_id', 'tvdb' => 'tvdb_id'] as $field => $source) {
            if ($record[$field] === null) {
                continue;
            }
            $found = $this->find((string) $record[$field], $source, $type, $episode);
            if ($found !== null) {
                return $found;
            }
        }
        // A TMDb id without its type: a movie, else a TV show.
        if ($record['tmdb'] !== null) {
            foreach (['movie', 'tv'] as $guess) {
                if ($this->exists($guess, (int) $record['tmdb'])) {
                    return [$guess, (int) $record['tmdb']];
                }
            }
        }
        if ($record['title'] !== null) {
            return $this->search((string) $record['title'], $record['year'], $type);
        }

        return null;
    }

    /** @return array{0: string, 1: int}|null */
    private function find(string $id, string $source, ?string $type, bool $episode): ?array
    {
        try {
            $found = $this->tmdb->get('find/'.rawurlencode($id), ['external_source' => $source]);
        } catch (Throwable) {
            return null;
        }
        $movie = $found['movie_results'][0]['id'] ?? null;
        $show = $found['tv_results'][0]['id'] ?? null;
        // An episode's own id: its TV show.
        $episodeShow = $found['tv_episode_results'][0]['show_id'] ?? null;
        $order = $type === 'movie' ? [['movie', $movie], ['tv', $show], ['tv', $episodeShow]]
            : [['tv', $show], ['tv', $episodeShow], ['movie', $movie]];
        if ($episode) {
            $order = [['tv', $show], ['tv', $episodeShow]];
        }
        foreach ($order as [$kind, $tmdb]) {
            if (is_numeric($tmdb)) {
                return [$kind, (int) $tmdb];
            }
        }

        return null;
    }

    private function exists(string $type, int $id): bool
    {
        try {
            return isset($this->tmdb->get("{$type}/{$id}")['id']);
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array{0: string, 1: int}|null */
    private function search(string $title, ?int $year, ?string $type): ?array
    {
        $kinds = $type === null ? ['movie', 'tv'] : [$type];
        $best = null;
        foreach ($kinds as $kind) {
            foreach ($year === null ? [null] : [$year, null] as $withYear) {
                $query = ['query' => $title, 'include_adult' => 'false'];
                if ($withYear !== null) {
                    $query[$kind === 'movie' ? 'year' : 'first_air_date_year'] = $withYear;
                }
                try {
                    $results = $this->tmdb->get("search/{$kind}", $query, 'search')['results'] ?? [];
                } catch (Throwable) {
                    continue;
                }
                foreach (array_slice(is_array($results) ? $results : [], 0, 5) as $result) {
                    if (! is_array($result) || ! isset($result['id'])) {
                        continue;
                    }
                    $score = $this->score($title, $year, $result, $kind);
                    if ($best === null || $score > $best[2]) {
                        $best = [$kind, (int) $result['id'], $score];
                    }
                }
                if ($best !== null && $best[2] >= 3) {
                    return [$best[0], $best[1]];
                }
            }
        }

        return $best !== null && $best[2] >= 1 ? [$best[0], $best[1]] : null;
    }

    /** @param  array<string, mixed>  $result */
    private function score(string $title, ?int $year, array $result, string $kind): float
    {
        $simple = fn (string $value) => preg_replace('/[^a-z0-9]+/', '', strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value)));
        $wanted = $simple($title);
        $names = array_filter([$result['title'] ?? null, $result['name'] ?? null, $result['original_title'] ?? null, $result['original_name'] ?? null], 'is_string');
        $score = 0.0;
        foreach ($names as $name) {
            if ($simple($name) === $wanted) {
                $score = max($score, 2.0);
            } elseif ($wanted !== '' && str_contains($simple($name), $wanted)) {
                $score = max($score, 1.0);
            }
        }
        $date = (string) ($result[$kind === 'movie' ? 'release_date' : 'first_air_date'] ?? '');
        if ($year !== null && $date !== '') {
            $diff = abs((int) substr($date, 0, 4) - $year);
            $score += $diff === 0 ? 1.5 : ($diff === 1 ? 1.0 : -1.0);
        }

        return $score + min(0.4, ((float) ($result['popularity'] ?? 0)) / 250);
    }
}
