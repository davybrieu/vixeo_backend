<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comments on a movie or a TV show, as on Twitter (developer's request, 30/11/2026; docs/social.md):
 * a comment on the title, replies to any comment (`parent_id`), J'aime. Written only through
 * App\Services\Social\TitleComments. Their notifications point to them (`title_comment_id`) and
 * go away with them; they can be reported (`reports.subject_type` widened for `title_comment`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('title_comments')) {
            Schema::create('title_comments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('profile_id')->constrained('users')->cascadeOnDelete();
                /** `movie` or `tv`. */
                $table->string('media_type', 10);
                $table->unsignedInteger('tmdb_id');
                /** The comment it answers; null: a comment on the title itself. */
                $table->foreignId('parent_id')->nullable()->constrained('title_comments')->cascadeOnDelete();
                /** The title's name when the comment was written (notifications, export, moderation). */
                $table->string('title')->nullable();
                $table->text('body');
                $table->boolean('contains_spoilers')->default(false);
                $table->unsignedInteger('likes_count')->default(0);
                $table->unsignedInteger('replies_count')->default(0);
                /** Hidden by the moderation (docs/moderation.md). */
                $table->timestamp('hidden_at')->nullable();
                $table->timestamps();
                $table->index(['media_type', 'tmdb_id', 'parent_id']);
            });
        }

        if (! Schema::hasTable('title_comment_likes')) {
            Schema::create('title_comment_likes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('title_comment_id')->constrained('title_comments')->cascadeOnDelete();
                $table->foreignId('profile_id')->constrained('users')->cascadeOnDelete();
                $table->timestamp('created_at')->nullable();
                $table->unique(['title_comment_id', 'profile_id']);
            });
        }

        // `title_comment` (13 characters) can be reported: the column held 10.
        if (Schema::hasTable('reports')) {
            Schema::table('reports', function (Blueprint $table) {
                $table->string('subject_type', 20)->change();
            });
        }

        if (Schema::hasTable('social_notifications') && ! Schema::hasColumn('social_notifications', 'title_comment_id')) {
            Schema::table('social_notifications', function (Blueprint $table) {
                $table->foreignId('title_comment_id')->nullable()->constrained('title_comments')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('social_notifications', 'title_comment_id')) {
            Schema::table('social_notifications', function (Blueprint $table) {
                $table->dropConstrainedForeignId('title_comment_id');
            });
        }
        Schema::dropIfExists('title_comment_likes');
        Schema::dropIfExists('title_comments');
    }
};
