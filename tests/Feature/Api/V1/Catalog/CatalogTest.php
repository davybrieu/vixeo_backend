<?php

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\V1\Catalog\TmdbFixtures as Tmdb;

beforeEach(function () {
    config([
        'services.tmdb.token' => 'test-token',
        'services.tmdb.api_key' => null,
        'services.tmdb.base_url' => 'https://api.themoviedb.org/3',
    ]);
    Http::preventStrayRequests();
    Sanctum::actingAs(User::factory()->create());
});

it('builds the mixed home with featured items and French row titles', function () {
    Http::fake([
        'api.themoviedb.org/3/trending/all/week*' => Http::response(Tmdb::page([
            Tmdb::movie(1, ['media_type' => 'movie']),
            Tmdb::show(2, ['media_type' => 'tv']),
            Tmdb::movie(3, ['media_type' => 'movie', 'backdrop_path' => null]),
            ['id' => 4, 'media_type' => 'person', 'name' => 'Someone'],
        ])),
        'api.themoviedb.org/3/trending/movie/week*' => Http::response(Tmdb::page([Tmdb::movie(10)])),
        'api.themoviedb.org/3/trending/tv/week*' => Http::response(Tmdb::page([Tmdb::show(20)])),
        'api.themoviedb.org/3/movie/popular*' => Http::response(Tmdb::page([Tmdb::movie(11)])),
        'api.themoviedb.org/3/tv/popular*' => Http::response(Tmdb::page([Tmdb::show(21)])),
        'api.themoviedb.org/3/movie/now_playing*' => Http::response(Tmdb::page([])),
        'api.themoviedb.org/3/movie/top_rated*' => Http::response(Tmdb::page([Tmdb::movie(12)])),
        'api.themoviedb.org/3/tv/top_rated*' => Http::response(Tmdb::page([Tmdb::show(22)])),
        // The other rows (trends of the day, platforms…) have their own test: none here.
        'api.themoviedb.org/3/trending/*/day*' => Http::response(Tmdb::page([])),
        'api.themoviedb.org/3/discover/*' => Http::response(Tmdb::page([])),
    ]);

    $response = $this->getJson('/api/v1/catalog/home')->assertOk();

    // Only movies/TV shows with a backdrop are featured.
    expect($response->json('featured.*.id'))->toBe([1, 2])
        ->and($response->json('featured.1.type'))->toBe('tv')
        ->and($response->json('featured.1.title'))->toBe('Game of Thrones');

    // Empty rows are dropped.
    expect($response->json('sections.*.key'))->toBe([
        'movie_trending', 'tv_trending', 'movie_popular', 'tv_popular', 'movie_top_rated', 'tv_top_rated',
    ])->and($response->json('sections.0.title'))->toBe('Films tendance')
        ->and($response->json('sections.1.title'))->toBe('Séries tendance')
        ->and($response->json('sections.1.list'))->toBe('trending')
        ->and($response->json('sections.1.type'))->toBe('tv')
        // Titles of the whole row, written next to its « Voir tout ».
        ->and($response->json('sections.0.total'))->toBe((int) Tmdb::page([Tmdb::movie(10)])['total_results']);

    $item = $response->json('sections.0.items.0');
    expect($item)->toMatchArray([
        'id' => 10,
        'type' => 'movie',
        'title' => 'Fight Club',
        'date' => '1999-10-15',
        'year' => 1999,
        'vote_average' => 8.4,
        'genre_ids' => [18, 53],
        'poster_path' => '/poster.jpg',
        'poster_url' => 'https://image.tmdb.org/t/p/w342/poster.jpg',
        'backdrop_url' => 'https://image.tmdb.org/t/p/w1280/backdrop.jpg',
    ]);

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer test-token')
        && $request['language'] === 'fr-FR'
        && ! isset($request['api_key']));
});

it('caches TMDb responses', function () {
    Http::fake(['api.themoviedb.org/3/movie/550*' => Http::response(Tmdb::movieDetails())]);

    $this->getJson('/api/v1/catalog/movie/550')->assertOk();
    $this->getJson('/api/v1/catalog/movie/550')->assertOk();

    Http::assertSentCount(1);
});

it('builds a movies-only home', function () {
    Http::fake(['api.themoviedb.org/3/*' => Http::response(Tmdb::page([Tmdb::movie(1)]))]);

    $response = $this->getJson('/api/v1/catalog/home?type=movie')->assertOk();

    expect($response->json('sections.*.list'))->toBe(['trending', 'popular', 'top_rated', 'now_playing', 'upcoming'])
        ->and($response->json('sections.3.title'))->toBe('Actuellement au cinéma');
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/tv/'));
});

