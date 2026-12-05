<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('cinemas', 'image_url')) {
            Schema::table('cinemas', function (Blueprint $table) {
                $table->string('image_url', 1000)->nullable()->after('website');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('cinemas', 'image_url')) {
            Schema::table('cinemas', function (Blueprint $table) {
                $table->dropColumn('image_url');
            });
        }
    }
};
