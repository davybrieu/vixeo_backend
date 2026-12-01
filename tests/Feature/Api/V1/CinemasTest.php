<?php

use App\Jobs\SyncCinemas;
use App\Models\Cinema;
use App\Models\CinemaArea;
use App\Models\CinemaMovie;
use App\Models\CinemaShowtime;
use App\Models\User;
use App\Services\Cinemas\ApiCinema;
use App\Services\Cinemas\ShowtimeSync;
use App\Services\Cinemas\SyncState;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

// Cinemas and showtimes of API Cinéma (docs/cinemas.md): the 30-minute sync and the endpoints of
// the « Sorties » page of the apps.

beforeEach(function () {
    config([
        'services.api_cinema.key' => 'ac_test',
        'services.api_cinema.base_url' => 'https://api.api-cinema.com/v1',
        'services.api_cinema.country' => 'FR',
        'services.api_cinema.daily_requests' => 100,
        'services.api_cinema.days' => 7,
        'services.api_cinema.timezone' => 'Europe/Paris',
        'services.api_cinema.logo_service' => 'https://favicons.test/s2/favicons',
        'services.geocoding.base_url' => 'https://data.geopf.fr/geocodage',
    ]);
    Http::preventStrayRequests();
    // Monday 30 November 2026, 14:00 in Paris.
    $this->travelTo(CarbonImmutable::parse('2026-11-30 14:00:00', 'Europe/Paris'));
});

function apiCinema(string $id, float $lat, float $lng, array $extra = []): array
{
    return array_replace([
        'id' => $id,
        'slug' => $id,
        'name' => 'Cinéma '.$id,
        'address' => '1 rue du Cinéma',
        'city' => 'Paris',
        'postalCode' => '75011',
        'country' => 'FR',
        'timezone' => 'Europe/Paris',
        'lat' => $lat,
        'lng' => $lng,
        'website' => 'https://www.'.$id.'.fr/',
        'screens' => 8,
        'artEtEssai' => false,
        'active' => true,
        'programmeCheckedAt' => '2026-11-30T10:00:00Z',
    ], $extra);
}

function apiShowtime(string $id, string $cinema, string $movie, string $startsAt, array $extra = []): array
{
    return array_replace([
        'id' => $id,
        'cinemaId' => $cinema,
        'movieId' => $movie,
        'startsAt' => $startsAt,
        'version' => 'VOST',
        'audioLanguage' => 'en',
        'subtitleLanguage' => 'fr',
        'format' => 'IMAX',
        'is3d' => false,
        'room' => 'Salle 1',
        'bookingUrl' => 'https://www.'.$cinema.'.fr/reserver/'.$id,
        'updatedAt' => '2026-11-30T12:00:00Z',
        'removedAt' => null,
        'movie' => [
            'id' => $movie,
            'title' => 'Film '.$movie,
            'originalTitle' => 'Movie '.$movie,
            'year' => 2026,
            'durationMin' => 125,
            'director' => 'Réalisatrice',
            'genres' => ['Drame'],
            'minAge' => 12,
            'posterUrl' => 'https://images.test/'.$movie.'.jpg',
            'allocineId' => '1000'.$movie,
            'tmdbId' => 550,
            'updatedAt' => '2026-11-30T12:00:00Z',
            'titleSource' => 'tmdb',
        ],
        'cinema' => ['id' => $cinema, 'name' => 'Cinéma '.$cinema, 'city' => 'Paris', 'timezone' => 'Europe/Paris'],
    ], $extra);
}

function seedShowtime(string $id, string $cinema, string $movie, string $startsAt, int $walk = 0, array $extra = []): void
{
    CinemaShowtime::query()->create(array_replace([
        'id' => $id,
        'cinema_id' => $cinema,
        'movie_id' => $movie,
        'starts_at' => $startsAt,
        'version' => 'VF',
        'format' => '2D',
        'is_3d' => false,
        'walk' => $walk,
    ], $extra));
}

