<?php

use App\Services\Cinemas\MesSeancesSync;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

it('imports MesSeances theaters, films and Paris-local showtimes', function () {
    Carbon::setTestNow('2026-12-05 10:00:00 Europe/Paris');
    $sequence = Http::sequence()
        ->push([
            [
                'id' => 'ugc-1',
                'slug' => 'ugc-1',
                'name' => 'UGC Test',
                'address' => '1 rue du Cinéma',
                'city' => 'Paris',
                'postal_code' => '75001',
                'latitude' => 48.8566,
                'longitude' => 2.3522,
                'image' => ['url' => '/api/v1/theaters/ugc/1/image/4', 'width' => 120, 'height' => 120],
            ],
        ])
        ->push([
            'date' => now('Europe/Paris')->toDateString(),
            'timezone' => 'Europe/Paris',
            'theaters' => [[
                'id' => 'ugc-1',
                'slug' => 'ugc-1',
                'name' => 'UGC Test',
                'city' => 'Paris',
                'showtimes' => [[
                    'provider' => 'ugc',
                    'id' => 'screening-123',
                    'start_time' => '2026-12-05T19:30:00Z',
                    'end_time' => '2026-12-05T21:30:00Z',
                    'estimated_end_time' => null,
                    'estimated_end_ads_minutes' => null,
                    'language' => 'VOSTFR',
                    'format' => 'IMAX',
                    'room' => 'Salle 1',
                    'booking_url' => 'https://tickets.example.test/123',
                    'poster_url' => 'https://images.example.test/poster.jpg',
                    'backdrop_url' => null,
                    'duration_minutes' => 120,
                    'start_offset_minutes' => 0,
                    'movie' => [
                        'slug' => 'film-42',
                        'title' => 'Film de test',
                        'original_title' => 'Test Movie',
                        'original_language' => 'en',
                        'runtime_minutes' => 120,
                        'updated_at' => '2026-12-04T10:00:00Z',
                    ],
                ]],
            ]],
        ])
        ->push([
            'items' => [[
                'slug' => 'film-42',
                'tmdb_id' => 42,
                'release_date' => '2026-12-01',
                'french_release_date' => '2026-12-02',
                'poster_url' => 'https://images.example.test/poster.jpg',
                'genres' => ['Drame'],
            ]],
            'page' => 1,
            'page_size' => 100,
            'total' => 1,
        ]);

    Http::fake(['*' => $sequence]);

    $stats = app(MesSeancesSync::class)->run(1);

    expect($stats['theaters'])->toBe(1)
        ->and($stats['movies'])->toBe(1)
        ->and($stats['showtimes'])->toBe(1)
        ->and($stats['errors'])->toBe(0);

    $this->assertDatabaseHas('cinemas', [
        'id' => 'ugc-1',
        'name' => 'UGC Test',
        'image_url' => 'https://messeances.fr/api/v1/theaters/ugc/1/image/4',
        'website' => 'https://www.ugc.fr',
    ]);

    $this->assertDatabaseHas('cinema_movies', [
        'id' => 'film-42',
        'title' => 'Film de test',
        'tmdb_id' => 42,
        'year' => 2026,
    ]);

    $this->assertDatabaseHas('cinema_showtimes', [
        'id' => hash('sha256', 'ugc:screening-123'),
        'cinema_id' => 'ugc-1',
        'movie_id' => 'film-42',
        'starts_at' => '2026-12-05 20:30:00',
        'version' => 'VOSTFR',
        'format' => 'IMAX',
        'booking_url' => 'https://tickets.example.test/123',
    ]);
});
