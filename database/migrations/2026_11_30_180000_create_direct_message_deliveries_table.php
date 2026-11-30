<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a message reached the app of each other member (« Distribué » in the « Infos » of a message,
 * developer's request, 30/11/2026; docs/messagerie.md). Each member keeps the last message
 * delivered to it (`delivered_message_id`), so delivering reads only what came after; the messages
 * sent before this migration have no delivery time (only their reads). Written only through
 * App\Services\Messaging\Conversations. Can be run again after a partial failure.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('direct_message_deliveries')) {
            Schema::create('direct_message_deliveries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('message_id')->constrained('direct_messages')->cascadeOnDelete();
                $table->foreignId('profile_id')->constrained('users')->cascadeOnDelete();
                $table->timestamp('delivered_at');
                $table->unique(['message_id', 'profile_id']);
            });
        }

        if (! Schema::hasColumn('direct_conversation_members', 'delivered_message_id')) {
            Schema::table('direct_conversation_members', function (Blueprint $table) {
                $table->unsignedBigInteger('delivered_message_id')->nullable();
            });
        }

        // The messages already sent: no delivery time is known for them.
        DB::table('direct_conversation_members')->whereNull('delivered_message_id')->update([
            'delivered_message_id' => DB::raw(
                '(select max(direct_messages.id) from direct_messages'
                .' where direct_messages.conversation_id = direct_conversation_members.conversation_id)'
            ),
        ]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('direct_conversation_members', 'delivered_message_id')) {
            Schema::table('direct_conversation_members', function (Blueprint $table) {
                $table->dropColumn('delivered_message_id');
            });
        }
        Schema::dropIfExists('direct_message_deliveries');
    }
};
