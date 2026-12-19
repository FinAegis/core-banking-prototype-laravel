<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A page to the SEPA on-call address (legal review of 2026-12-18, point S7).
 * The institution's paging tool turns the email into an alert. It names no
 * customer and no list entry: it says what happened and where to look.
 */
class SepaOnCallPage extends Notification
{
    public function __construct(
        public readonly string $text,
        public readonly string $link,
    ) {
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject('A SEPA sanctions task needs action now')
            ->line($this->text)
            ->action('Open the admin page', $this->link);
    }
}
