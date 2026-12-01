<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * « Qui peut m'écrire » (« Paramètres » → « Messages », developer's request, 01/12/2026):
 * `everyone` (the default), `following` or `nobody` (App\Enums\MessagesFrom). Can run again after a
 * failure.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'messages_from')) {
            Schema::table('users', fn (Blueprint $table) => $table->string('messages_from', 16)->default('everyone'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'messages_from')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('messages_from'));
        }
    }
};
