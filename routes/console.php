<?php

use App\Services\Push\Fcm;
use App\Services\Tmdb\TmdbClient;
use App\Services\Tmdb\WeeklyReleases;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Deletes expired TV sign-in codes (DeviceLogin::prunable).
Schedule::command('model:prune')->daily();
// Deletes API tokens expired for more than a day (config/sanctum.php: 180 days).
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// New-episode push notifications (docs/notifications.md); `vixeo:push` sends one by hand.
Schedule::command('vixeo:push-episodes')->everyFifteenMinutes()->withoutOverlapping(30)->runInBackground()
    ->when(fn () => app(Fcm::class)->configured());

// Weekly releases calendar: refresh this and next week outside API requests.
Schedule::command('vixeo:releases-sync')->dailyAt('04:20')->withoutOverlapping(60)->runInBackground()
    ->when(fn () => TmdbClient::configured());

Artisan::command('vixeo:releases-sync', function () {
    foreach (app(WeeklyReleases::class)->refreshUpcoming() as $week) {
        $this->line(sprintf('%s → %s : %d sorties', $week['from'], $week['to'], $week['count']));
    }
})->purpose('Refresh the worldwide weekly releases calendar');

// IMDb ratings and episodes (docs/notes.md): every hour, imported only when IMDb published new
// datasets since the last import (Last-Modified of the files, HEAD requests).
Schedule::command('imdb:import')->hourlyAt(17)->withoutOverlapping(180)->runInBackground();

// Cinemas and showtimes of API Cinéma (docs/cinemas.md): every 30 minutes, within the day's budget
// of requests; past showtimes are cleaned even without a key.
Schedule::command('cinemas:sync')->everyThirtyMinutes()->withoutOverlapping(25)->runInBackground();

// The home prepared in the cache (CatalogWarmer): opening the app never waits for TMDb. More often
// than its lists expire (services.tmdb.ttl.lists, an hour).
Schedule::command('catalog:warm')->everyThirtyMinutes()->withoutOverlapping(10)->runInBackground()
    ->when(fn () => TmdbClient::configured());

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
