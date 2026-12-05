<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cinemas, their films and their showtimes, imported from MesSéances by `cinemas:sync-messeances`.
 * `api_cinema_states` is retained here only for upgrade compatibility; a later migration drops it.
 * No foreign key: a showtime can arrive before its cinema. Each table is created only when it is
 * missing, so the migration can run again after a failure.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cinemas')) {
            Schema::create('cinemas', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->string('slug', 191)->nullable();
                $table->string('name');
                $table->string('address')->nullable();
                $table->string('city', 191)->nullable();
                $table->string('postal_code', 16)->nullable();
                $table->string('department', 64)->nullable();
                $table->string('region', 128)->nullable();
                $table->string('country', 2)->nullable();
                $table->string('timezone', 64)->nullable();
                $table->decimal('lat', 10, 7)->nullable();
                $table->decimal('lng', 10, 7)->nullable();
                $table->string('website', 500)->nullable();
                $table->unsignedSmallInteger('screens')->nullable();
                $table->boolean('art_et_essai')->nullable();
                $table->string('ticketing_url', 1000)->nullable();
                $table->boolean('active')->default(true);
                $table->timestamp('programme_checked_at')->nullable();
                // Its logo (App\Services\Cinemas\CinemaLogos): the file, and when it was looked for.
                $table->string('logo_path')->nullable();
                $table->timestamp('logo_checked_at')->nullable();
                $table->timestamps();

                $table->index(['lat', 'lng']);
            });
        }

        if (! Schema::hasTable('cinema_movies')) {
            Schema::create('cinema_movies', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->string('title');
                $table->string('original_title')->nullable();
                $table->unsignedSmallInteger('year')->nullable();
                $table->unsignedSmallInteger('duration_min')->nullable();
                $table->string('director', 500)->nullable();
                $table->string('poster_url', 1000)->nullable();
                $table->unsignedInteger('tmdb_id')->nullable()->index();
                $table->string('allocine_id', 32)->nullable();
                $table->text('genres')->nullable();
                $table->unsignedTinyInteger('min_age')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('cinema_showtimes')) {
            Schema::create('cinema_showtimes', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->string('cinema_id', 64);
                $table->string('movie_id', 64)->index();
                // The cinema's wall-clock time (its timezone), as API Cinéma gives it.
                $table->dateTime('starts_at');
                $table->string('version', 8);
                $table->string('audio_language', 8)->nullable();
                $table->string('subtitle_language', 8)->nullable();
                $table->string('format', 12);
                $table->boolean('is_3d')->default(false);
                $table->string('room', 100)->nullable();
                $table->string('booking_url', 1000)->nullable();
                // API Cinéma's `updatedAt`, and the full walk that saw it last.
                $table->string('source_updated_at', 40)->nullable();
                $table->unsignedInteger('walk')->default(0);
                $table->timestamps();

                $table->index(['cinema_id', 'starts_at']);
                $table->index('starts_at');
            });
        }

        if (! Schema::hasTable('api_cinema_states')) {
            Schema::create('api_cinema_states', function (Blueprint $table) {
                $table->string('key', 64)->primary();
                $table->text('value');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('api_cinema_states');
        Schema::dropIfExists('cinema_showtimes');
        Schema::dropIfExists('cinema_movies');
        Schema::dropIfExists('cinemas');
    }
};
