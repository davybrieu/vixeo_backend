<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Imports of another app's history (Letterboxd, Trakt, TV Time, Simkl, BetaSeries…, docs/import.md):
 * the file sent, where its import stands and what it brought.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('profile_imports')) {
            return;
        }
        Schema::create('profile_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained('users')->cascadeOnDelete();
            $table->string('source', 32);
            $table->string('status', 16)->default('pending');
            $table->string('file_path', 255)->nullable();
            $table->string('file_name', 255)->nullable();
            $table->json('counts')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['profile_id', 'created_at']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profile_imports');
    }
};
