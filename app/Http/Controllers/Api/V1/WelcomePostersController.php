<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Tmdb\TmdbClient;
use App\Services\Tmdb\TmdbFormat;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The posters of the animated background of the sign-in pages (developer's request, 15/12/2026,
 * after bingers.com): this week's trending movies and TV shows on TMDb.
 *
 * @tags Catalogue
 */
class WelcomePostersController extends Controller
{
    /** Kept 6 hours; the last good list stays a week when TMDb fails. */
    public const TTL_SECONDS = 21_600;

    private const KEY = 'welcome:posters';

    private const LAST_GOOD_KEY = 'welcome:posters:last-good';

    /** Posters of the list, movies and TV shows mixed. */
    public const COUNT = 40;

    public function __construct(private TmdbClient $tmdb) {}

    /**
     * Posters of the sign-in pages.
     *
     * This week's trending movies and TV shows (TMDb), with a poster, movies and TV shows mixed;
     * no account needed. Empty when TMDb could not give them (the apps keep a plain background).
     *
     * @unauthenticated
     */
    public function index(): JsonResponse
    {
        $posters = Cache::get(self::KEY);
        if (! is_array($posters)) {
            $posters = $this->load();
            if ($posters !== []) {
                Cache::put(self::KEY, $posters, self::TTL_SECONDS);
                Cache::put(self::LAST_GOOD_KEY, $posters, now()->addWeek());
            } else {
                $posters = Cache::get(self::LAST_GOOD_KEY, []);
            }
        }

        return response()->json([
            /** @var list<array{type: string, id: int, poster_url: string}> */
            'data' => $posters,
        ], 200, ['Cache-Control' => 'public, max-age=3600']);
    }

    /** @return list<array{type: string, id: int, poster_url: string}> */
    private function load(): array
    {
        $lists = [];
        foreach (['movie', 'tv'] as $type) {
            try {
                $page = $this->tmdb->get("trending/{$type}/week", [], 'lists');
            } catch (Throwable) {
                $page = [];
            }
            $lists[$type] = [];
            foreach (is_array($page['results'] ?? null) ? $page['results'] : [] as $item) {
                $url = is_array($item) ? TmdbFormat::image(TmdbFormat::string($item, 'poster_path'), 'w342') : null;
                if ($url !== null && isset($item['id'])) {
                    $lists[$type][] = ['type' => $type, 'id' => (int) $item['id'], 'poster_url' => $url];
                }
            }
        }

        // One movie, one TV show, and so on.
        $posters = [];
        for ($i = 0; count($posters) < self::COUNT && ($i < count($lists['movie']) || $i < count($lists['tv'])); $i++) {
            foreach (['movie', 'tv'] as $type) {
                if (isset($lists[$type][$i]) && count($posters) < self::COUNT) {
                    $posters[] = $lists[$type][$i];
                }
            }
        }

        return $posters;
    }
}
