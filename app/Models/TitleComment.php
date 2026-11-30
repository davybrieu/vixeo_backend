<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A comment on a movie or a TV show, or a reply to one (`parent_id`), as on Twitter
 * (docs/social.md). Written only through App\Services\Social\TitleComments.
 */
class TitleComment extends Model
{
    public const MAX_BODY = 500;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tmdb_id' => 'integer',
            'parent_id' => 'integer',
            'likes_count' => 'integer',
            'replies_count' => 'integer',
            'contains_spoilers' => 'boolean',
            'hidden_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Profile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }

    /** @return BelongsTo<TitleComment, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<TitleComment, $this> */
    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<TitleCommentLike, $this> */
    public function likes(): HasMany
    {
        return $this->hasMany(TitleCommentLike::class);
    }
}
