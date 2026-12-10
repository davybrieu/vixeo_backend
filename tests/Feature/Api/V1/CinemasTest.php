<?php

use App\Models\Cinema;
use App\Models\CinemaMovie;
use App\Models\CinemaShowtime;
use App\Models\User;
use App\Services\Cinemas\MesSeancesSync;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

// « Sorties » (docs/cinemas.md): the copy of MesSéances and the endpoints of the apps' page.

beforeEach(function () {
    config([
        'services.messeances.base_url' => 'https://messeances.test/api/v1',
        'services.geocoding.base_url' => 'https://data.geopf.fr/geocodage',
    ]);
    Http::preventStrayRequests();
    // Monday 30 November 2026, 14:00 in Paris.
    $this->travelTo(CarbonImmutable::parse('2026-11-30 14:00:00', 'Europe/Paris'));
});

function seedShowtime(string $id, string $cinema, string $movie, string $startsAt, array $extra = []): void
{
    CinemaShowtime::query()->create(array_replace([
        'id' => $id,
        'cinema_id' => $cinema,
        'movie_id' => $movie,
        'starts_at' => $startsAt,
        'version' => 'VF',
        'format' => '2D',
        'is_3d' => false,
        'walk' => 0,
    ], $extra));
}

/** A showtime of `/timeline` (UTC). */
function mesSeancesShowtime(string $id, string $startsAt, string $movie = 'film-42', array $extra = []): array
{
    return array_replace([
        'provider' => 'ugc',
        'id' => $id,
        'start_time' => $startsAt,
        'language' => 'VOSTFR',
        'format' => 'IMAX',
        'room' => 'Salle 1',
        'booking_url' => 'https://achat.cinema-semaphore.fr/'.$id,
        'poster_url' => 'https://images.test/poster.jpg',
        'movie' => ['slug' => $movie, 'title' => 'Film de test', 'original_title' => 'Test Movie', 'runtime_minutes' => 120, 'updated_at' => '2026-11-29T10:00:00Z'],
    ], $extra);
}

/** Fakes MesSéances: the theaters, the films, and a timeline per day (a status code: a failure). */
function fakeMesSeances(array $timelines, array $theater = []): void
{
    Http::fake(function (Request $request) use ($timelines, $theater) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return match ($path) {
            '/api/v1/theaters' => Http::response([array_replace([
                'id' => 'ugc-1', 'slug' => 'ugc-1', 'name' => 'UGC Test', 'address' => '1 rue du Cinéma',
                'city' => 'Paris', 'postal_code' => '75001', 'latitude' => 48.8566, 'longitude' => 2.3522,
            ], $theater)]),
            '/api/v1/movies' => Http::response([
                'items' => [['slug' => 'film-42', 'tmdb_id' => 42, 'release_date' => '2026-11-01', 'french_release_date' => '2026-11-25', 'genres' => ['Comédie', 'Drame']]],
                'page' => 1, 'page_size' => 100, 'total' => 1,
            ]),
            '/api/v1/timeline' => is_int($day = $timelines[$query['date']] ?? [])
                ? Http::response(['error' => ['code' => 'down']], $day)
                : Http::response(['date' => $query['date'], 'theaters' => [['id' => 'ugc-1', 'showtimes' => $day]]]),
        };
    });
}

it('copies the theaters, films and showtimes of MesSéances in Paris time, and removes the cancelled ones', function () {
    seedShowtime('cancelled', 'ugc-1', 'film-42', '2026-11-30 22:00:00');
    seedShowtime('kept', 'ugc-1', 'film-42', '2026-12-01 18:00:00');
    seedShowtime('past', 'ugc-1', 'film-42', '2026-11-30 10:00:00');
    fakeMesSeances([
        '2026-11-30' => [mesSeancesShowtime('s1', '2026-11-30T19:30:00Z')],
        // A day that failed keeps what it had.
        '2026-12-01' => 503,
    ]);

    $stats = app(MesSeancesSync::class)->run(2);

    expect($stats)->toMatchArray(['theaters' => 1, 'movies' => 1, 'showtimes' => 1, 'days' => 1, 'errors' => 1, 'busy' => false]);
    $this->assertDatabaseHas('cinemas', ['id' => 'ugc-1', 'name' => 'UGC Test', 'website' => 'https://cinema-semaphore.fr']);
    $movie = CinemaMovie::query()->findOrFail('film-42');
    expect([$movie->tmdb_id, $movie->year, $movie->genres, $movie->duration_min])->toBe([42, 2026, ['Comédie', 'Drame'], 120]);
    $this->assertDatabaseHas('cinema_showtimes', [
        'id' => hash('sha256', 'ugc:s1'), 'starts_at' => '2026-11-30 20:30:00', 'version' => 'VOSTFR', 'format' => 'IMAX',
    ]);
    expect(CinemaShowtime::query()->pluck('id')->sort()->values()->all())->toBe(collect([hash('sha256', 'ugc:s1'), 'kept'])->sort()->values()->all());

    // One film catalogue for the whole window, one timeline per day.
    Http::assertSentCount(4);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/movies')
        && $request['date'] === '2026-11-30' && $request['date_to'] === '2026-12-01' && $request['facets'] === 'none');
});

