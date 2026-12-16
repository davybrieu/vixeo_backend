<?php

use App\Models\DiaryEntry;
use App\Models\Profile;
use App\Models\ProfileImport;
use App\Models\ProfileItem;
use App\Models\SocialActivity;
use App\Models\TmdbRating;
use App\Models\User;
use App\Services\Imports\Importer;
use App\Services\Imports\ImportReader;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\V1\Catalog\TmdbFixtures as Tmdb;

/*
 * « Importer mes données » (docs/import.md), the « Statistiques » of a profile with its
 * « personnalité », and the home rows of what friends watched (docs/social.md).
 */

beforeEach(function () {
    config([
        'services.tmdb.token' => 'test-token',
        'services.tmdb.api_key' => null,
        'services.tmdb.base_url' => 'https://api.themoviedb.org/3',
    ]);
    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        $url = $request->url();
        if (str_contains($url, '/3/find/tt0137523')) {
            return Http::response(['movie_results' => [['id' => 550]], 'tv_results' => [], 'tv_episode_results' => []]);
        }
        if (str_contains($url, '/3/find/121361')) {
            return Http::response(['movie_results' => [], 'tv_results' => [['id' => 1399]], 'tv_episode_results' => []]);
        }
        if (str_contains($url, '/3/search/movie')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            return Http::response(['results' => $query['query'] === 'Parasite'
                ? [['id' => 496243, 'title' => 'Parasite', 'release_date' => '2019-05-30', 'popularity' => 50]]
                : []]);
        }
        if (preg_match('#/3/movie/(\d+)\?#', $url, $m) === 1) {
            return Http::response(['id' => (int) $m[1], 'title' => "Film {$m[1]}", 'poster_path' => "/p{$m[1]}.jpg"] + Tmdb::movieDetails());
        }
        if (preg_match('#/3/tv/(\d+)\?#', $url, $m) === 1) {
            return Http::response(['id' => (int) $m[1]] + Tmdb::showDetails());
        }

        return Http::response(['results' => []]);
    });
});

function importer_member(string $username): Profile
{
    return Profile::factory()->for(User::factory())->create(['username' => $username]);
}

function importer_zip(array $files): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'zip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($files as $name => $contents) {
        $zip->addFromString($name, $contents);
    }
    $zip->close();

    return new UploadedFile($path, 'letterboxd-export.zip', 'application/zip', null, true);
}

