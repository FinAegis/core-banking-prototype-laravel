<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Events;

use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Support\SepaPaymentPresenter;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells the owner's app that a SEPA payment changed state. The payload has
 * the same shape as the API's payment JSON.
 */
final class SepaPaymentUpdated implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;

    /** @var array<string, string|null> */
    public readonly array $payment;

    public readonly int $userId;

    public function __construct(SepaPayment $payment)
    {
        $this->payment = SepaPaymentPresenter::toArray($payment);
        $this->userId = (int) $payment->user_id;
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
        return 'sepa.payment.updated';
    }

    /** @return array<string, string|null> */
    public function broadcastWith(): array
    {
        return $this->payment;
    }
}
