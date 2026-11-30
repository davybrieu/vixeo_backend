<?php

namespace App\Services\Messaging;

use App\Models\ConversationMember;
use Illuminate\Support\Carbon;

/**
 * When a message reached the app of another member of its conversation and when that member read
 * it (the « Infos » of a message, docs/messagerie.md). Null: not yet, or not known (a message sent
 * before the deliveries were kept has no delivery time unless it was read).
 */
final class MessageReceipt
{
    public function __construct(
        public readonly ConversationMember $member,
        public readonly ?Carbon $deliveredAt,
        public readonly ?Carbon $readAt,
    ) {}
}
