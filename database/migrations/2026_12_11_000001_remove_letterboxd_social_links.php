<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Letterboxd is no longer a social network of a profile (developer's request, 11/12/2026): the
 * accounts kept are removed. Run again after a failure: nothing left to do.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->whereNotNull('social_links')
            ->orderBy('id')->select('id', 'social_links')->chunkById(500, function ($users) {
                foreach ($users as $user) {
                    $links = json_decode((string) $user->social_links, true);
                    if (! is_array($links) || ! array_key_exists('letterboxd', $links)) {
                        continue;
                    }
                    unset($links['letterboxd']);
                    DB::table('users')->where('id', $user->id)
                        ->update(['social_links' => $links === [] ? null : json_encode($links)]);
                }
            });
    }

    public function down(): void {}
};