it('asks no timeline for a day none of the batch has showtimes on, and never runs twice at once', function () {
    fakeMesSeances(['2026-11-30' => [mesSeancesShowtime('s1', '2026-11-30T19:30:00Z')]], ['available_dates' => ['2026-11-30']]);

    expect(app(MesSeancesSync::class)->run(3)['days'])->toBe(1);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/timeline') && $request['date'] !== '2026-11-30');

    $lock = cache()->lock('cinemas:messeances:sync', 60);
    $lock->get();
    expect(app(MesSeancesSync::class)->run(1)['busy'])->toBeTrue();
    $lock->release();
});

it('gives the cinemas near a place with their films and showtimes of the day, the nearest first', function () {
    Sanctum::actingAs(User::factory()->create());
    // Bastille, Oberkampf (1 km), Saint-Denis (9 km), Lyon (390 km).
    Cinema::query()->create(['id' => 'near', 'name' => 'Près', 'lat' => 48.8630, 'lng' => 2.3700, 'website' => 'https://www.ugc.fr', 'city' => 'Paris']);
    Cinema::query()->create(['id' => 'mid', 'name' => 'Plus loin', 'lat' => 48.9360, 'lng' => 2.3570, 'city' => 'Saint-Denis']);
    Cinema::query()->create(['id' => 'far', 'name' => 'Lyon', 'lat' => 45.7640, 'lng' => 4.8357]);
    Cinema::query()->create(['id' => 'empty', 'name' => 'Rien ce soir', 'lat' => 48.8550, 'lng' => 2.3690]);
    CinemaMovie::query()->create(['id' => 'm1', 'title' => 'Dune', 'tmdb_id' => 438631, 'duration_min' => 166, 'genres' => ['Science-fiction']]);
    CinemaMovie::query()->create(['id' => 'm2', 'title' => 'Amélie', 'year' => 2001, 'genres' => ['Comédie']]);
    seedShowtime('past', 'near', 'm1', '2026-11-30 10:00:00');
    seedShowtime('a1', 'near', 'm2', '2026-11-30 19:00:00');
    seedShowtime('a2', 'near', 'm1', '2026-11-30 16:30:00', ['version' => 'VOSTFR', 'format' => 'IMAX']);
    seedShowtime('a3', 'near', 'm1', '2026-11-30 21:00:00', ['version' => 'VO']);
    seedShowtime('b1', 'mid', 'm1', '2026-11-30 20:00:00');
    seedShowtime('c1', 'far', 'm1', '2026-11-30 20:00:00');
    seedShowtime('tomorrow', 'empty', 'm1', '2026-12-01 20:00:00');

    $response = $this->getJson('/api/v1/cinemas/nearby?lat=48.8530&lng=2.3690')
        ->assertOk()
        ->assertJsonPath('meta.total_results', 2)
        ->assertJsonPath('meta.date', '2026-11-30')
        ->assertJsonPath('meta.radius_km', 20)
        ->assertJsonPath('meta.available', true)
        ->assertJsonPath('meta.genres', ['Comédie', 'Science-fiction'])
        ->assertJsonPath('data.*.id', ['near', 'mid'])
        ->assertJsonPath('data.0.distance_km', 1.1)
        ->assertJsonPath('data.0.logo_url', 'https://www.google.com/s2/favicons?domain=ugc.fr&sz=128')
        ->assertJsonPath('data.1.logo_url', null)
        // Films in the order of their first showtime; past showtimes of today left out.
        ->assertJsonPath('data.0.movies.*.title', ['Dune', 'Amélie'])
        ->assertJsonPath('data.0.movies.0.showtimes.*.time', ['16:30', '21:00'])
        ->assertJsonPath('data.0.movies.0.showtimes.0.version', 'VOSTFR')
        ->assertJsonPath('data.0.movies.0.showtimes.0.starts_at', '2026-11-30T16:30:00');
    expect(CarbonImmutable::parse($response->json('meta.synced_at'))->isToday())->toBeTrue();

    // A genre: its films only, and the cinemas that show one; the genres stay all of them.
    $this->getJson('/api/v1/cinemas/nearby?lat=48.8530&lng=2.3690&genre=Comédie')
        ->assertOk()
        ->assertJsonPath('meta.total_results', 1)
        ->assertJsonPath('meta.genres', ['Comédie', 'Science-fiction'])
        ->assertJsonPath('data.*.id', ['near'])
        ->assertJsonPath('data.0.movies.*.title', ['Amélie']);

    // Some cinemas.
    $this->getJson('/api/v1/cinemas/nearby?lat=48.8530&lng=2.3690&cinemas=mid,far')
        ->assertOk()
        ->assertJsonPath('data.*.id', ['mid']);

    // Tomorrow, the whole day.
    $this->getJson('/api/v1/cinemas/nearby?lat=48.8530&lng=2.3690&date=2026-12-01&radius_km=5&page=2')
        ->assertOk()
        ->assertJsonPath('meta.genres', null);
    $this->getJson('/api/v1/cinemas/nearby?lat=48.8530&lng=2.3690&date=2026-12-01&radius_km=5')
        ->assertOk()
        ->assertJsonPath('data.*.id', ['empty']);
});

