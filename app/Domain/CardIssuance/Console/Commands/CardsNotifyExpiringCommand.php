<?php

declare(strict_types=1);

namespace App\Domain\CardIssuance\Console\Commands;

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Services\CardPushNotifications;
use Illuminate\Console\Command;

/**
 * Daily: tells the owner of each open card that expires within 30 days, once
 * per card. It reads only our own card rows.
 */
final class CardsNotifyExpiringCommand extends Command
{
    private const DAYS_AHEAD = 30;

    protected $signature = 'cards:notify-expiring';

    protected $description = 'Tell card owners whose card expires within 30 days';

    public function handle(CardPushNotifications $pushes): int
    {
        $notified = 0;

        Card::query()
            ->where('issuer', 'lepo')
            ->whereIn('status', [Card::STATUS_ACTIVE, Card::STATUS_FROZEN])
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->where('expires_at', '<=', now()->addDays(self::DAYS_AHEAD))
            ->orderBy('id')
            ->each(function (Card $card) use ($pushes, &$notified): void {
                $pushes->cardExpiring($card);
                $notified++;
            });

        $this->line("Checked {$notified} card(s) that expire within " . self::DAYS_AHEAD . ' days.');

        return self::SUCCESS;
    }
}
