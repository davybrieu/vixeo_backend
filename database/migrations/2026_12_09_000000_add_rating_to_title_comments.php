<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * « Commentaires et avis » (developer's request, 09/12/2026): a comment on a title may carry its
 * author's rating (0.5 to 10), filtered and sorted by the apps.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('title_comments', 'rating')) {
            Schema::table('title_comments', function (Blueprint $table) {
                $table->decimal('rating', 3, 1)->nullable()->after('contains_spoilers');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('title_comments', 'rating')) {
            Schema::table('title_comments', function (Blueprint $table) {
                $table->dropColumn('rating');
            });
        }
    }
};