it('gives one film near a place, and the films shown nearby for the home row', function () {
    Sanctum::actingAs(User::factory()->create());
    Cinema::query()->create(['id' => 'near', 'name' => 'Près', 'lat' => 48.8630, 'lng' => 2.3700]);
    Cinema::query()->create(['id' => 'mid', 'name' => 'Plus loin', 'lat' => 48.9360, 'lng' => 2.3570]);
    Cinema::query()->create(['id' => 'other', 'name' => 'Autre', 'lat' => 48.8560, 'lng' => 2.3600]);
    Cinema::query()->create(['id' => 'far', 'name' => 'Lyon', 'lat' => 45.7640, 'lng' => 4.8357]);
    CinemaMovie::query()->create(['id' => 'm1', 'title' => 'Dune', 'tmdb_id' => 438631]);
    CinemaMovie::query()->create(['id' => 'm2', 'title' => 'Amélie', 'tmdb_id' => 194]);
    CinemaMovie::query()->create(['id' => 'm3', 'title' => 'Inconnu']);
    seedShowtime('a1', 'near', 'm1', '2026-11-30 16:30:00');
    seedShowtime('a2', 'near', 'm2', '2026-11-30 19:00:00');
    seedShowtime('a3', 'near', 'm1', '2026-11-30 21:00:00');
    seedShowtime('b1', 'mid', 'm1', '2026-11-30 20:00:00');
    seedShowtime('c1', 'other', 'm2', '2026-11-30 18:00:00');
    seedShowtime('c2', 'other', 'm3', '2026-11-30 18:00:00');
    seedShowtime('d1', 'far', 'm2', '2026-11-30 20:00:00');
    seedShowtime('past', 'mid', 'm2', '2026-11-30 10:00:00');
    // Later this week: counted; next week: not.
    seedShowtime('later', 'mid', 'm1', '2026-12-03 20:00:00');
    CinemaMovie::query()->create(['id' => 'm4', 'title' => 'Vendredi', 'tmdb_id' => 777]);
    seedShowtime('friday', 'other', 'm4', '2026-12-04 20:00:00');
    seedShowtime('next-week', 'other', 'm3', '2026-12-08 20:00:00');

    // Dune only: the cinemas that show it, with its showtimes only.
    $this->getJson('/api/v1/cinemas/nearby?lat=48.8530&lng=2.3690&tmdb_id=438631')
        ->assertOk()
        ->assertJsonPath('meta.total_results', 2)
        ->assertJsonPath('data.*.id', ['near', 'mid'])
        ->assertJsonPath('data.0.movies.*.title', ['Dune'])
        ->assertJsonPath('data.0.movies.0.showtimes.*.time', ['16:30', '21:00'])
        // The days it is shown nearby this week, whatever the day asked.
        ->assertJsonPath('meta.dates', ['2026-11-30', '2026-12-03']);
    $this->getJson('/api/v1/cinemas/nearby?lat=48.8530&lng=2.3690')
        ->assertJsonPath('meta.dates', null);
    $this->getJson('/api/v1/cinemas/nearby?lat=48.8530&lng=2.3690&tmdb_id=1')
        ->assertOk()
        ->assertJsonPath('meta.total_results', 0);

    // The home row: the films of the week the catalog knows, the most cinemas first, then the most
    // showtimes.
    $this->getJson('/api/v1/cinemas/nearby/movies?lat=48.8530&lng=2.3690')
        ->assertOk()
        ->assertJsonPath('meta.radius_km', 20)
        ->assertJsonPath('data.*.tmdb_id', [438631, 194, 777])
        ->assertJsonPath('data.0.cinemas_count', 2)
        ->assertJsonPath('data.0.showtimes_count', 4)
        ->assertJsonPath('data.0.next_showtime', '2026-11-30T16:30')
        ->assertJsonPath('data.1.cinemas_count', 2);
    $this->getJson('/api/v1/cinemas/nearby/movies?lat=10&lng=10')
        ->assertOk()
        ->assertJsonPath('data', []);
});

it('asks for a place and an account', function () {
    $this->getJson('/api/v1/cinemas/nearby?lat=48.85&lng=2.36')->assertUnauthorized();

    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/v1/cinemas/nearby?lat=120&lng=2.36&radius_km=500&cinemas=a;b')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['lat', 'radius_km', 'cinemas']);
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
        ->assertJsonPath('data.0.lat', 48.8566);

    $this->getJson('/api/v1/cinemas/places?q=Lyon 3e')
        ->assertStatus(503)
        ->assertJsonPath('message', 'La recherche d’adresse est indisponible pour le moment.');
});
