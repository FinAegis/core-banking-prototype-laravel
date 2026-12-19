<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Domain\Sepa\Models\SepaPayment;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the customer that the check of a held or frozen payment is taking
 * longer than usual (legal review of 2026-12-18, point S2). It never names
 * the reason of the check (point S1).
 */
class SepaCheckTakingLonger extends Notification
{
    public function __construct(
        public readonly SepaPayment $payment,
    ) {
    }

    /**
     * @return list<string>
     */
    public function via(mixed $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(mixed $notifiable): MailMessage
    {
        $amount = bcdiv((string) $this->payment->amount_cents, '100', 2) . ' ' . $this->payment->currency;

        return (new MailMessage())
            ->subject(__('Your payment is still being checked'))
            ->line(__('We are still checking your payment of :amount from :date. The check is taking longer than usual.', [
                'amount' => $amount,
                'date'   => $this->payment->created_at?->toDateString() ?? '',
            ]))
            ->line(__('You do not need to do anything. We will show the result on the payment page when the check is finished.'))
            ->action(__('Open the payment'), route('wallet.sepa.show', $this->payment->uuid))
            ->line(__('If you have a question, write to us at :email.', ['email' => (string) config('brand.support_email')]));
    }
}
