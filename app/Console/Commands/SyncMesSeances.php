<?php

namespace App\Console\Commands;

use App\Services\Cinemas\MesSeancesSync;
use Illuminate\Console\Command;
use Throwable;

/** Copies the theaters, films and showtimes of MesSéances (docs/cinemas.md), every 30 minutes. */
class SyncMesSeances extends Command
{
    protected $signature = 'cinemas:sync-messeances {--days=7 : Number of Paris calendar days to import (1 to 14)}';

    protected $description = 'Import cinema showtimes from MesSéances';

    public function handle(MesSeancesSync $sync): int
    {
        try {
            $stats = $sync->run(max(1, min(14, (int) $this->option('days'))));
        } catch (Throwable $e) {
            report($e);
            $this->error('Synchronisation MesSéances interrompue : '.($e->getMessage() ?: class_basename($e)).'.');

            return self::FAILURE;
        }

        if ($stats['busy']) {
            $this->warn('Une autre synchronisation est en cours.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            '%d cinémas, %d films, %d séances sur %d jour(s) de lots ; %d erreur(s).',
            $stats['theaters'], $stats['movies'], $stats['showtimes'], $stats['days'], $stats['errors'],
        ));

        return $stats['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