it('validates the home type', function () {
    $this->getJson('/api/v1/catalog/home?type=radio')
        ->assertUnprocessable()
        ->assertJsonPath('errors.type.0', 'La valeur sélectionnée pour type n\'est pas valide.');
});

it('returns a movie page', function () {
    Http::fake(['api.themoviedb.org/3/movie/550*' => Http::response(Tmdb::movieDetails())]);

    $movie = $this->getJson('/api/v1/catalog/movie/550')->assertOk()->json('data');

    expect($movie)->toMatchArray([
        'id' => 550,
        'type' => 'movie',
        'title' => 'Fight Club',
        'year' => 1999,
        'runtime' => 139,
        'tagline' => 'Mischief. Mayhem. Soap.',
        'imdb_id' => 'tt0137523',
        // French certification wins over the American one.
        'certification' => '16',
        'age_rating' => 16,
        'poster_url' => 'https://image.tmdb.org/t/p/w500/poster.jpg',
    ])->and($movie['genres'])->toBe([['id' => 18, 'name' => 'Drame']])
        ->and($movie['directors'])->toBe([['id' => 7467, 'name' => 'David Fincher', 'profile_path' => '/fincher.jpg', 'profile_url' => 'https://image.tmdb.org/t/p/w185/fincher.jpg']])
        ->and($movie['cast'][1])->toBe(['id' => 287, 'name' => 'Brad Pitt', 'character' => 'Tyler Durden', 'profile_path' => null, 'profile_url' => null])
        // French trailer first, trailers before teasers, YouTube only.
        ->and($movie['trailer'])->toBe([
            'name' => 'Bande-annonce VF', 'site' => 'YouTube', 'key' => 'fr-trailer',
            'url' => 'https://www.youtube.com/watch?v=fr-trailer', 'language' => 'fr',
            'type' => 'Trailer', 'thumbnail_url' => 'https://i.ytimg.com/vi/fr-trailer/hqdefault.jpg',
            'published_at' => null,
        ])
        // « Bandes-annonces »: every trailer and teaser on YouTube, French first, trailers first.
        ->and(array_column($movie['trailers'], 'key'))->toBe(['fr-trailer', 'fr-teaser', 'en-trailer'])
        ->and($movie['trailers'][1]['type'])->toBe('Teaser')
        // No recommendations: similar titles are used instead.
        ->and($movie['recommended'][0]['title'])->toBe('Seven')
        // Counts of the « Voir tout » rows, and the link « Partager » sends.
        ->and($movie['cast_count'])->toBe(count(Tmdb::movieDetails()['credits']['cast']))
        ->and($movie['crew_count'])->toBeGreaterThan(0)
        ->and($movie['recommended_count'])->toBeGreaterThanOrEqual(count($movie['recommended']))
        ->and($movie['share_url'])->toBe(config('vixeo.app_url').'/title/movie/550');

    Http::assertSent(fn (Request $request) => str_contains($request['append_to_response'], 'release_dates'));
});

it('returns a TV show page', function () {
    Http::fake(['api.themoviedb.org/3/tv/1399*' => Http::response(Tmdb::showDetails())]);

    $show = $this->getJson('/api/v1/catalog/tv/1399')->assertOk()->json('data');

    expect($show)->toMatchArray([
        'id' => 1399,
        'type' => 'tv',
        'title' => 'Game of Thrones',
        'number_of_seasons' => 8,
        'episode_runtime' => 60,
        'status' => 'Ended',
        'imdb_id' => 'tt0944947',
        'tvdb_id' => 121361,
        // No French rating: American TV-MA → 17.
        'certification' => 'TV-MA',
        'age_rating' => 17,
        'trailer' => null,
        'trailers' => [],
        'next_episode' => null,
    ])->and($show['cast'][0]['character'])->toBe('Tyrion Lannister')
        ->and($show['creators'][0]['name'])->toBe('David Benioff')
        ->and($show['seasons'][1])->toMatchArray(['season_number' => 1, 'episode_count' => 10, 'poster_url' => 'https://image.tmdb.org/t/p/w342/s1.jpg'])
        ->and($show['recommended'][0])->toMatchArray(['type' => 'tv', 'title' => 'The Walking Dead'])
        // « Terminée · 2011 – 2019 » in the apps.
        ->and($show['last_air_date'])->not->toBeNull()
        ->and($show['cast_count'])->toBe(count(Tmdb::showDetails()['aggregate_credits']['cast']))
        ->and($show['share_url'])->toBe(config('vixeo.app_url').'/title/tv/1399');
});

