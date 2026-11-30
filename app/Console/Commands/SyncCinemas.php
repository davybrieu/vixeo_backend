<?php

namespace App\Console\Commands;

use App\Services\Cinemas\ApiCinema;
use App\Services\Cinemas\ShowtimeSync;
use Illuminate\Console\Command;
use Throwable;

/**
 * Copies API Cinéma's cinemas and showtimes (ShowtimeSync, docs/cinemas.md), every 30 minutes:
 * new showtimes added, known ones updated, cancelled or removed ones deleted, past ones cleaned,
 * within the day's budget of requests (`API_CINEMA_DAILY_REQUESTS`).
 */
class SyncCinemas extends Command
{
    protected $signature = 'cinemas:sync
        {--requests= : At most this many API Cinéma requests (default: the share of today’s budget)}
        {--full : Start a full walk of the showtimes again}';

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

        $this->info(sprintf(
            '%d requête(s) (%d aujourd’hui) : %d cinémas, %d séances ajoutées ou mises à jour, %d supprimées, %d anciennes nettoyées%s%s.',
            $stats['requests'],
            $api->usedToday(),
            $stats['cinemas'],
            $stats['showtimes'],
            $stats['removed'],
            $stats['cleaned'],
            $stats['mode'] === null ? '' : ' ('.($stats['mode'] === 'full' ? 'parcours complet' : 'changements').')',
            match ($stats['stopped']) {
                'budget' => ', budget de cette passe atteint',
                'api' => ', API Cinéma n’a pas répondu',
                default => $stats['completed'] ? ', à jour' : '',
            },
        ));

        return self::SUCCESS;
    }
}
