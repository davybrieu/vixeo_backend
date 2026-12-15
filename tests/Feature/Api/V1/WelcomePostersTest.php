<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\V1\Catalog\TmdbFixtures as Tmdb;

/* The posters of the animated background of the sign-in pages: TMDb's weekly trends, cached. */

beforeEach(function () {
    config([
        'services.tmdb.token' => 'test-token',
        'services.tmdb.api_key' => null,
        'services.tmdb.base_url' => 'https://api.themoviedb.org/3',
    ]);
    Http::preventStrayRequests();
});

it('gives the posters of the trending movies and TV shows, mixed, without an account, then from the cache', function () {
    Http::fake(fn (Request $request) => Http::response(str_contains($request->url(), 'trending/movie/week')
        ? Tmdb::page([Tmdb::movie(550), Tmdb::movie(807, ['poster_path' => null]), Tmdb::movie(13, ['poster_path' => '/fg.jpg'])])
        : Tmdb::page([Tmdb::show(1399)])));

    $this->getJson('/api/v1/welcome/posters')->assertOk()
        ->assertHeader('Cache-Control', 'max-age=3600, public')
        ->assertExactJson(['data' => [
            ['type' => 'movie', 'id' => 550, 'poster_url' => 'https://image.tmdb.org/t/p/w342/poster.jpg'],
            ['type' => 'tv', 'id' => 1399, 'poster_url' => 'https://image.tmdb.org/t/p/w342/got.jpg'],
            ['type' => 'movie', 'id' => 13, 'poster_url' => 'https://image.tmdb.org/t/p/w342/fg.jpg'],
        ]]);

    $this->getJson('/api/v1/welcome/posters')->assertOk()->assertJsonCount(3, 'data');
    Http::assertSentCount(2);
});

it('keeps the last good posters when TMDb fails, else an empty list', function () {
    Http::fake(['*' => Http::response([], 500)]);
    $this->getJson('/api/v1/welcome/posters')->assertOk()->assertExactJson(['data' => []]);

    Cache::put('welcome:posters:last-good', [['type' => 'movie', 'id' => 550, 'poster_url' => 'https://image.tmdb.org/t/p/w342/poster.jpg']]);
    $this->getJson('/api/v1/welcome/posters')->assertOk()->assertJsonPath('data.0.id', 550);
});