it('returns a season with its episodes', function () {
    Http::fake(['api.themoviedb.org/3/tv/1399/season/1*' => Http::response([
        'id' => 3624, 'season_number' => 1, 'name' => 'Saison 1', 'overview' => '', 'air_date' => '2011-04-17', 'poster_path' => '/s1.jpg',
        'episodes' => [
            ['id' => 63056, 'season_number' => 1, 'episode_number' => 1, 'name' => "L'hiver vient", 'overview' => 'Eddard Stark…', 'air_date' => '2011-04-17', 'runtime' => 62, 'still_path' => '/e1.jpg', 'vote_average' => 7.9],
        ],
    ])]);

    $this->getJson('/api/v1/catalog/tv/1399/season/1')
        ->assertOk()
        ->assertJsonPath('data.show_id', 1399)
        ->assertJsonPath('data.overview', null)
        ->assertJsonPath('data.episodes.0.name', "L'hiver vient")
        ->assertJsonPath('data.episodes.0.runtime', 62)
        ->assertJsonPath('data.episodes.0.still_url', 'https://image.tmdb.org/t/p/w300/e1.jpg');
});

it('returns a person with separate deduplicated movie and TV lists', function () {
    Http::fake(['api.themoviedb.org/3/person/287*' => Http::response([
        'id' => 287, 'name' => 'Brad Pitt', 'biography' => '', 'birthday' => '1963-12-18', 'deathday' => null,
        'place_of_birth' => 'Shawnee, Oklahoma, USA', 'known_for_department' => 'Acting', 'profile_path' => '/pitt.jpg',
        'combined_credits' => ['cast' => [
            Tmdb::movie(550, ['media_type' => 'movie', 'vote_count' => 30000]),
            Tmdb::movie(550, ['media_type' => 'movie', 'vote_count' => 30000, 'character' => 'Second role']),
            Tmdb::movie(1, ['media_type' => 'movie', 'title' => 'F1', 'release_date' => '2025-06-25', 'vote_count' => 2000]),
            Tmdb::show(2, ['media_type' => 'tv', 'name' => 'Friends', 'first_air_date' => '1994-09-22', 'vote_count' => 9000]),
        ]],
    ])]);

    $person = $this->getJson('/api/v1/catalog/person/287')->assertOk()->json('data');

    expect($person['name'])->toBe('Brad Pitt')
        ->and($person['biography'])->toBeNull()
        ->and($person['profile_url'])->toBe('https://image.tmdb.org/t/p/h632/pitt.jpg')
        ->and(array_column($person['movies'], 'title'))->toBe(['Fight Club', 'F1'])
        ->and(array_column($person['shows'], 'title'))->toBe(['Friends'])
        ->and($person['movies_count'])->toBe(2)
        ->and($person['shows_count'])->toBe(1);
});

it('lists every person of a title for « Voir tout »: crew first, then the whole cast', function () {
    $details = Tmdb::movieDetails();
    $details['credits']['cast'] = array_map(
        fn (int $i) => ['id' => 1000 + $i, 'name' => "Actor {$i}", 'character' => "Role {$i}", 'profile_path' => null],
        range(1, 25),
    );
    Http::fake([
        'api.themoviedb.org/3/movie/550*' => Http::response($details),
        'api.themoviedb.org/3/tv/1399*' => Http::response(Tmdb::showDetails()),
    ]);

    // The title page keeps 20 cast members; the credits give them all, 20 a page, the crew first.
    expect($this->getJson('/api/v1/catalog/movie/550')->json('data.cast'))->toHaveCount(20);
    $credits = $this->getJson('/api/v1/catalog/movie/550/credits')
        ->assertOk()
        ->assertJsonPath('meta', ['page' => 1, 'total_pages' => 2, 'total_results' => 25])
        ->json('data');
    expect(array_column($credits['crew'], 'name'))->toBe(['David Fincher'])
        ->and($credits['cast'])->toHaveCount(20)
        ->and($credits['cast'][0])->toMatchArray(['name' => 'Actor 1', 'character' => 'Role 1']);
    $next = $this->getJson('/api/v1/catalog/movie/550/credits?page=2')->assertOk()->assertJsonPath('meta.page', 2)->json('data');
    expect($next['crew'])->toBe([])
        ->and($next['cast'])->toHaveCount(5)
        ->and($next['cast'][4])->toMatchArray(['name' => 'Actor 25', 'character' => 'Role 25']);
    $this->getJson('/api/v1/catalog/movie/550/credits?page=0')->assertUnprocessable();

    $show = $this->getJson('/api/v1/catalog/tv/1399/credits')->assertOk()->json('data');
    expect(array_column($show['crew'], 'name'))->toBe(['David Benioff'])
        ->and($show['cast'][0])->toMatchArray(['name' => 'Peter Dinklage', 'character' => 'Tyrion Lannister']);

    $this->getJson('/api/v1/catalog/person/550/recommendations')->assertNotFound();
});