it('country: copies the cinemas, then the showtimes page by page across runs, and forgets what a full walk no longer sees', function () {
    config(['services.api_cinema.scope' => 'country']);
    // Known from a previous walk, not given any more: cancelled.
    seedShowtime('gone', 'c1', 'm1', '2026-12-02 18:00:00', walk: 0);
    // Further than the walk reads: kept.
    seedShowtime('later', 'c1', 'm1', '2026-12-20 18:00:00', walk: 0);

    Http::fake([
        'api.api-cinema.com/v1/cinemas*' => Http::response([
            'data' => [apiCinema('c1', 48.8606, 2.3790), apiCinema('c2', 48.8700, 2.3500)],
            'meta' => ['limit' => 1000, 'offset' => 0, 'total' => 2],
        ]),
        'api.api-cinema.com/v1/showtimes*' => Http::sequence()
            ->push([
                'data' => [apiShowtime('s1', 'c1', 'm1', '2026-11-30T20:30:00'), apiShowtime('s2', 'c2', 'm2', '2026-12-01T18:00:00')],
                'meta' => ['limit' => 2, 'offset' => 0, 'total' => 3, 'nextCursor' => 'cursor-2', 'syncedAt' => '2026-11-30T13:00:00Z'],
            ])
            ->push([
                'data' => [apiShowtime('s3', 'c1', 'm1', '2026-12-01T21:15:00', ['version' => 'VF', 'format' => '3D', 'is3d' => true])],
                'meta' => ['limit' => 2, 'offset' => 0, 'nextCursor' => null],
            ]),
    ]);

    $sync = app(ShowtimeSync::class);
    $first = $sync->run(2);
    expect($first['requests'])->toBe(2)
        ->and($first['cinemas'])->toBe(2)
        ->and($first['showtimes'])->toBe(2)
        ->and($first['stopped'])->toBe('budget')
        ->and(Cinema::query()->find('c1')->lat)->toBe(48.8606)
        ->and(Cinema::query()->find('c1')->website)->toBe('https://www.c1.fr/')
        ->and(CinemaMovie::query()->find('m1')->tmdb_id)->toBe(550)
        ->and(CinemaMovie::query()->find('m1')->genres)->toBe(['Drame'])
        ->and(CinemaShowtime::query()->find('s1')->starts_at->format('Y-m-d H:i'))->toBe('2026-11-30 20:30')
        ->and(CinemaShowtime::query()->find('s1')->version)->toBe('VOST')
        ->and(CinemaShowtime::query()->find('gone'))->not->toBeNull();

    $second = $sync->run(5);
    expect($second['requests'])->toBe(1)
        ->and($second['completed'])->toBeTrue()
        ->and(CinemaShowtime::query()->find('s3')->format)->toBe('3D')
        ->and(CinemaShowtime::query()->find('s3')->is_3d)->toBeTrue()
        ->and(CinemaShowtime::query()->find('gone'))->toBeNull()
        ->and(CinemaShowtime::query()->find('later'))->not->toBeNull()
        ->and($second['removed'])->toBe(1);

    $state = app(SyncState::class)->get('showtimes');
    expect($state['mode'])->toBe('incremental')
        ->and($state['updated_since'])->toBe('2026-11-30T13:00:00Z');

    $showtimeRequests = Http::recorded(fn (Request $request) => str_contains($request->url(), '/showtimes'))->values();
    expect($showtimeRequests)->toHaveCount(2);
    [$page1] = $showtimeRequests[0];
    [$page2] = $showtimeRequests[1];
    expect($page1->hasHeader('Authorization', 'Bearer ac_test'))->toBeTrue()
        ->and($page1['country'])->toBe('FR')
        // From now (nothing spent on what is over).
        ->and($page1['from'])->toBe('2026-11-30T14:00')
        ->and($page1['to'])->toBe('2026-12-07')
        ->and($page1['include'])->toBe('movie,cinema')
        ->and(isset($page1['cursor']))->toBeFalse()
        ->and($page2['cursor'])->toBe('cursor-2');
});

