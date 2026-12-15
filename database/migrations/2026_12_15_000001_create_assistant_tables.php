<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * « Assistants IA (MCP) » (developer's request, 15/12/2026; docs/assistants-ia.md): the AI
 * assistants (Claude, ChatGPT, Le Chat…) that registered as OAuth clients, and the accounts
 * connected to them. Run again after a failure: tables already there are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('oauth_clients')) {
            Schema::create('oauth_clients', function (Blueprint $table) {
                // « vxc_… », given at the registration (RFC 7591).
                $table->string('id', 64)->primary();
                $table->string('name', 120);
                $table->json('redirect_uris');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('assistant_connections')) {
            Schema::create('assistant_connections', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('client_id', 64);
                $table->foreign('client_id')->references('id')->on('oauth_clients')->cascadeOnDelete();
                // SHA-256 of the tokens, never the tokens.
                $table->string('access_token_hash', 64)->unique();
                $table->timestamp('access_expires_at');
                $table->string('refresh_token_hash', 64)->unique();
                $table->timestamp('refresh_expires_at');
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_connections');
        Schema::dropIfExists('oauth_clients');
    }
};