it('gives « Équipe technique » apart: everyone but the actors, once each, their jobs in French', function () {
    $movie = Tmdb::movieDetails();
    $movie['credits']['crew'] = [
        ['id' => 1, 'name' => 'Lili', 'job' => 'Original Music Composer', 'department' => 'Sound', 'profile_path' => null],
        ['id' => 2, 'name' => 'David Fincher', 'job' => 'Director', 'department' => 'Directing', 'profile_path' => '/fincher.jpg'],
        ['id' => 3, 'name' => 'Jim', 'job' => 'Screenplay', 'department' => 'Writing', 'profile_path' => null],
        ['id' => 2, 'name' => 'David Fincher', 'job' => 'Screenplay', 'department' => 'Writing', 'profile_path' => '/fincher.jpg'],
        ['id' => 4, 'name' => 'Ana', 'job' => 'Boom Operator', 'department' => 'Sound', 'profile_path' => null],
        ['id' => 5, 'name' => 'Zed', 'job' => 'Weird Job', 'department' => null, 'profile_path' => null],
    ];
    $show = Tmdb::showDetails();
    $show['aggregate_credits']['crew'] = [
        ['id' => 7, 'name' => 'Ramin', 'department' => 'Sound', 'jobs' => [['job' => 'Original Music Composer', 'episode_count' => 73]], 'profile_path' => null],
        ['id' => 8, 'name' => 'Alan', 'department' => 'Directing', 'jobs' => [['job' => 'Director', 'episode_count' => 6]], 'profile_path' => null],
        ['id' => 9, 'name' => 'Miguel', 'department' => 'Directing', 'jobs' => [['job' => 'Director', 'episode_count' => 9]], 'profile_path' => null],
    ];
    Http::fake([
        'api.themoviedb.org/3/movie/550*' => Http::response($movie),
        'api.themoviedb.org/3/tv/1399*' => Http::response($show),
    ]);

    $crew = $this->getJson('/api/v1/catalog/movie/550')->assertOk()->json('data.crew');
    expect(array_column($crew, 'name'))->toBe(['David Fincher', 'Jim', 'Lili', 'Ana', 'Zed'])
        ->and($crew[0])->toMatchArray(['job' => 'Réalisation, Scénario', 'jobs' => ['Réalisation', 'Scénario'], 'profile_url' => 'https://image.tmdb.org/t/p/w185/fincher.jpg'])
        ->and(array_column($crew, 'job'))->toBe(['Réalisation, Scénario', 'Scénario', 'Musique', 'Son', 'Weird Job']);
    // The old fields stay for the apps of before.
    $this->getJson('/api/v1/catalog/movie/550')->assertJsonPath('data.directors.0.name', 'David Fincher');

    // « Voir tout »: 20 a page.
    $this->getJson('/api/v1/catalog/movie/550/credits?group=crew')->assertOk()
        ->assertJsonPath('meta', ['page' => 1, 'total_pages' => 1, 'total_results' => 5])
        ->assertJsonPath('data.cast', [])
        ->assertJsonPath('data.crew.1.name', 'Jim');
    $this->getJson('/api/v1/catalog/movie/550/credits?group=writers')->assertUnprocessable();

    // A TV show: its creators first, then by job, the most episodes first.
    expect(array_column($this->getJson('/api/v1/catalog/tv/1399')->json('data.crew'), 'name'))
        ->toBe(['David Benioff', 'Miguel', 'Alan', 'Ramin']);
    $this->getJson('/api/v1/catalog/tv/1399/credits?group=crew')->assertJsonPath('data.crew.0.job', 'Création');
});

it('pages the recommendations of a title, or its similar titles without any', function () {
    Http::fake([
        'api.themoviedb.org/3/movie/550/recommendations*' => Http::response(Tmdb::page([], 0)),
        'api.themoviedb.org/3/movie/550/similar*' => Http::response(Tmdb::page([Tmdb::movie(807, ['title' => 'Seven'])], 3, 2)),
        'api.themoviedb.org/3/movie/550*' => Http::response(Tmdb::movieDetails()),
        'api.themoviedb.org/3/tv/1399/recommendations*' => Http::response(Tmdb::page([Tmdb::show(1402, ['name' => 'The Walking Dead'])], 2)),
        'api.themoviedb.org/3/tv/1399*' => Http::response(Tmdb::showDetails()),
    ]);

    $this->getJson('/api/v1/catalog/movie/550/recommendations?page=2')
        ->assertOk()
        ->assertJsonPath('data.0.title', 'Seven')
        ->assertJsonPath('data.0.type', 'movie')
        ->assertJsonPath('meta.page', 2)
        ->assertJsonPath('meta.total_pages', 3);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'movie/550/similar') && $request['page'] === 2);

    $this->getJson('/api/v1/catalog/tv/1399/recommendations')
        ->assertOk()
        ->assertJsonPath('data.0.title', 'The Walking Dead')
        ->assertJsonPath('data.0.type', 'tv')
        ->assertJsonPath('meta.total_pages', 2);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'tv/1399/similar'));

    $this->getJson('/api/v1/catalog/movie/550/recommendations?page=0')->assertUnprocessable();
});

