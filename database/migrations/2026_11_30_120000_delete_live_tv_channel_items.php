<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Live TV was removed from Vixeo (30/11/2026): the channels saved in « À voir » go too. Their
 * social activities follow (cascade on profile_item_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('profile_items')->where('type', 'channel')->delete();
    }

    public function down(): void
    {
        // Nothing to restore: the channels are gone.
    }
};
