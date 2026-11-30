<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A J'aime on a comment of a title (App\Services\Social\TitleComments). */
class TitleCommentLike extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    /** @return BelongsTo<TitleComment, $this> */
    public function comment(): BelongsTo
    {
        return $this->belongsTo(TitleComment::class, 'title_comment_id');
    }
}
