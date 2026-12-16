<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ResolvesSocialProfiles;
use App\Http\Controllers\Controller;
use App\Models\Profile;
use App\Services\Social\Diary;
use App\Services\Social\ProfileStatistics;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Viewings (the history of what a profile watched, behind its « Activité ») and the « Statistiques »
 * of a profile (docs/social.md; no « Bilan de l'année » any more, developer's request, 07/12/2026). The app no longer shows a « Journal » (developer's request,
 * 23/11/2026).
 *
 * @tags Social
 */
class DiaryController extends Controller
{
    use ResolvesSocialProfiles;

    public function __construct(private Diary $diary) {}

    /**
     * A member's « Statistiques » and « personnalité » of viewer.
     *
     * Ever, this week, this month, this year (`period`) or one past `year`; films, shows or both
     * (`type`): figures, the period day by day or month by month (`timeline`), genres, days of the
     * week, hours, decades, spread of the ratings, top shows, best rated, and the viewer these
     * figures draw (`styles` over every type of the period; `personality`, null below 5 entries).
     */
    public function statistics(Request $request, string $username, ProfileStatistics $statistics): JsonResponse
    {
        $member = $this->visibleMember($request, $username);
        $validated = $request->validate([
            /** A past year (`2025`): its 12 months. */
            'year' => ['nullable', 'integer', 'min:1990', 'max:'.now()->year],
            /** This week (from Monday), this month, this year or ever (default). */
            'period' => ['nullable', 'string', Rule::in(ProfileStatistics::PERIODS)],
            /** Only films or only shows (default: both). */
            'type' => ['nullable', 'string', Rule::in(ProfileStatistics::TYPES)],
        ]);

        return response()->json(['data' => $statistics->for(
            $member,
            isset($validated['year']) ? (int) $validated['year'] : null,
            $validated['period'] ?? null,
            $validated['type'] ?? null,
        )]);
    }

    /**
     * Log a viewing.
     *
     * An episode watched to the end, another viewing (« Revu ») or a past one: `item`
     * (`movie:550`, `tv:1399`), maybe `season_number` and `episode_number`, `watched_at` (now by
     * default). `rewatch` when it was already watched. It goes to the profile's « Activité » and to
     * the feed.
     */
    public function store(Request $request, Profile $profile): JsonResponse
    {
        Gate::authorize('update', $profile);
        $validated = $request->validate([
            'item' => ['required', 'string', 'regex:/^(movie|tv):\d{1,9}$/'],
            'season_number' => ['nullable', 'integer', 'min:0', 'max:500', 'required_with:episode_number'],
            'episode_number' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'episode_name' => ['nullable', 'string', 'max:255'],
            'watched_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);
        $at = isset($validated['watched_at']) ? CarbonImmutable::parse($validated['watched_at']) : null;
        $entry = $this->diary->log(
            $profile,
            (string) $validated['item'],
            isset($validated['episode_number']) ? (int) $validated['season_number'] : null,
            isset($validated['episode_number']) ? (int) $validated['episode_number'] : null,
            $at,
            $validated['episode_name'] ?? null,
        );

        return response()->json(['data' => $this->diary->cards($profile, collect([$entry]))[0]], 201);
    }
}
