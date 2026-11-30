<?php

namespace App\Http\Resources\V1\Messages;

use App\Services\Messaging\MessageReceipt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Another member of the conversation, and when a message reached its app and when it read it (the
 * « Infos » of a message).
 *
 * @mixin MessageReceipt
 */
class MessageReceiptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            ...(new ChatMemberResource($this->member))->toArray($request),
            /**
             * When the message reached the member's app (ISO 8601, with the time zone); null: not
             * yet, or not known (sent before the deliveries were kept, and not read).
             */
            'delivered_at' => $this->deliveredAt?->toIso8601String(),
            /** When the member read it (ISO 8601, with the time zone); null: not yet. */
            'read_at' => $this->readAt?->toIso8601String(),
        ];
    }
}
