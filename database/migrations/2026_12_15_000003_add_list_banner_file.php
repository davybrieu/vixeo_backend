<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A list's banner imported from the device (developer's request, 15/12/2026). Re-runnable. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('profile_lists', 'banner_file')) {
            Schema::table('profile_lists', fn (Blueprint $t) => $t->string('banner_file', 64)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('profile_lists', 'banner_file')) {
            Schema::table('profile_lists', fn (Blueprint $t) => $t->dropColumn('banner_file'));
        }
    }
};
