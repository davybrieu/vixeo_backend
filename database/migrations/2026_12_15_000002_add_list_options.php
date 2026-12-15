<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lists like another app's (developer's request, 15/12/2026): a banner (automatic, or the backdrop
 * of a chosen title), the type of titles it takes (both, TV shows or movies), and « Autoriser les
 * ajouts de tous » (any member who sees it adds titles). Each title remembers who added it.
 * Re-runnable: each column only when it is missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $columns = [
            'title_type' => fn (Blueprint $t) => $t->string('title_type', 8)->default('all'),
            'open_to_all' => fn (Blueprint $t) => $t->boolean('open_to_all')->default(false),
            'banner_item' => fn (Blueprint $t) => $t->string('banner_item', 24)->nullable(),
            'banner_path' => fn (Blueprint $t) => $t->string('banner_path')->nullable(),
        ];
        foreach ($columns as $column => $add) {
            if (! Schema::hasColumn('profile_lists', $column)) {
                Schema::table('profile_lists', $add);
            }
        }
        if (! Schema::hasColumn('profile_list_items', 'added_by')) {
            Schema::table('profile_list_items', function (Blueprint $table) {
                $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('profile_list_items', 'added_by')) {
            Schema::table('profile_list_items', function (Blueprint $table) {
                $table->dropConstrainedForeignId('added_by');
            });
        }
        foreach (['title_type', 'open_to_all', 'banner_item', 'banner_path'] as $column) {
            if (Schema::hasColumn('profile_lists', $column)) {
                Schema::table('profile_lists', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
