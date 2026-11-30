<?php

namespace App\Console\Commands;

use App\Services\Cinemas\ApiCinema;
use App\Services\Cinemas\ShowtimeSync;
use Illuminate\Console\Command;
use Throwable;

/**
 * Copies API Cinéma's cinemas and showtimes (ShowtimeSync, docs/cinemas.md), every 30 minutes:
 * around the places the apps looked at (or the whole country, `API_CINEMA_SCOPE=country`), new
 * showtimes added, known ones updated, cancelled or removed ones deleted, past ones cleaned, with
 * the requests earned (the week's quota spread evenly).
 */
class SyncCinemas extends Command
{
    protected $signature = 'cinemas:sync
        {--requests= : At most this many API Cinéma requests (default: the ones earned)}
        {--full : Start the walks of the showtimes again}';

    protected $description = 'Copy the cinemas and showtimes of API Cinéma (new, updated, removed, past)';

    public function handle(ShowtimeSync $sync, ApiCinema $api): int
    {
        $requests = $this->option('requests');
        try {
            $stats = $sync->run(
                is_numeric($requests) ? max(0, (int) $requests) : null,
                (bool) $this->option('full'),
            );
        } catch (Throwable $e) {
            report($e);
            $this->error('Synchronisation interrompue : '.($e->getMessage() ?: class_basename($e)).'.');

            return self::FAILURE;
        }

        if ($stats['stopped'] === 'no-key') {
            $this->warn(sprintf('API Cinéma n’est pas configuré (API_CINEMA_KEY) : %d anciennes séances supprimées.', $stats['cleaned']));

            return self::SUCCESS;
        }

        if ($stats['stopped'] === 'busy') {
            $this->warn('Une autre synchronisation est en cours.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            '%d requête(s) (%d aujourd’hui) : %d cinémas, %d séances ajoutées ou mises à jour, %d supprimées, %d anciennes nettoyées%s%s.',
            $stats['requests'],
            $api->usedToday(),
            $stats['cinemas'],
            $stats['showtimes'],
            $stats['removed'],
            $stats['cleaned'],
            match ($stats['mode']) {
                'nearby' => sprintf(' (%d lieu(x) à jour)', $stats['areas']),
                'full' => ' (parcours complet)',
                'incremental' => ' (changements)',
                default => '',
            },
            match ($stats['stopped']) {
                'budget' => ', budget de cette passe atteint',
                'api' => ', API Cinéma n’a pas répondu',
                default => $stats['completed'] ? ', à jour' : '',
            },
        ));

        return self::SUCCESS;
    }
}
