<?php

namespace App\Console\Commands;

use App\Services\Cinemas\MesSeancesSync;
use Illuminate\Console\Command;
use Throwable;

class SyncMesSeances extends Command
{
    protected $signature = 'cinemas:sync-messeances {--days=7 : Number of Paris calendar days to import}';
    protected $description = 'Import cinema showtimes from MesSéances';

    public function handle(MesSeancesSync $sync): int
    {
        try {
            $stats = $sync->run(max(1, min(14, (int) $this->option('days'))));
            $this->info(sprintf(
                '%d cinemas, %d films, %d showtimes; %d batch errors.',
                $stats['theaters'], $stats['movies'], $stats['showtimes'], $stats['errors']
            ));
            return $stats['errors'] > 0 ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $e) {
            report($e);
            $this->error('MesSéances synchronization failed: '.$e->getMessage());
            return self::FAILURE;
        }
    }
}