it('lists a person\'s movies and TV shows separately', function () {
    Http::fake(['api.themoviedb.org/3/person/287*' => Http::response([
        'id' => 287, 'name' => 'Brad Pitt', 'profile_path' => null,
        'combined_credits' => ['cast' => [
            Tmdb::movie(550, ['media_type' => 'movie', 'vote_count' => 30000]),
            Tmdb::movie(550, ['media_type' => 'movie', 'vote_count' => 30000, 'character' => 'Second role']),
            Tmdb::movie(1, ['media_type' => 'movie', 'title' => 'F1', 'release_date' => '2025-06-25', 'vote_count' => 2000]),
            Tmdb::show(2, ['media_type' => 'tv', 'name' => 'Friends', 'first_air_date' => '1994-09-22', 'vote_count' => 9000]),
            ...array_map(fn (int $i) => Tmdb::movie(100 + $i, ['media_type' => 'movie', 'title' => "Film {$i}", 'release_date' => '1990-01-01', 'vote_count' => $i]), range(1, 22)),
        ]],
    ])]);

    $person = $this->getJson('/api/v1/catalog/person/287')->assertOk()->json('data');
    expect($person['movies'])->toHaveCount(20)
        ->and($person['shows'])->toHaveCount(1)
        ->and(array_column(array_slice($person['movies'], 0, 2), 'title'))->toBe(['Fight Club', 'F1'])
        ->and($person['shows'][0]['title'])->toBe('Friends');

    $movies = $this->getJson('/api/v1/catalog/person/287/credits?type=movie')
        ->assertOk()
        ->assertJsonPath('meta', ['page' => 1, 'total_pages' => 2, 'total_results' => 24])
        ->json('data');
    expect($movies)->toHaveCount(20)
        ->and(array_column(array_slice($movies, 0, 2), 'title'))->toBe(['Fight Club', 'F1']);
    expect($this->getJson('/api/v1/catalog/person/287/credits?type=movie&page=2')->assertOk()->json('data'))->toHaveCount(4);

    $shows = $this->getJson('/api/v1/catalog/person/287/credits?type=tv')
        ->assertOk()
        ->assertJsonPath('meta.total_results', 1)
        ->json('data');
    expect($shows[0]['title'])->toBe('Friends');

    $this->getJson('/api/v1/catalog/person/287/credits?page=0')->assertUnprocessable()->assertJsonValidationErrors('page');
    $this->getJson('/api/v1/catalog/person/287/credits?type=rating')->assertUnprocessable()->assertJsonValidationErrors('type');
});

it('lists every title a person worked on, as cast or crew, once each with its jobs', function () {
    Http::fake(['api.themoviedb.org/3/person/7467*' => Http::response([
        'id' => 7467, 'name' => 'David Fincher', 'profile_path' => null, 'known_for_department' => 'Directing',
        'combined_credits' => [
            'cast' => [
                Tmdb::movie(550, ['media_type' => 'movie', 'vote_count' => 30000, 'character' => 'Lui-même']),
            ],
            'crew' => [
                Tmdb::movie(550, ['media_type' => 'movie', 'vote_count' => 30000, 'job' => 'Director', 'department' => 'Directing']),
                Tmdb::movie(550, ['media_type' => 'movie', 'vote_count' => 30000, 'job' => 'Executive Producer', 'department' => 'Production']),
                Tmdb::movie(807, ['media_type' => 'movie', 'title' => 'Seven', 'vote_count' => 20000, 'job' => 'Director', 'department' => 'Directing']),
                Tmdb::movie(807, ['media_type' => 'movie', 'title' => 'Seven', 'vote_count' => 20000, 'job' => 'Screenplay', 'department' => 'Writing']),
                Tmdb::show(1, ['media_type' => 'tv', 'name' => 'Mindhunter', 'vote_count' => 5000, 'job' => 'Executive Producer', 'department' => 'Production']),
                Tmdb::show(2, ['media_type' => 'tv', 'name' => 'House of Cards', 'vote_count' => 3000, 'job' => 'Gaffer', 'department' => 'Lighting']),
                // Not a movie nor a show: left out.
                ['id' => 9, 'media_type' => 'person', 'job' => 'Director'],
            ],
        ],
    ])]);

    $person = $this->getJson('/api/v1/catalog/person/7467')->assertOk()->json('data');
    expect(array_column($person['movies'], 'title'))->toBe(['Fight Club', 'Seven'])
        ->and(array_column($person['shows'], 'title'))->toBe(['Mindhunter', 'House of Cards'])
        ->and([$person['movies_count'], $person['shows_count']])->toBe([2, 2])
        // Each title once, with all its jobs: the role first, then the most important.
        ->and($person['movies'][0]['jobs'])->toBe(['Interprétation', 'Réalisation', 'Production exécutive'])
        ->and($person['movies'][0]['character'])->toBe('Lui-même')
        ->and($person['movies'][1]['jobs'])->toBe(['Réalisation', 'Scénario'])
        ->and($person['movies'][1]['character'])->toBeNull()
        ->and($person['shows'][1]['jobs'])->toBe(['Lumière']);

    // « Voir tout »: the same titles, 20 a page.
    $this->getJson('/api/v1/catalog/person/7467/credits?type=movie')->assertOk()
        ->assertJsonPath('meta.total_results', 2)
        ->assertJsonPath('data.1.title', 'Seven')
        ->assertJsonPath('data.1.jobs', ['Réalisation', 'Scénario']);
    $this->getJson('/api/v1/catalog/person/7467/credits?type=tv')->assertOk()
        ->assertJsonPath('meta.total_results', 2)
        ->assertJsonPath('data.0.jobs', ['Production exécutive']);
});

