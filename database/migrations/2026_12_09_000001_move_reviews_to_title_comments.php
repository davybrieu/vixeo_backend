<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * « Commentaires et avis » replace the former reviews (developer's request, 09/12/2026): each
 * review of a movie or a TV show becomes a comment on the title with its rating (its text, maybe
 * empty), dated when it was rated. Run again after a failure: a review already moved is skipped.
 */
return new class extends Migration
{
    public function up(): void
    {
        $spoilers = Schema::hasColumn('tmdb_ratings', 'contains_spoilers');
        $hidden = Schema::hasColumn('tmdb_ratings', 'hidden_at');
        DB::table('tmdb_ratings')->whereIn('type', ['movie', 'tv'])->orderBy('id')->chunkById(500, function ($ratings) use ($spoilers, $hidden) {
            foreach ($ratings as $rating) {
                $exists = DB::table('title_comments')->where('profile_id', $rating->profile_id)
                    ->where('media_type', $rating->type)->where('tmdb_id', $rating->tmdb_id)
                    ->whereNull('parent_id')->whereNull('tmdb_rating_id')->whereNotNull('rating')
                    ->where('created_at', $rating->rated_at)->exists();
                if ($exists) {
                    continue;
                }
                DB::table('title_comments')->insert([
                    'profile_id' => $rating->profile_id,
                    'media_type' => $rating->type,
                    'tmdb_id' => $rating->tmdb_id,
                    'title' => $rating->title === '' ? null : mb_substr((string) $rating->title, 0, 255),
                    'body' => trim((string) ($rating->comment ?? '')),
                    'contains_spoilers' => $spoilers ? (bool) $rating->contains_spoilers : false,
                    'rating' => $rating->value,
                    'hidden_at' => $hidden ? $rating->hidden_at : null,
                    'created_at' => $rating->rated_at,
                    'updated_at' => $rating->rated_at,
                ]);
            }
        });
    }

    public function down(): void
    {
        // The comments stay: they may have replies and J'aime since.
    }
};
