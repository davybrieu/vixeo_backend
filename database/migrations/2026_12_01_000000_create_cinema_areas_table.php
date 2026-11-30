<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The places whose showtimes `cinemas:sync` copies (docs/cinemas.md, scope `nearby`): the points
 * the apps looked for cinemas around, on a grid of about 2 km, never linked to an account; with
 * the walk of their showtimes in progress (its number, its days, API Cinéma's cursor). Created
 * only when missing, so the migration can run again after a failure.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cinema_areas')) {
            return;
        }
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

    public function down(): void
    {
        Schema::dropIfExists('cinema_areas');
    }
};
