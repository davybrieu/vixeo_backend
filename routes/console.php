<?php

use App\Services\Imports\Importer;
use App\Services\Push\Fcm;
use App\Services\Tmdb\TmdbClient;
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

// Imports of another app's history (docs/import.md): one at a time, every minute.
Schedule::command('vixeo:imports')->everyMinute()->withoutOverlapping(120)->runInBackground();

Artisan::command('vixeo:imports {--all : Run every import waiting, not only the next one}', function () {
    $importer = app(Importer::class);
    $count = 0;
    while ($importer->next()) {
        $count++;
        if (! $this->option('all')) {
            break;
        }
    }
    $this->line($count === 0 ? 'Aucun import en attente.' : "{$count} import(s) traité(s).");
})->purpose('Run the imports of other apps\' histories waiting');

// IMDb ratings and episodes (docs/notes.md): every hour, imported only when IMDb published new
// datasets since the last import (Last-Modified of the files, HEAD requests).
Schedule::command('imdb:import')->hourlyAt(17)->withoutOverlapping(180)->runInBackground();

// Cinema schedules from MesSéances; the import is batched and rate-limited by its client.
Schedule::command('cinemas:sync-messeances --days=7')->everyThirtyMinutes()->withoutOverlapping(120)->runInBackground();

// The home prepared in the cache (CatalogWarmer): opening the app never waits for TMDb. More often
// than its lists expire (services.tmdb.ttl.lists, an hour).
Schedule::command('catalog:warm')->everyThirtyMinutes()->withoutOverlapping(10)->runInBackground()
    ->when(fn () => TmdbClient::configured());

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