it('country: applies the changes of an incremental walk, removals included', function () {
    config(['services.api_cinema.scope' => 'country']);
    app(SyncState::class)->put('cinemas', ['offset' => 0, 'completed_at' => now()->toIso8601String()]);
    app(SyncState::class)->put('showtimes', ['mode' => 'incremental', 'walk' => 3, 'updated_since' => '2026-11-30T12:00:00Z']);
    seedShowtime('cancelled', 'c1', 'm1', '2026-12-01 20:00:00', walk: 3);
    seedShowtime('kept', 'c1', 'm1', '2026-12-01 22:00:00', walk: 3);
    seedShowtime('moved', 'c1', 'm1', '2026-12-01 14:00:00', walk: 3);

    Http::fake([
        'api.api-cinema.com/v1/showtimes*' => Http::response([
            'data' => [
                apiShowtime('cancelled', 'c1', 'm1', '2026-12-01T20:00:00', ['removedAt' => '2026-11-30T12:30:00Z']),
                apiShowtime('moved', 'c1', 'm1', '2026-12-01T16:45:00'),
                apiShowtime('new', 'c1', 'm1', '2026-12-02T10:00:00'),
            ],
            'meta' => ['limit' => 1000, 'offset' => 0, 'nextCursor' => null, 'syncedAt' => '2026-11-30T13:00:00Z'],
        ]),
    ]);

    $stats = app(ShowtimeSync::class)->run(10);

    expect($stats['mode'])->toBe('incremental')
        ->and($stats['requests'])->toBe(1)
        ->and($stats['removed'])->toBe(1)
        ->and(CinemaShowtime::query()->find('cancelled'))->toBeNull()
        ->and(CinemaShowtime::query()->find('kept'))->not->toBeNull()
        ->and(CinemaShowtime::query()->find('moved')->starts_at->format('H:i'))->toBe('16:45')
        ->and(CinemaShowtime::query()->find('new'))->not->toBeNull()
        ->and(app(SyncState::class)->get('showtimes')['updated_since'])->toBe('2026-11-30T13:00:00Z');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/showtimes')
        && $request['updated_since'] === '2026-11-30T12:00:00Z'
        && ! isset($request['from']));
});

it('country: goes back to full walks when the plan has no incremental sync', function () {
    config(['services.api_cinema.scope' => 'country']);
    app(SyncState::class)->put('cinemas', ['offset' => 0, 'completed_at' => now()->toIso8601String()]);
    app(SyncState::class)->put('showtimes', ['mode' => 'incremental', 'walk' => 1, 'updated_since' => '2026-11-30T12:00:00Z']);

    Http::fake([
        'api.api-cinema.com/v1/showtimes*' => function (Request $request) {
            return isset($request['updated_since'])
                ? Http::response(['error' => ['code' => 'plan_required', 'message' => 'Pro plan required']], 403)
                : Http::response(['data' => [], 'meta' => ['limit' => 50, 'offset' => 0, 'nextCursor' => null, 'syncedAt' => '2026-11-30T13:00:00Z']]);
        },
    ]);

    $stats = app(ShowtimeSync::class)->run(3);
    $state = app(SyncState::class)->get('showtimes');

    expect($stats['requests'])->toBe(2)
        ->and($stats['mode'])->toBe('full')
        ->and($state['incremental'])->toBeFalse()
        ->and($state['walk'])->toBe(2);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/showtimes') && ($request['from'] ?? null) === '2026-11-30T14:00');
});

it('stops at a 429 and waits for its Retry-After', function () {
    config(['services.api_cinema.scope' => 'country']);
    Http::fake([
        'api.api-cinema.com/v1/*' => Http::response(
            ['error' => ['code' => 'weekly_quota_exceeded', 'message' => 'Weekly quota exceeded']],
            429,
            ['Retry-After' => '7200'],
        ),
    ]);

    $stats = app(ShowtimeSync::class)->run(5);

    expect($stats['requests'])->toBe(1)
        ->and($stats['stopped'])->toBe('api')
        ->and(app(ApiCinema::class)->allowance())->toBe(0);
    Http::assertSentCount(1);
});