it('lists a catalog page and caps TMDb page counts', function () {
    Http::fake(['api.themoviedb.org/3/tv/on_the_air*' => Http::response(Tmdb::page([Tmdb::show(1)], totalPages: 900, page: 2))]);

    $this->getJson('/api/v1/catalog/tv/lists/on_the_air?page=2')
        ->assertOk()
        ->assertJsonPath('data.0.type', 'tv')
        ->assertJsonPath('meta.page', 2)
        ->assertJsonPath('meta.total_pages', 500);

    Http::assertSent(fn (Request $request) => $request['page'] == 2 && $request['region'] === 'FR');
});

it('rejects lists that do not exist for a type', function (string $url) {
    $this->getJson($url)->assertNotFound()->assertExactJson(['message' => 'Ressource introuvable.']);
})->with([
    '/api/v1/catalog/tv/lists/now_playing',
    '/api/v1/catalog/movie/lists/airing_today',
    '/api/v1/catalog/movie/lists/nope',
    '/api/v1/catalog/radio/lists/popular',
]);

it('validates pages', function () {
    $this->getJson('/api/v1/catalog/movie/lists/popular?page=501')
        ->assertUnprocessable()->assertJsonValidationErrors('page');
});

it('returns movie and TV genres', function () {
    Http::fake([
        'api.themoviedb.org/3/genre/movie/list*' => Http::response(['genres' => [['id' => 28, 'name' => 'Action']]]),
        'api.themoviedb.org/3/genre/tv/list*' => Http::response(['genres' => [['id' => 10759, 'name' => 'Action & Adventure']]]),
    ]);

    $this->getJson('/api/v1/catalog/genres')
        ->assertOk()
        ->assertExactJson([
            'movie' => [['id' => 28, 'name' => 'Action']],
            'tv' => [['id' => 10759, 'name' => 'Action & Adventure']],
        ]);
});

it('searches movies, TV shows and people at once', function () {
    Http::fake([
        'api.themoviedb.org/3/search/movie*' => Http::response(Tmdb::page([Tmdb::movie(1)], totalPages: 3)),
        'api.themoviedb.org/3/search/tv*' => Http::response(Tmdb::page([])),
        'api.themoviedb.org/3/search/person*' => Http::response(Tmdb::page([
            ['id' => 287, 'name' => 'Brad Pitt', 'known_for_department' => 'Acting', 'profile_path' => '/pitt.jpg'],
        ])),
    ]);

    $this->getJson('/api/v1/catalog/search?query='.urlencode('  fight  '))
        ->assertOk()
        ->assertJsonPath('movies.data.0.title', 'Fight Club')
        ->assertJsonPath('movies.total_results', 3)
        ->assertJsonPath('shows.data', [])
        ->assertJsonPath('people.data.0', [
            'id' => 287, 'name' => 'Brad Pitt', 'known_for_department' => 'Acting',
            'profile_path' => '/pitt.jpg', 'profile_url' => 'https://image.tmdb.org/t/p/w185/pitt.jpg',
        ]);

    Http::assertSent(fn (Request $request) => $request['query'] === 'fight' && $request['include_adult'] === 'false');
});

