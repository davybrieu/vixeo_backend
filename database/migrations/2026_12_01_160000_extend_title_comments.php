<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Comments as in Bingers (developer's request, 01/12/2026; docs/social.md): the same comments for a
 * title and for a review, with a photo or a GIF, a translation into French, and « Masquer le
 * commentaire » for the one who reads.
 *
 * - `title_comments.tmdb_rating_id`: a comment on a review (its title's `media_type` / `tmdb_id`
 *   kept with it); null: a comment on the title itself.
 * - `attachment`: a photo (`comment-photos/…`) or a GIF from GIPHY, with its size.
 * - `language` / `translation`: the language DeepL detected (`en`…) and the French text, when the
 *   comment isn't in French.
 * - `title_comment_hides`: comments a profile hid for itself.
 *
 * The comments of reviews written before (`social_comments.tmdb_rating_id`) move to
 * `title_comments`, their notifications and reports with them: one comment at a time, so the
 * migration can run again after a failure (those moved are no longer in `social_comments`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('title_comments', 'tmdb_rating_id')) {
            Schema::table('title_comments', function (Blueprint $table) {
                $table->foreignId('tmdb_rating_id')->nullable()->constrained('tmdb_ratings')->cascadeOnDelete();
            });
        }
        if (! Schema::hasColumn('title_comments', 'attachment')) {
            Schema::table('title_comments', function (Blueprint $table) {
                $table->json('attachment')->nullable();
            });
        }
        if (! Schema::hasColumn('title_comments', 'language')) {
            Schema::table('title_comments', function (Blueprint $table) {
                $table->string('language', 8)->nullable();
                $table->text('translation')->nullable();
            });
        }

        if (! Schema::hasTable('title_comment_hides')) {
            Schema::create('title_comment_hides', function (Blueprint $table) {
                $table->id();
                $table->foreignId('profile_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('title_comment_id')->constrained('title_comments')->cascadeOnDelete();
                $table->timestamp('created_at')->nullable();
                $table->unique(['profile_id', 'title_comment_id']);
            });
        }

        $this->moveReviewComments();
    }

    public function down(): void
    {
        Schema::dropIfExists('title_comment_hides');
        foreach (['translation', 'language', 'attachment'] as $column) {
            if (Schema::hasColumn('title_comments', $column)) {
                Schema::table('title_comments', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
        if (Schema::hasColumn('title_comments', 'tmdb_rating_id')) {
            Schema::table('title_comments', fn (Blueprint $table) => $table->dropConstrainedForeignId('tmdb_rating_id'));
        }
    }

    /** The comments of reviews, from `social_comments` to `title_comments`. */
    private function moveReviewComments(): void
    {
        if (! Schema::hasTable('social_comments')) {
            return;
        }
        $rows = DB::table('social_comments')
            ->join('tmdb_ratings', 'tmdb_ratings.id', '=', 'social_comments.tmdb_rating_id')
            ->whereNotNull('social_comments.tmdb_rating_id')
            ->orderBy('social_comments.id')
            ->select([
                'social_comments.*',
                'tmdb_ratings.type as rating_type',
                'tmdb_ratings.tmdb_id as rating_tmdb_id',
                'tmdb_ratings.title as rating_title',
            ])
            ->lazyById(200, 'social_comments.id', 'id');

        foreach ($rows as $row) {
            DB::transaction(function () use ($row) {
                $id = DB::table('title_comments')->insertGetId([
                    'profile_id' => $row->profile_id,
                    'media_type' => $row->rating_type === 'movie' ? 'movie' : 'tv',
                    'tmdb_id' => $row->rating_tmdb_id,
                    'tmdb_rating_id' => $row->tmdb_rating_id,
                    'parent_id' => null,
                    'title' => $row->rating_title === null || $row->rating_title === '' ? null : mb_substr((string) $row->rating_title, 0, 255),
                    'body' => $row->body,
                    'contains_spoilers' => $row->contains_spoilers,
                    'likes_count' => 0,
                    'replies_count' => 0,
                    'hidden_at' => $row->hidden_at,
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at,
                ]);
                DB::table('social_notifications')->where('social_comment_id', $row->id)
                    ->update(['title_comment_id' => $id, 'social_comment_id' => null]);
                DB::table('reports')->where('subject_type', 'comment')->where('subject_id', $row->id)
                    ->update(['subject_type' => 'title_comment', 'subject_id' => $id]);
                DB::table('social_comments')->where('id', $row->id)->delete();
            });
        }
    }
};
