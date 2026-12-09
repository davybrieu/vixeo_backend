<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A review's title year and genres (« Mes avis » filtered and sorted by them, developer's request,
 * 09/12/2026), kept from TMDb's cache when the member's reviews are read. Run again after a
 * failure: only what is missing is added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('title_comments', function (Blueprint $table) {
            if (! Schema::hasColumn('title_comments', 'title_year')) {
                $table->unsignedSmallInteger('title_year')->nullable();
            }
            if (! Schema::hasColumn('title_comments', 'title_genres')) {
                /** `|Action|Drame|`; empty: TMDb gave none; null: not asked yet. */
                $table->string('title_genres', 500)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('title_comments', function (Blueprint $table) {
            foreach (['title_year', 'title_genres'] as $column) {
                if (Schema::hasColumn('title_comments', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
