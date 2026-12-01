<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * « Confidentialité » of the settings (developer's request, 01/12/2026): shown to search engines,
 * found by friends who have the address or the number in their contacts, a phone number verified
 * by SMS. Can run again after a failure (MySQL keeps the ALTERs already done).
 */
return new class extends Migration
{
    public function up(): void
    {
        $columns = [
            'show_in_search_engines' => fn (Blueprint $table) => $table->boolean('show_in_search_engines')->default(true),
            'discoverable_by_contacts' => fn (Blueprint $table) => $table->boolean('discoverable_by_contacts')->default(true),
            // E.164, encrypted (App\Models\User casts); found by its SHA-256 (`phone_hash`).
            'phone' => fn (Blueprint $table) => $table->text('phone')->nullable(),
            'phone_hash' => fn (Blueprint $table) => $table->string('phone_hash', 64)->nullable()->unique(),
            'phone_verified_at' => fn (Blueprint $table) => $table->timestamp('phone_verified_at')->nullable(),
            // SHA-256 of the lower-case address: what an app sends for a contact's address.
            'email_hash' => fn (Blueprint $table) => $table->string('email_hash', 64)->nullable()->index(),
        ];
        foreach ($columns as $name => $add) {
            if (! Schema::hasColumn('users', $name)) {
                Schema::table('users', $add);
            }
        }

        DB::table('users')->whereNull('email_hash')->whereNotNull('email')->orderBy('id')->select(['id', 'email'])
            ->chunkById(500, function ($users) {
                foreach ($users as $user) {
                    DB::table('users')->where('id', $user->id)
                        ->update(['email_hash' => hash('sha256', mb_strtolower(trim((string) $user->email)))]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasIndex('users', ['phone_hash'], 'unique')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropUnique(['phone_hash']));
        }
        if (Schema::hasIndex('users', ['email_hash'])) {
            Schema::table('users', fn (Blueprint $table) => $table->dropIndex(['email_hash']));
        }
        foreach (['email_hash', 'phone_verified_at', 'phone_hash', 'phone', 'discoverable_by_contacts', 'show_in_search_engines'] as $name) {
            if (Schema::hasColumn('users', $name)) {
                Schema::table('users', fn (Blueprint $table) => $table->dropColumn($name));
            }
        }
    }
};