it('earns its requests over the week, keeps what a run didn’t use, and reads the reset as seconds', function () {
    $api = app(ApiCinema::class);
    $state = app(SyncState::class);

    // Nothing earned yet: a few to start.
    expect($api->allowance())->toBe(ApiCinema::FIRST_REQUESTS);

    $state->put('budget', [
        'day' => '2026-11-30',
        'used' => 0,
        'weekly_remaining' => 100,
        'weekly_reset' => now()->addDays(7)->toIso8601String(),
        'credit' => 0,
        'credit_at' => now()->toIso8601String(),
    ]);
    expect($api->allowance())->toBe(0);

    // 100 over 7 days: 1.19 in 2 hours.
    $this->travel(2)->hours();
    expect($api->allowance())->toBe(1);

    // Not spent, kept: 8.4 twelve hours later (the day changed in between).
    $this->travel(12)->hours();
    expect($api->allowance())->toBe(8);

    // Never more than what is left this week.
    $state->put('budget', ['weekly_remaining' => 3] + $state->get('budget'));
    expect($api->allowance())->toBe(3);

    // X-Weekly-Quota-Reset: the seconds until Monday 00:00 UTC.
    Http::fake(['api.api-cinema.com/v1/*' => Http::response(['data' => [], 'meta' => []], 200, [
        'X-Weekly-Quota-Remaining' => '42',
        'X-Weekly-Quota-Reset' => '302400',
    ])]);
    $api->get('cinemas', ['limit' => 1]);
    $budget = $state->get('budget');
    expect($budget['weekly_remaining'])->toBe(42)
        ->and(CarbonImmutable::parse($budget['weekly_reset'])->getTimestamp())->toBe(now()->addSeconds(302400)->getTimestamp())
        // A request spends what was earned.
        ->and($budget['credit'])->toBeLessThan(3.0);
});

it('nearby: copies the cinemas and the showtimes around the places looked at, and forgets what a walk no longer sees', function () {
    $area = CinemaArea::query()->create(['lat' => 48.86, 'lng' => 2.38, 'requested_at' => now()]);
    // Not looked at for weeks: not copied any more.
    CinemaArea::query()->create(['lat' => 45.76, 'lng' => 4.84, 'requested_at' => now()->subDays(20)]);
    Cinema::query()->create(['id' => 'lyon', 'name' => 'Lyon', 'lat' => 45.7640, 'lng' => 4.8357]);
    // Known from an older walk, not given any more: cancelled.
    seedShowtime('gone', 'c1', 'm1', '2026-12-02 18:00:00', walk: 0);
    // Elsewhere: not this place's to forget.
    seedShowtime('elsewhere', 'lyon', 'm1', '2026-12-02 18:00:00', walk: 0);

    Http::fake([
        'api.api-cinema.com/v1/cinemas*' => Http::response([
            'data' => [apiCinema('c1', 48.8606, 2.3790)],
            'meta' => ['limit' => 50, 'offset' => 0, 'total' => 1],
        ]),
        'api.api-cinema.com/v1/showtimes*' => Http::sequence()
            ->push([
                'data' => [apiShowtime('s1', 'c1', 'm1', '2026-11-30T20:30:00')],
                'meta' => ['limit' => 50, 'nextCursor' => 'cursor-2', 'syncedAt' => '2026-11-30T13:00:00Z'],
            ])
            ->push([
                'data' => [apiShowtime('s2', 'c1', 'm2', '2026-12-01T21:15:00')],
                'meta' => ['limit' => 50, 'nextCursor' => null],
            ])
            ->push(['data' => [], 'meta' => ['limit' => 50, 'nextCursor' => null]]),
    ]);

    $sync = app(ShowtimeSync::class);
    $stats = $sync->run(10);
    expect($stats['mode'])->toBe('nearby')
        ->and($stats['requests'])->toBe(3)
        ->and($stats['areas'])->toBe(1)
        ->and($stats['completed'])->toBeTrue()
        ->and(Cinema::query()->find('c1')->lat)->toBe(48.8606)
        ->and(CinemaShowtime::query()->find('s2'))->not->toBeNull()
        ->and(CinemaShowtime::query()->find('gone'))->toBeNull()
        ->and(CinemaShowtime::query()->find('elsewhere'))->not->toBeNull()
        ->and($area->fresh()->completed_at)->not->toBeNull()
        ->and($area->fresh()->walk)->toBeNull();

    $showtimes = Http::recorded(fn (Request $request) => str_contains($request->url(), '/showtimes'))->values();
    [$first] = $showtimes[0];
    [$second] = $showtimes[1];
    expect($first['near'])->toBe('48.86,2.38')
        ->and((int) $first['radius_km'])->toBe(10)
        ->and($first['from'])->toBe('2026-11-30T14:00')
        ->and($first['to'])->toBe('2026-12-07')
        ->and($second['cursor'])->toBe('cursor-2');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/cinemas') && $request['near'] === '48.86,2.38');

    // Copied: nothing to do until it is due again.
    expect($sync->run(10)['requests'])->toBe(0);
    $this->travel(13)->hours();
    $again = $sync->run(10);
    // Its cinemas are still fresh: only its showtimes.
    expect($again['requests'])->toBe(1)
        ->and($again['areas'])->toBe(1);
});

