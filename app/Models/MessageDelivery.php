<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A message that reached the app of a member of its conversation (« Distribué » in the « Infos » of
 * a message, docs/messagerie.md).
 *
 * @property int $message_id
 * @property int $profile_id
 * @property Carbon $delivered_at
 */
class MessageDelivery extends Model
{
    public $timestamps = false;

    protected $table = 'direct_message_deliveries';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['delivered_at' => 'datetime'];
    }
}
