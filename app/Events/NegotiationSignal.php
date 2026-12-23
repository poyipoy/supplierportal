<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Compact header-only realtime invalidation signal (§5.4) broadcast over each
 * eligible recipient's existing authenticated User private channel.
 */
class NegotiationSignal implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly int $recipientUserId,
        public readonly string $conversationHash,
        public readonly ?string $negotiationHash,
        public readonly ?int $lastMessageId,
        public readonly ?int $offerVersion,
        public readonly ?string $status,
        public readonly string $occurredAt,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('App.Models.User.'.$this->recipientUserId),
        ];
    }

    public function broadcastAs(): string
    {
        return 'negotiation.signal';
    }

    /**
     * Strictly §5.4 fields only: zero body, price, or actor/supplier names.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'v' => 1,
            'conversation' => $this->conversationHash,
            'negotiation' => $this->negotiationHash,
            'last_message_id' => $this->lastMessageId,
            'offer_version' => $this->offerVersion,
            'status' => $this->status,
            'occurred_at' => $this->occurredAt,
        ];
    }
}