it('nearby: a place looked at is recorded, and copied right after the response the first time', function () {
    Bus::fake();
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/v1/cinemas/nearby?lat=48.8531&lng=2.3692')
        ->assertOk()
        ->assertJsonPath('meta.syncing', true)
        ->assertJsonPath('meta.synced_at', null)
        ->assertJsonPath('meta.radius_km', 10);

    $area = CinemaArea::query()->sole();
    expect([$area->lat, $area->lng])->toBe([48.86, 2.36]);
    Bus::assertDispatchedAfterResponse(SyncCinemas::class);

    $area->forceFill(['completed_at' => now()])->save();
    Bus::fake();
    // A street away: the same place.
    $this->getJson('/api/v1/cinemas/nearby?lat=48.8555&lng=2.3650')
        ->assertOk()
        ->assertJsonPath('meta.syncing', false)
        ->assertJsonPath('meta.synced_at', now()->toIso8601String());
    expect(CinemaArea::query()->count())->toBe(1);
    Bus::assertNotDispatchedAfterResponse(SyncCinemas::class);
});

it('cleans the showtimes before today and the films shown nowhere', function () {
    seedShowtime('yesterday', 'c1', 'm1', '2026-11-29 21:00:00');
    seedShowtime('tonight', 'c1', 'm2', '2026-11-30 21:00:00');
    CinemaMovie::query()->create(['id' => 'm1', 'title' => 'Hier']);
    CinemaMovie::query()->create(['id' => 'm2', 'title' => 'Ce soir']);
    CinemaMovie::query()->whereKey('m1')->update(['updated_at' => now()->subDays(10)]);

    $this->artisan('cinemas:sync', ['--requests' => 0])->assertSuccessful();

    expect(CinemaShowtime::query()->pluck('id')->all())->toBe(['tonight'])
        ->and(CinemaMovie::query()->pluck('id')->all())->toBe(['m2']);
});

