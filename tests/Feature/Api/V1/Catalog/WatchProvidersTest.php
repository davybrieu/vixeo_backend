<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    config([
        'services.tmdb.token' => 'test-token',
        'services.tmdb.base_url' => 'https://api.themoviedb.org/3',
        'services.tmdb.image_base_url' => 'https://image.tmdb.org/t/p',
        'services.tmdb.region' => 'FR',
    ]);
    Http::preventStrayRequests();
    Http::fake([
        'api.themoviedb.org/3/movie/550/watch/providers*' => Http::response(['id' => 550, 'results' => [
            'FR' => [
                'link' => 'https://www.themoviedb.org/movie/550/watch?locale=FR',
                'flatrate' => [
                    ['provider_id' => 8, 'provider_name' => 'Netflix', 'logo_path' => '/netflix.jpg', 'display_priority' => 3],
                    ['provider_id' => 337, 'provider_name' => 'Disney Plus', 'logo_path' => '', 'display_priority' => 1],
                ],
                'rent' => [['provider_id' => 2, 'provider_name' => 'Apple TV', 'logo_path' => '/apple.jpg', 'display_priority' => 4]],
            ],
            'US' => ['buy' => [['provider_id' => 10, 'provider_name' => 'Amazon Video', 'logo_path' => '/amazon.jpg', 'display_priority' => 2]]],
            'BE' => [
                'flatrate' => [['provider_id' => 8, 'provider_name' => 'Netflix', 'logo_path' => '/netflix.jpg', 'display_priority' => 2]],
                'ads' => [
                    ['provider_id' => 8, 'provider_name' => 'Netflix', 'logo_path' => '/netflix.jpg', 'display_priority' => 5],
                    ['provider_id' => 300, 'provider_name' => 'Pluto TV', 'logo_path' => '/pluto.jpg', 'display_priority' => 1],
                ],
            ],
        ]]),
    ]);
    Sanctum::actingAs(User::factory()->create());
});

it('gives where to watch a title in a country, by kind, with the logos on TMDb', function () {
    $this->getJson('/api/v1/catalog/movie/550/watch-providers')
        ->assertOk()
        ->assertJsonPath('data.country', 'FR')
        ->assertJsonPath('data.link', 'https://www.themoviedb.org/movie/550/watch?locale=FR')
        ->assertJsonPath('data.flatrate.*.provider_name', ['Disney Plus', 'Netflix'])
        ->assertJsonPath('data.flatrate.0.logo_url', null)
        ->assertJsonPath('data.flatrate.1.logo_url', 'https://image.tmdb.org/t/p/w92/netflix.jpg')
        ->assertJsonPath('data.rent.0.provider_id', 2)
        ->assertJsonPath('data.buy', [])
        ->assertJsonPath('data.elsewhere', [])
        ->assertJsonPath('data.source', 'JustWatch');

    $this->getJson('/api/v1/catalog/movie/550/watch-providers?country=us')
        ->assertOk()
        ->assertJsonPath('data.country', 'US')
        ->assertJsonPath('data.link', null)
        ->assertJsonPath('data.flatrate', [])
        ->assertJsonPath('data.buy.0.provider_name', 'Amazon Video')
        ->assertJsonPath('data.elsewhere', []);

    $this->getJson('/api/v1/catalog/movie/550/watch-providers?country=fra')->assertUnprocessable();
});

it('gives where else it streams when the country has no platform at all', function () {
    $this->getJson('/api/v1/catalog/movie/550/watch-providers?country=CF')
        ->assertOk()
        ->assertJsonPath('data.country', 'CF')
        ->assertJsonPath('data.flatrate', [])
        // By country code; only streaming (subscription, free, with ads): not the US, buy only.
        ->assertJsonPath('data.elsewhere.*.country', ['BE', 'FR'])
        // Each platform once: subscription first, then free, then with ads.
        ->assertJsonPath('data.elsewhere.0.providers.*.provider_name', ['Netflix', 'Pluto TV'])
        ->assertJsonPath('data.elsewhere.0.providers.1.logo_url', 'https://image.tmdb.org/t/p/w92/pluto.jpg')
        ->assertJsonPath('data.elsewhere.1.providers.*.provider_name', ['Disney Plus', 'Netflix']);
});
