<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An AI assistant registered as an OAuth client (RFC 7591, docs/assistants-ia.md).
 * Written only by App\Services\Assistants\OAuthServer.
 */
class OAuthClient extends Model
{
    protected $table = 'oauth_clients';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['redirect_uris' => 'array'];
    }
}