it('only cleans without a key', function () {
    config(['services.api_cinema.key' => '']);
    seedShowtime('yesterday', 'c1', 'm1', '2026-11-29 21:00:00');

    $this->artisan('cinemas:sync')
        ->expectsOutputToContain('API Cinéma n’est pas configuré')
        ->assertSuccessful();

    expect(CinemaShowtime::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('gives the cinemas near a place with their films and showtimes of the day, the nearest first', function () {
    config(['services.api_cinema.scope' => 'country']);
    Sanctum::actingAs(User::factory()->create());
    // Bastille, Oberkampf (2 km), Saint-Denis (9 km), Lyon (390 km).
    Cinema::query()->create(['id' => 'near', 'name' => 'Près', 'lat' => 48.8630, 'lng' => 2.3700, 'website' => 'https://www.ugc.fr/cinema.html', 'city' => 'Paris']);
    Cinema::query()->create(['id' => 'mid', 'name' => 'Plus loin', 'lat' => 48.9360, 'lng' => 2.3570, 'city' => 'Saint-Denis']);
    Cinema::query()->create(['id' => 'far', 'name' => 'Lyon', 'lat' => 45.7640, 'lng' => 4.8357]);
    Cinema::query()->create(['id' => 'empty', 'name' => 'Rien ce soir', 'lat' => 48.8550, 'lng' => 2.3690]);
    CinemaMovie::query()->create(['id' => 'm1', 'title' => 'Dune', 'tmdb_id' => 438631, 'duration_min' => 166, 'genres' => ['Science-fiction'], 'poster_url' => 'https://images.test/dune.jpg']);
    CinemaMovie::query()->create(['id' => 'm2', 'title' => 'Amélie', 'year' => 2001]);
    seedShowtime('past', 'near', 'm1', '2026-11-30 10:00:00');
    seedShowtime('a1', 'near', 'm2', '2026-11-30 19:00:00', extra: ['version' => 'VF']);
    seedShowtime('a2', 'near', 'm1', '2026-11-30 16:30:00', extra: ['version' => 'VOST', 'format' => 'IMAX', 'audio_language' => 'en', 'subtitle_language' => 'fr']);
    seedShowtime('a3', 'near', 'm1', '2026-11-30 21:00:00', extra: ['version' => 'VO']);
    seedShowtime('b1', 'mid', 'm1', '2026-11-30 20:00:00');
    seedShowtime('c1', 'far', 'm1', '2026-11-30 20:00:00');
    seedShowtime('tomorrow', 'empty', 'm1', '2026-12-01 20:00:00');

    $response = $this->getJson('/api/v1/cinemas/nearby?lat=48.8530&lng=2.3690')
        ->assertOk()
        ->assertJsonPath('meta.total_results', 2)
        ->assertJsonPath('meta.date', '2026-11-30')
        ->assertJsonPath('meta.radius_km', 20)
        ->assertJsonPath('meta.available', true)
        ->assertJsonPath('data.*.id', ['near', 'mid'])
        ->assertJsonPath('data.0.distance_km', 1.1)
        ->assertJsonPath('data.0.logo_url', url('/api/v1/cinema-logos/near'))
        ->assertJsonPath('data.1.logo_url', null)
        // Films in the order of their first showtime; past showtimes of today left out.
        ->assertJsonPath('data.0.movies.*.title', ['Dune', 'Amélie'])
        ->assertJsonPath('data.0.movies.0.tmdb_id', 438631)
        ->assertJsonPath('data.0.movies.0.genres', ['Science-fiction'])
        ->assertJsonPath('data.0.movies.0.showtimes.*.time', ['16:30', '21:00'])
        ->assertJsonPath('data.0.movies.0.showtimes.0.version', 'VOST')
        ->assertJsonPath('data.0.movies.0.showtimes.0.format', 'IMAX')
        ->assertJsonPath('data.0.movies.0.showtimes.0.starts_at', '2026-11-30T16:30:00')
        ->assertJsonPath('data.0.movies.0.showtimes.0.subtitle_language', 'fr')
        ->assertJsonPath('data.0.movies.1.showtimes.0.version', 'VF');

    expect($response->json('data.0.movies.0.showtimes'))->toHaveCount(2);

    // Tomorrow, the whole day.
    $this->getJson('/api/v1/cinemas/nearby?lat=48.8530&lng=2.3690&date=2026-12-01&radius_km=5')
        ->assertOk()
        ->assertJsonPath('data.*.id', ['empty']);
});

it('asks for a place and an account', function () {
    $this->getJson('/api/v1/cinemas/nearby?lat=48.85&lng=2.36')->assertUnauthorized();

    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/v1/cinemas/nearby?lat=120&lng=2.36&radius_km=500')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['lat', 'radius_km']);
});

it('finds towns and addresses with the geocoding, and says when it is unavailable', function () {
    Sanctum::actingAs(User::factory()->create());
    Http::fake([
        'data.geopf.fr/geocodage/search*' => Http::sequence()
            ->push(['type' => 'FeatureCollection', 'features' => [
                [
                    'type' => 'Feature',
                    'geometry' => ['type' => 'Point', 'coordinates' => [2.3522, 48.8566]],
                    'properties' => ['label' => 'Paris', 'city' => 'Paris', 'postcode' => '75001', 'context' => '75, Paris, Île-de-France', 'type' => 'municipality'],
                ],
                ['type' => 'Feature', 'geometry' => null, 'properties' => ['label' => 'Sans point']],
            ]])
            ->push(['message' => 'down'], 503),
    ]);

    $this->getJson('/api/v1/cinemas/places?q=Paris')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.label', 'Paris')
        ->assertJsonPath('data.0.lat', 48.8566)
        ->assertJsonPath('data.0.lng', 2.3522)
        ->assertJsonPath('data.0.type', 'municipality');

    $this->getJson('/api/v1/cinemas/places?q=Lyon 3e')
        ->assertStatus(503)
        ->assertJsonPath('message', 'La recherche d’adresse est indisponible pour le moment.');

    $this->getJson('/api/v1/cinemas/places?q=ab')->assertUnprocessable();
});

it('serves the logo of a cinema, the icon of its website, asked once', function () {
    Storage::fake('local');
    $image = imagecreatetruecolor(64, 64);
    ob_start();
    imagepng($image);
    $png = (string) ob_get_clean();
    $tiny = imagecreatetruecolor(16, 16);
    ob_start();
    imagepng($tiny);
    $globe = (string) ob_get_clean();
    Http::fake([
        'favicons.test/*' => fn (Request $request) => Http::response(
            $request['domain'] === 'www.pathe.fr' ? $png : $globe,
            200,
            ['Content-Type' => 'image/png'],
        ),
    ]);
    Cinema::query()->create(['id' => 'pathe', 'name' => 'Pathé', 'website' => 'https://www.pathe.fr/cinemas/pathe-wepler']);
    Cinema::query()->create(['id' => 'small', 'name' => 'Sans logo', 'website' => 'https://petit-cinema.fr']);
    Cinema::query()->create(['id' => 'none', 'name' => 'Sans site']);

    $this->get('/api/v1/cinema-logos/pathe')->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->get('/api/v1/cinema-logos/pathe')->assertOk();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request['domain'] === 'www.pathe.fr' && (int) $request['sz'] === 128);

    $this->get('/api/v1/cinema-logos/small')->assertNotFound();
    $this->get('/api/v1/cinema-logos/none')->assertNotFound();
    expect(Cinema::query()->find('small')->logo_checked_at)->not->toBeNull()
        ->and(Cinema::query()->find('small')->logo_path)->toBeNull();
});

it('nearby: a place never copied gets every request left at once, a copied one waits for the ones earned', function () {
    app(SyncState::class)->put('budget', [
        'day' => '2026-11-30',
        'used' => 0,
        'weekly_remaining' => 12,
        'weekly_reset' => now()->addDays(6)->toIso8601String(),
        'credit' => 0,
        'credit_at' => now()->toIso8601String(),
    ]);
    $area = CinemaArea::query()->create(['lat' => 48.86, 'lng' => 2.38, 'requested_at' => now()]);
    Http::fake([
        'api.api-cinema.com/v1/cinemas*' => Http::response(['data' => [apiCinema('c1', 48.8606, 2.3790)], 'meta' => ['limit' => 50, 'total' => 1]]),
        'api.api-cinema.com/v1/showtimes*' => Http::sequence()
            ->push(['data' => [apiShowtime('s1', 'c1', 'm1', '2026-11-30T20:30:00')], 'meta' => ['nextCursor' => 'c2']])
            ->push(['data' => [apiShowtime('s2', 'c1', 'm1', '2026-12-01T20:30:00')], 'meta' => ['nextCursor' => 'c3']])
            ->push(['data' => [apiShowtime('s3', 'c1', 'm1', '2026-12-02T20:30:00')], 'meta' => ['nextCursor' => null]])
            ->whenEmpty(Http::response(['data' => [apiShowtime('s3', 'c1', 'm1', '2026-12-02T20:30:00')], 'meta' => ['nextCursor' => null]])),
    ]);

    $stats = app(ShowtimeSync::class)->run();
    expect($stats['requests'])->toBe(4)
        ->and($stats['completed'])->toBeTrue()
        ->and($area->fresh()->completed_at)->not->toBeNull();

    // Copied, due again 13 hours later: only what was earned since (12 × 13 h / 144 h ≈ 1).
    $this->travel(13)->hours();
    expect(app(ShowtimeSync::class)->run()['requests'])->toBe(1);
});

it('--status: the budget, the last error and each place, without any request', function () {
    CinemaArea::query()->create(['lat' => 48.86, 'lng' => 2.38, 'requested_at' => now()]);
    Cinema::query()->create(['id' => 'c1', 'name' => 'Près', 'lat' => 48.8606, 'lng' => 2.3790]);
    seedShowtime('s1', 'c1', 'm1', '2026-11-30 20:30:00');
    Http::fake([
        'api.api-cinema.com/v1/cinemas*' => Http::response(['error' => ['code' => 'invalid_parameter', 'message' => 'near must be lat,lng']], 400),
    ]);

    $this->artisan('cinemas:sync', ['--requests' => 1])
        ->expectsOutputToContain('API Cinéma a refusé ou n’a pas répondu')
        ->assertSuccessful();

    $this->artisan('cinemas:sync', ['--status' => true])
        ->expectsOutputToContain('Requêtes : 1 aujourd’hui')
        ->expectsOutputToContain('Dernière erreur : 30/11 14:00, cinemas → 400 : invalid_parameter : near must be lat,lng')
        ->expectsOutputToContain('1 (11-30 20:30 → 11-30 20:30)')
        ->assertSuccessful();
    Http::assertSentCount(1);
});