it('searches one type with pagination', function () {
    Http::fake(['api.themoviedb.org/3/search/tv*' => Http::response(Tmdb::page([Tmdb::show(1)], totalPages: 4, page: 2))]);

    $this->getJson('/api/v1/catalog/search/tv?query=thrones&page=2')
        ->assertOk()
        ->assertJsonPath('data.0.type', 'tv')
        ->assertJsonPath('meta.total_pages', 4);
});

it('requires a search query', function () {
    $this->getJson('/api/v1/catalog/search?query=%20')
        ->assertUnprocessable()
        ->assertJsonPath('errors.query.0', 'Le champ recherche est obligatoire.');
});

it('turns a TMDb 404 into our 404', function () {
    Http::fake(['api.themoviedb.org/3/movie/999999*' => Http::response(['status_code' => 34], 404)]);

    $this->getJson('/api/v1/catalog/movie/999999')
        ->assertNotFound()
        ->assertExactJson(['message' => 'Ressource introuvable.']);
});

it('answers 503 when TMDb fails, and does not cache the failure', function () {
    Sleep::fake();
    Http::fakeSequence('api.themoviedb.org/3/movie/550*')
        ->push(['status_message' => 'Internal error'], 500)
        ->push(['status_message' => 'Internal error'], 500)
        ->push(['status_message' => 'Internal error'], 500)
        ->push(Tmdb::movieDetails());

    $this->getJson('/api/v1/catalog/movie/550')
        ->assertStatus(503)
        ->assertExactJson(['message' => 'Le service de métadonnées est momentanément indisponible. Réessayez dans quelques instants.']);

    // 1 request + 2 retries.
    Http::assertSentCount(3);

    $this->getJson('/api/v1/catalog/movie/550')->assertOk();
});

it('answers 503 when TMDb is not configured', function () {
    config(['services.tmdb.token' => null, 'services.tmdb.api_key' => null]);

    $this->getJson('/api/v1/catalog/movie/550')->assertStatus(503);
    Http::assertNothingSent();
});

it('can use a v3 API key instead of a token', function () {
    config(['services.tmdb.token' => null, 'services.tmdb.api_key' => 'v3-key']);
    Http::fake(['api.themoviedb.org/3/movie/550*' => Http::response(Tmdb::movieDetails())]);

    $this->getJson('/api/v1/catalog/movie/550')->assertOk();

    Http::assertSent(fn (Request $request) => $request['api_key'] === 'v3-key' && ! $request->hasHeader('Authorization'));
});

