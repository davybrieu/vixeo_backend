<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Remove the old API Cinéma snapshot so stale sessions cannot appear beside MesSéances.
        DB::table('cinema_showtimes')->delete();
        DB::table('cinema_movies')->delete();
        DB::table('cinemas')->delete();
        Schema::dropIfExists('cinema_areas');
        Schema::dropIfExists('api_cinema_states');
    }

    public function down(): void
    {
        if (! Schema::hasTable('api_cinema_states')) {
            Schema::create('api_cinema_states', function (Blueprint $table) {
                $table->string('key', 64)->primary();
                $table->text('value');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('cinema_areas')) {
            Schema::create('cinema_areas', function (Blueprint $table) {
                $table->id();
                $table->decimal('lat', 10, 7);
                $table->decimal('lng', 10, 7);
                $table->timestamp('requested_at')->nullable();
                $table->timestamp('cinemas_checked_at')->nullable();
                $table->unsignedInteger('cinemas_offset')->default(0);
                $table->unsignedBigInteger('walk')->nullable();
                $table->string('walk_from', 20)->nullable();
                $table->string('walk_to', 20)->nullable();
                $table->text('cursor')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->unique(['lat', 'lng']);
                $table->index('requested_at');
            });
        }
    }
};