it('imports a Letterboxd export: watched films, ratings with their review, the watchlist and likes, without telling the followers', function () {
    $me = importer_member('lea');
    Sanctum::actingAs($me->user);
    $file = importer_zip([
        'letterboxd-lea/watched.csv' => "Date,Name,Year,Letterboxd URI\n2024-03-01,Parasite,2019,https://boxd.it/a\n2024-03-02,Film introuvable,1999,https://boxd.it/b\n",
        'letterboxd-lea/reviews.csv' => "Date,Name,Year,Letterboxd URI,Rating,Rewatch,Review,Tags,Watched Date\n2024-03-01,Parasite,2019,https://boxd.it/a,4.5,,\"Un chef-d'œuvre,\nvraiment.\",,2024-02-28\n",
        'letterboxd-lea/watchlist.csv' => "Date,Name,Year,Letterboxd URI\n2024-01-01,Parasite,2019,https://boxd.it/a\n",
        'letterboxd-lea/likes/films.csv' => "Date,Name,Year,Letterboxd URI\n2024-01-01,Parasite,2019,https://boxd.it/a\n",
        'letterboxd-lea/lists/top.csv' => "Name\nIgnored\n",
    ]);

    $id = $this->post('/api/v1/me/imports', ['source' => 'letterboxd', 'file' => $file], ['Accept' => 'application/json'])
        ->assertStatus(202)
        ->assertJsonPath('data.status', 'pending')
        ->json('data.id');
    // One at a time.
    $this->post('/api/v1/me/imports', ['source' => 'letterboxd', 'file' => importer_zip(['a.csv' => "Name\nX\n"])], ['Accept' => 'application/json'])
        ->assertStatus(409);

    $this->artisan('vixeo:imports')->assertSuccessful();

    $this->getJson("/api/v1/me/imports/{$id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'done')
        ->assertJsonPath('data.counts.not_found', 1)
        ->assertJsonPath('data.counts.watched', 1)
        ->assertJsonPath('data.counts.ratings', 1)
        ->assertJsonPath('data.counts.watchlist', 1)
        ->assertJsonPath('data.counts.liked', 1);
    $item = ProfileItem::query()->where('profile_id', $me->id)->where('item_id', 'movie:496243')->firstOrFail();
    expect([$item->is_watched, $item->is_favorite, $item->is_liked])->toBe([true, true, true])
        ->and($item->watched_at?->toDateString())->toBe('2024-03-01');
    $review = TmdbRating::query()->where('profile_id', $me->id)->firstOrFail();
    expect([$review->value, $review->comment])->toBe([9.0, "Un chef-d'œuvre,\nvraiment."]);
    expect(SocialActivity::query()->count())->toBe(0);
    expect(DiaryEntry::query()->where('profile_id', $me->id)->count())->toBe(1);
    Storage::disk('local')->assertDirectoryEmpty(ProfileImport::DIRECTORY);
});

it('reads Trakt, Simkl and TV Time exports', function () {
    $reader = new ImportReader;
    $trakt = tempnam(sys_get_temp_dir(), 'json');
    file_put_contents($trakt, json_encode([
        ['plays' => 2, 'last_watched_at' => '2023-05-01T20:00:00.000Z', 'movie' => ['title' => 'Fight Club', 'year' => 1999, 'ids' => ['trakt' => 1, 'imdb' => 'tt0137523', 'tmdb' => 550]]],
        ['show' => ['title' => 'Game of Thrones', 'year' => 2011, 'ids' => ['tmdb' => 1399, 'tvdb' => 121361]], 'seasons' => [
            ['number' => 1, 'episodes' => [['number' => 1, 'last_watched_at' => '2023-06-01T21:00:00Z'], ['number' => 2, 'last_watched_at' => '2023-06-02T21:00:00Z']]],
        ]],
    ]));
    $records = $reader->read($trakt, 'watched-shows.json', 'trakt');
    expect($records)->toHaveCount(3)
        ->and($records[0])->toMatchArray(['kind' => 'watched', 'type' => 'movie', 'tmdb' => 550, 'imdb' => 'tt0137523'])
        ->and($records[2])->toMatchArray(['kind' => 'watched', 'type' => 'tv', 'tmdb' => 1399, 'season' => 1, 'episode' => 2]);

    $simkl = tempnam(sys_get_temp_dir(), 'csv');
    file_put_contents($simkl, "SIMKL_ID,Title,Type,Year,Watchlist,WatchedDate,Rating,TMDB,IMDB\n1,Dune,movie,2021,plantowatch,,,438631,tt1160419\n2,Fight Club,movie,1999,completed,2020-01-01,9,550,tt0137523\n");
    $records = (new ImportReader)->read($simkl, 'simkl.csv', 'simkl');
    expect(array_column($records, 'kind'))->toBe(['watchlist', 'watched', 'rating'])
        ->and($records[2]['rating'])->toBe(9.0);

    $tvtime = tempnam(sys_get_temp_dir(), 'csv');
    file_put_contents($tvtime, "episode_id,tv_show_name,episode_season_number,episode_number,tv_show_id,updated_at\n1,Game of Thrones,1,3,121361,2022-01-01 20:00:00\n");
    $records = (new ImportReader)->read($tvtime, 'seen_episode.csv', 'tvtime');
    expect($records[0])->toMatchArray(['kind' => 'watched', 'type' => 'tv', 'tvdb' => 121361, 'season' => 1, 'episode' => 3]);
});

it('imports episodes of a TV Time export, found by their TheTVDB id', function () {
    $me = importer_member('max');
    Storage::disk('local')->put('imports/tv.csv', "episode_id,tv_show_name,episode_season_number,episode_number,tv_show_id,updated_at\n1,Game of Thrones,1,3,121361,2022-01-01 20:00:00\n");
    $import = ProfileImport::query()->create(['profile_id' => $me->id, 'source' => 'tvtime', 'status' => 'running', 'file_path' => 'imports/tv.csv', 'file_name' => 'seen_episode.csv']);

    app(Importer::class)->run($import);

    expect($import->refresh()->status)->toBe('done')
        ->and($import->counts['episodes'])->toBe(1)
        ->and(ProfileItem::query()->where('item_id', 'episode:1399:1:3')->value('is_watched'))->toBeTrue()
        ->and(DiaryEntry::query()->where('profile_id', $me->id)->whereNotNull('episode_number')->count())->toBe(1);
});

it('says a file it cannot read failed', function () {
    $me = importer_member('zoe');
    Storage::disk('local')->put('imports/x.zip', "PK\x03\x04broken");
    $import = ProfileImport::query()->create(['profile_id' => $me->id, 'source' => 'other', 'status' => 'running', 'file_path' => 'imports/x.zip', 'file_name' => 'x.zip']);

    app(Importer::class)->run($import);

    expect($import->refresh()->status)->toBe('failed')
        ->and($import->error)->toContain('n’a pas pu être lu');
});

it('gives the statistics of a profile and the viewer they draw', function () {
    $me = importer_member('lea');
    Sanctum::actingAs($me->user);
    $night = CarbonImmutable::parse('2026-11-10 23:30:00', 'Europe/Paris');
    for ($i = 0; $i < 12; $i++) {
        DiaryEntry::query()->create([
            'profile_id' => $me->id, 'media_type' => 'tv', 'tmdb_id' => 1399, 'season_number' => 1, 'episode_number' => $i + 1,
            'title' => 'Game of Thrones', 'year' => 2011, 'watched_at' => $night->subDays(intdiv($i, 4))->utc(), 'runtime' => 55,
            'genres' => ['Drame', 'Fantastique'], 'created_at' => now(),
        ]);
    }
    DiaryEntry::query()->create([
        'profile_id' => $me->id, 'media_type' => 'movie', 'tmdb_id' => 550, 'title' => 'Fight Club', 'year' => 1999,
        'watched_at' => $night->utc(), 'runtime' => 139, 'genres' => ['Drame'], 'created_at' => now(),
    ]);

    $data = $this->getJson('/api/v1/social/profiles/lea/statistics')->assertOk()->json('data');

    expect($data['figures'])->toMatchArray(['movies' => 1, 'shows' => 1, 'episodes' => 12, 'minutes' => 12 * 55 + 139, 'active_days' => 3, 'longest_streak' => 3])
        ->and($data['genres'][0])->toMatchArray(['name' => 'Drame', 'count' => 13])
        ->and($data['hours'][23])->toBe(13)
        ->and($data['decades'])->toBe([['decade' => 1990, 'count' => 1], ['decade' => 2010, 'count' => 1]])
        ->and($data['personality']['key'])->toBeString()
        ->and(array_column([$data['personality'], ...$data['personality']['traits']], 'key'))->toContain('night_owl');
    $this->getJson('/api/v1/social/profiles/lea/statistics?year=2025')->assertOk()->assertJsonPath('data.figures.episodes', 0)
        ->assertJsonPath('data.personality', null);
});

it('gives the statistics of this week, this month or this year, of films or shows only', function () {
    // Wednesday 16 December 2026, 20:00 in Paris.
    $this->travelTo(CarbonImmutable::parse('2026-12-16 20:00:00', 'Europe/Paris'));
    $me = importer_member('lea');
    Sanctum::actingAs($me->user);
    $log = fn (string $type, int $id, ?int $episode, string $at, int $runtime) => DiaryEntry::query()->create([
        'profile_id' => $me->id, 'media_type' => $type, 'tmdb_id' => $id, 'season_number' => $episode === null ? null : 1,
        'episode_number' => $episode, 'title' => "Titre {$id}", 'year' => 2020,
        'watched_at' => CarbonImmutable::parse($at, 'Europe/Paris')->utc(), 'runtime' => $runtime, 'genres' => ['Drame'], 'created_at' => now(),
    ]);
    $log('movie', 550, null, '2026-12-15 21:00:00', 120);   // this week (Tuesday)
    $log('tv', 1399, 1, '2026-12-14 21:00:00', 50);          // this week (Monday)
    $log('tv', 1399, 2, '2026-12-03 21:00:00', 50);          // this month
    $log('movie', 13, null, '2026-03-02 21:00:00', 140);     // this year
    $log('movie', 680, null, '2025-06-01 21:00:00', 150);    // last year
    $statistics = fn (string $query) => $this->getJson('/api/v1/social/profiles/lea/statistics'.$query)->assertOk()->json('data');

    $week = $statistics('?period=week');
    expect($week['period'])->toBe('week')
        ->and($week['figures'])->toMatchArray(['movies' => 1, 'shows' => 1, 'episodes' => 1, 'minutes' => 170])
        ->and($week['timeline_unit'])->toBe('day')
        ->and(array_column($week['timeline'], 'date'))->toBe(['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19', '2026-12-20'])
        ->and(array_column($week['timeline'], 'count'))->toBe([1, 1, 0, 0, 0, 0, 0]);

    $month = $statistics('?period=month');
    expect($month['figures'])->toMatchArray(['movies' => 1, 'episodes' => 2, 'minutes' => 220])
        ->and($month['timeline'])->toHaveCount(31);

    $year = $statistics('?period=year');
    expect($year['figures'])->toMatchArray(['movies' => 2, 'episodes' => 2])
        ->and($year['timeline_unit'])->toBe('month')
        ->and($year['timeline'][0])->toBe(['date' => '2026-01', 'count' => 0])
        ->and($year['timeline'][2])->toBe(['date' => '2026-03', 'count' => 1]);

    expect($statistics('')['figures'])->toMatchArray(['movies' => 3, 'episodes' => 2]);
    expect($statistics('?year=2025')['figures'])->toMatchArray(['movies' => 1, 'episodes' => 0]);

    $films = $statistics('?type=movie');
    expect($films['type'])->toBe('movie')
        ->and($films['figures'])->toMatchArray(['movies' => 3, 'shows' => 0, 'episodes' => 0, 'minutes' => 410]);
    $shows = $statistics('?type=tv&period=month');
    expect($shows['figures'])->toMatchArray(['movies' => 0, 'shows' => 1, 'episodes' => 2, 'minutes' => 100]);

    $this->getJson('/api/v1/social/profiles/lea/statistics?period=decade')->assertUnprocessable()->assertJsonValidationErrors('period');
    $this->getJson('/api/v1/social/profiles/lea/statistics?type=episode')->assertUnprocessable()->assertJsonValidationErrors('type');
});

it('gives the styles of a viewer, with where it stands among the viewers of Vixeo', function () {
    $entry = fn ($profile, string $type, int $id, ?int $episode, string $at) => DiaryEntry::query()->create([
        'profile_id' => $profile->id, 'media_type' => $type, 'tmdb_id' => $id, 'season_number' => $episode === null ? null : 1,
        'episode_number' => $episode, 'title' => "Titre {$id}", 'year' => 2020, 'watched_at' => CarbonImmutable::parse($at),
        'runtime' => 100, 'genres' => ['Drame'], 'created_at' => now(),
    ]);
    // Léa: 8 movies (more movies than TV shows: « Cinéphile »); Max: 5; Zoé: 6 episodes of a show.
    $lea = importer_member('lea');
    $max = importer_member('max');
    $zoe = importer_member('zoe');
    for ($i = 1; $i <= 8; $i++) {
        $entry($lea, 'movie', 100 + $i, null, "2026-11-0{$i}T19:00:00Z");
    }
    for ($i = 1; $i <= 5; $i++) {
        $entry($max, 'movie', 200 + $i, null, "2026-11-0{$i}T19:00:00Z");
    }
    for ($i = 1; $i <= 6; $i++) {
        $entry($zoe, 'tv', 1399, $i, '2026-11-02T19:00:00Z');
    }
    Sanctum::actingAs($lea->user);

    $styles = collect($this->getJson('/api/v1/social/profiles/lea/statistics')->assertOk()->json('data.styles'))->keyBy('key');
    expect($styles['cinephile'])->toMatchArray(['name' => 'Cinéphile', 'emoji' => '🎬', 'top_percent' => 34])
        ->and($styles->has('series_addict'))->toBeFalse();

    // A style per genre: everything Léa watched is a drama.
    expect($styles['genre_drama'])->toMatchArray(['name' => 'Âme sensible', 'emoji' => '🎭'])
        ->and($styles->has('genre_horror'))->toBeFalse()
        ->and($styles->has('genre_fan'))->toBeFalse();

    $zoeStyles = collect($this->getJson('/api/v1/social/profiles/zoe/statistics')->assertOk()->json('data.styles'))->keyBy('key');
    expect($zoeStyles['series_addict']['top_percent'])->toBe(34)
        ->and($zoeStyles['binge_watcher']['name'])->toBe('Binge-watcheur')
        ->and($zoeStyles->has('cinephile'))->toBeFalse();
});

it('gives a style for horror movies, ranked among the viewers of Vixeo', function () {
    $bob = importer_member('bob');
    $ana = importer_member('ana');
    foreach ([[$bob, 8], [$ana, 5]] as [$profile, $count]) {
        for ($i = 1; $i <= $count; $i++) {
            DiaryEntry::query()->create([
                'profile_id' => $profile->id, 'media_type' => 'movie', 'tmdb_id' => 300 + $i, 'title' => "Peur {$i}",
                'year' => 2020, 'watched_at' => CarbonImmutable::parse("2026-10-0{$i}T21:00:00Z"), 'runtime' => 90,
                'genres' => ['Horreur', 'Thriller'], 'created_at' => now(),
            ]);
        }
    }
    Sanctum::actingAs($bob->user);

    $styles = collect($this->getJson('/api/v1/social/profiles/bob/statistics')->assertOk()->json('data.styles'))->keyBy('key');
    expect($styles['genre_horror'])->toMatchArray(['name' => 'Amateur de frissons', 'emoji' => '👻', 'top_percent' => 50])
        ->and($styles['genre_thriller']['name'])->toBe('Amateur de suspense')
        ->and($styles->has('genre_comedy'))->toBeFalse();
});

it('gives the movies and TV shows friends watched, the most watched first', function () {
    $me = importer_member('lea');
    $max = importer_member('max');
    $zoe = importer_member('zoe');
    $stranger = importer_member('bob');
    foreach ([$max, $zoe] as $friend) {
        DB::table('profile_follows')->insert(['follower_profile_id' => $me->id, 'followed_profile_id' => $friend->id, 'accepted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }
    $watch = fn (Profile $who, string $type, int $id) => DiaryEntry::query()->create([
        'profile_id' => $who->id, 'media_type' => $type, 'tmdb_id' => $id, 'title' => "T{$id}", 'watched_at' => now()->subDay(), 'created_at' => now(),
    ]);
    $watch($max, 'movie', 550);
    $watch($max, 'movie', 680);
    $watch($zoe, 'movie', 680);
    $watch($stranger, 'movie', 13);
    $watch($zoe, 'tv', 1399);
    Sanctum::actingAs($me->user);

    $this->getJson('/api/v1/social/friends/watched?type=movie')
        ->assertOk()
        ->assertJsonPath('data.*.id', [680, 550])
        ->assertJsonPath('meta.friends.movie:680', 2)
        ->assertJsonPath('meta.total_results', 2)
        // Who watched it, for the avatars under the poster (developer's request, 15/12/2026).
        ->assertJsonCount(2, 'meta.watched_by.movie:680')
        ->assertJsonPath('meta.watched_by.movie:550.0.username', 'max');
    $this->getJson('/api/v1/social/friends/watched?type=tv')->assertOk()->assertJsonPath('data.*.id', [1399]);

    // Filtered and sorted like the other « Voir tout » (developer's request, 10/12/2026).
    $this->getJson('/api/v1/social/friends/watched?type=movie&genre=18')
        ->assertOk()
        ->assertJsonPath('data.*.id', [680, 550])
        ->assertJsonPath('meta.friends.movie:680', 2);
    $this->getJson('/api/v1/social/friends/watched?type=movie&genre=27')
        ->assertOk()
        ->assertJsonPath('data', [])
        ->assertJsonPath('meta.total_results', 0);
    $this->getJson('/api/v1/social/friends/watched?type=movie&sort=relevance')->assertUnprocessable();
});
