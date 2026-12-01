<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A comment a profile hid for itself (« Masquer le commentaire », docs/social.md): left out of the
 * comments it reads, not of the others'.
 */
class TitleCommentHide extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['profile_id' => 'integer', 'title_comment_id' => 'integer'];
    }
}
