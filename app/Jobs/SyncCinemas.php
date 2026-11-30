<?php

namespace App\Jobs;

use App\Services\Cinemas\ShowtimeSync;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * A run of the cinemas' sync right after an app looked at a place never copied (dispatched after
 * the response), instead of waiting up to 30 minutes for the schedule. It spends only the requests
 * earned (ApiCinema::allowance), and does nothing while another run is going.
 */
class SyncCinemas
{
    use Dispatchable;

    public function handle(ShowtimeSync $sync): void
    {
        $sync->run();
    }
}
