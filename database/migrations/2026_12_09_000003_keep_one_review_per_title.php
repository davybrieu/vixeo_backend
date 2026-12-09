<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One review per member and title (developer's request, 09/12/2026): of several comments with a
 * rating on the same title by the same member, the most recent keeps it; the others become comments
 * without a review, deleted when nothing is left of them (no text, photo, GIF nor reply). Run again
 * after a failure: nothing left to do.
 */
return new class extends Migration
{
    public function up(): void
    {
        $groups = DB::table('title_comments')->select('profile_id', 'media_type', 'tmdb_id')
            ->whereNull('parent_id')->whereNull('tmdb_rating_id')->whereNotNull('rating')
            ->groupBy('profile_id', 'media_type', 'tmdb_id')->havingRaw('count(*) > 1')->get();
        foreach ($groups as $group) {
            $older = DB::table('title_comments')->where('profile_id', $group->profile_id)
                ->where('media_type', $group->media_type)->where('tmdb_id', $group->tmdb_id)
                ->whereNull('parent_id')->whereNull('tmdb_rating_id')->whereNotNull('rating')
                ->orderByDesc('id')->pluck('id')->slice(1)->all();
            DB::table('title_comments')->whereIn('id', $older)->update(['rating' => null]);
            DB::table('title_comments')->whereIn('id', $older)->where('body', '')->whereNull('attachment')
                ->where('replies_count', 0)->delete();
        }
    }

    public function down(): void
    {
        // The ratings taken away are not given back.
    }
};
