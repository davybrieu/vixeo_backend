<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Views of a comment, as on Twitter (developer's request, 09/12/2026): how many times others were
 * shown it (in a list of comments or its thread).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('title_comments', 'views_count')) {
            Schema::table('title_comments', function (Blueprint $table) {
                $table->unsignedInteger('views_count')->default(0)->after('replies_count');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('title_comments', 'views_count')) {
            Schema::table('title_comments', function (Blueprint $table) {
                $table->dropColumn('views_count');
            });
        }
    }
};
