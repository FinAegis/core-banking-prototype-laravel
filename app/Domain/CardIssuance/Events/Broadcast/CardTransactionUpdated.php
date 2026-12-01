<?php

declare(strict_types=1);

namespace App\Domain\CardIssuance\Events\Broadcast;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A card transaction was made or changed at the provider (a payment, its fee,
 * a decline, a reversal). Delivered on the user's private channel as
 * `card.transaction.updated`. `transaction` has the same shape as one item of
 * GET /api/v1/cards/issued/{card}/transactions; `balance_cents` is the card's
 * balance after it, as last read from the provider.
 */
final class CardTransactionUpdated implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    /**
     * @param  array<string, mixed>  $transaction
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $cardId,
        public readonly array $transaction,
        public readonly ?int $balanceCents,
    ) {
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("user.{$this->userId}")];
    }

    public function broadcastAs(): string
    {
        return 'card.transaction.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'card_id'       => $this->cardId,
            'balance_cents' => $this->balanceCents,
            'transaction'   => $this->transaction,
        ];
    }

    public function broadcastWhen(): bool
    {
        return (bool) config('websocket.enabled', true);
    }
}