it('adds the trends of the day, platforms, networks, studios and languages to the mixed home', function () {
    Http::fake([
        'api.themoviedb.org/3/trending/all/week*' => Http::response(Tmdb::page([Tmdb::movie(1, ['media_type' => 'movie'])])),
        'api.themoviedb.org/3/trending/movie/week*' => Http::response(Tmdb::page([Tmdb::movie(10)])),
        'api.themoviedb.org/3/trending/tv/week*' => Http::response(Tmdb::page([Tmdb::show(20)])),
        'api.themoviedb.org/3/trending/movie/day*' => Http::response(Tmdb::page([Tmdb::movie(30)])),
        'api.themoviedb.org/3/trending/tv/day*' => Http::response(Tmdb::page([Tmdb::show(40)])),
        'api.themoviedb.org/3/movie/popular*' => Http::response(Tmdb::page([Tmdb::movie(11)])),
        'api.themoviedb.org/3/tv/popular*' => Http::response(Tmdb::page([])),
        'api.themoviedb.org/3/movie/now_playing*' => Http::response(Tmdb::page([])),
        'api.themoviedb.org/3/movie/top_rated*' => Http::response(Tmdb::page([])),
        'api.themoviedb.org/3/tv/top_rated*' => Http::response(Tmdb::page([])),
        // One title per discover row, except Canal+ (the platform), which TMDb fails to give.
        'api.themoviedb.org/3/discover/*' => fn (Request $request) => ($request['with_watch_providers'] ?? null) == 381
            ? Http::response([], 500)
            : Http::response(Tmdb::page([str_contains($request->url(), '/discover/tv') ? Tmdb::show(50) : Tmdb::movie(60)])),
        // Logo and summary of the carousel and of the curated rows.
        'api.themoviedb.org/3/movie/*' => Http::response(Tmdb::movieDetails()),
        'api.themoviedb.org/3/tv/*' => Http::response(Tmdb::showDetails()),
    ]);

    $response = $this->getJson('/api/v1/catalog/home')->assertOk();
    $sections = collect($response->json('sections'))->keyBy('key');

    // The trends of the day come right after the trends of the week; the other rows at the end.
    expect(array_slice($response->json('sections.*.key'), 0, 6))->toBe([
        'movie_trending', 'tv_trending', 'movie_trending_day', 'tv_trending_day', 'movie_popular', 'movie_platform_netflix',
    ])->and($sections['movie_trending_day']['title'])->toBe('Films tendance du jour')
        ->and($sections['tv_trending_day']['list'])->toBe('trending_day')
        ->and($sections['tv_platform_netflix'])->toMatchArray(['title' => 'Séries Netflix', 'type' => 'tv', 'list' => 'platform_netflix'])
        ->and($sections['movie_platform_prime_video']['title'])->toBe('Films Prime Video')
        ->and($sections['tv_network_hbo']['title'])->toBe('Séries HBO')
        ->and($sections['movie_studio_marvel']['title'])->toBe('Films Marvel')
        ->and($sections['movie_language_fr']['title'])->toBe('Films français')
        ->and($sections['tv_language_ko']['title'])->toBe('Séries coréennes')
        ->and($sections['tv_anime']['title'])->toBe('Animation japonaise')
        ->and($sections['tv_anime']['items'][0])->toMatchArray(['id' => 50, 'type' => 'tv'])
        // A row TMDb could not give is left out: the home still answers.
        ->and($sections->has('movie_platform_canal_plus'))->toBeFalse()
        ->and($sections->has('tv_platform_canal_plus'))->toBeFalse();

    // Only the curated rows cost a title lookup (logo, summary): the other rows are light.
    expect($sections['movie_trending']['items'][0]['summary'])->not->toBeNull()
        ->and($sections['movie_platform_netflix']['items'][0]['summary'])->toBeNull()
        ->and($sections['movie_platform_netflix']['items'][0]['logo_url'])->toBeNull();
    $lookups = collect(Http::recorded())->filter(fn ($pair) => preg_match('#/3/(movie|tv)/\d+\?#', $pair[0]->url()));
    expect($lookups->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_PATH))->unique()->sort()->values()->all())
        ->toBe(['/3/movie/1', '/3/movie/10', '/3/movie/11', '/3/tv/20']);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/discover/tv')
        && ($request['with_watch_providers'] ?? null) == 8 && $request['watch_region'] === 'FR'
        && $request['sort_by'] === 'popularity.desc' && $request['include_adult'] === 'false');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/discover/tv') && ($request['with_networks'] ?? null) == 49);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/discover/movie') && ($request['with_companies'] ?? null) === '420');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/discover/tv')
        && ($request['with_original_language'] ?? null) === 'ja' && ($request['with_genres'] ?? null) == 16);
});

it('keeps the home of one type as it was', function () {
    Http::fake([
        'api.themoviedb.org/3/trending/movie/week*' => Http::response(Tmdb::page([Tmdb::movie(10)])),
        'api.themoviedb.org/3/movie/popular*' => Http::response(Tmdb::page([])),
        'api.themoviedb.org/3/movie/top_rated*' => Http::response(Tmdb::page([])),
        'api.themoviedb.org/3/movie/now_playing*' => Http::response(Tmdb::page([])),
        'api.themoviedb.org/3/movie/upcoming*' => Http::response(Tmdb::page([])),
        'api.themoviedb.org/3/movie/10*' => Http::response(Tmdb::movieDetails()),
    ]);

    expect($this->getJson('/api/v1/catalog/home?type=movie')->assertOk()->json('sections.*.key'))->toBe(['movie_trending']);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/discover/') || str_contains($request->url(), '/day'));
});

it('lists the "see all" page of a home row that is not a curated list', function () {
    Http::fake([
        'api.themoviedb.org/3/discover/tv*' => Http::response(Tmdb::page([Tmdb::show(1)], totalPages: 900, page: 3)),
        'api.themoviedb.org/3/trending/movie/day*' => Http::response(Tmdb::page([Tmdb::movie(2)])),
    ]);

    $this->getJson('/api/v1/catalog/tv/lists/network_hbo?page=3')
        ->assertOk()
        ->assertJsonPath('data.0.type', 'tv')
        ->assertJsonPath('meta.page', 3)
        ->assertJsonPath('meta.total_pages', 500);
    Http::assertSent(fn (Request $request) => $request['page'] == 3 && ($request['with_networks'] ?? null) == 49);

    $this->getJson('/api/v1/catalog/movie/lists/trending_day')->assertOk()->assertJsonPath('data.0.id', 2);
});

it('rejects rows that do not exist for a type', function (string $url) {
    $this->getJson($url)->assertNotFound()->assertExactJson(['message' => 'Ressource introuvable.']);
})->with([
    // Networks are for TV shows, studios for movies.
    '/api/v1/catalog/movie/lists/network_hbo',
    '/api/v1/catalog/tv/lists/studio_marvel',
    '/api/v1/catalog/tv/lists/platform_nope',
]);
