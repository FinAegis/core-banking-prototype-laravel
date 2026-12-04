<?php

declare(strict_types=1);

namespace App\Domain\CardIssuance\Services;

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\CardDepositAddress;
use App\Domain\CardIssuance\Models\CardFundingAccount;
use App\Domain\CardIssuance\Models\CardTopUp;
use App\Domain\MobilePayment\Enums\ActivityItemType;
use App\Domain\MobilePayment\Models\ActivityFeedItem;
use App\Domain\Wallet\Models\WalletSendRecord;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Ties a wallet send to the card top-up it paid for, so both lists show it
 * (owner report 2026-12-04: a top-up showed nowhere while it was on its way).
 *
 * - The wallet list names a send to the user's own top-up address "Added to
 *   card ending 1234" instead of a bare address.
 * - Card activity starts with the top-ups still moving money, as pending
 *   items, until the card provider's own row replaces them.
 *
 * A send and a top-up are matched by the top-up's deposit address, the
 * network and time (the app creates the top-up, then sends at once); the
 * same amount wins when two top-ups are close. Nothing is stored: a wrong
 * match could only change a label.
 */
final class CardTopUpSends
{
    /** A send belongs to a top-up created at most this long before it. */
    private const MATCH_MINUTES = 90;

    /** Clocks differ by a few seconds between the two rows. */
    private const GRACE_SECONDS = 120;

    /** Top-ups moving money whatever the wallet shows. */
    private const MOVING = [CardTopUp::STATUS_DEPOSIT_RECEIVED, CardTopUp::STATUS_CONVERTING, CardTopUp::STATUS_LOADING];

    /**
     * Labels for the user's wallet sends that topped up a card, by feed item id.
     *
     * @param  iterable<ActivityFeedItem>  $items
     * @return array<string, array{note: string, card_id: ?string}>
     */
    public function labels(int $userId, iterable $items): array
    {
        $sends = collect($items)->filter(fn (ActivityFeedItem $item): bool => (int) $item->user_id === $userId
            && $item->activity_type === ActivityItemType::TRANSFER_OUT
            && is_string($item->to_address) && $item->to_address !== '');
        if ($sends->isEmpty()) {
            return [];
        }

        $earliest = $sends->min(fn (ActivityFeedItem $item): CarbonInterface => $item->occurred_at);
        $latest = $sends->max(fn (ActivityFeedItem $item): CarbonInterface => $item->occurred_at);
        $topups = CardTopUp::query()
            ->where('user_id', $userId)
            ->whereBetween('created_at', [$earliest->copy()->subMinutes(self::MATCH_MINUTES), $latest->copy()->addSeconds(self::GRACE_SECONDS)])
            ->get();
        $addresses = $this->ownAddresses($userId, $topups);

        $labels = [];
        foreach ($sends as $item) {
            $address = self::address((string) $item->to_address);
            if (! isset($addresses[$address])) {
                continue;
            }

            $topup = $this->topUpFor($topups, $address, (string) $item->network, ltrim((string) $item->amount, '-'), $item->occurred_at);
            $card = $topup?->card()->first();
            $labels[(string) $item->id] = [
                'note'    => $card instanceof Card && is_string($card->last4) && $card->last4 !== '' ? "Added to card ending {$card->last4}" : 'Added to your card',
                'card_id' => $card instanceof Card ? (string) $card->id : null,
            ];
        }

        return $labels;
    }

    /**
     * The card's top-ups still on their way, newest first, in the shape of
     * LepoCardTransactionParser items. A top-up waiting for its deposit counts
     * only once the user's wallet sent the money (a link alone is no top-up).
     *
     * @return list<array{id: string, type: string, direction: string, amount: string, currency: string, fee: string, status: string, merchant: null, merchant_country: null, occurred_at: ?string, provider_type: null, related_id: null, local_amount: null, local_currency: null, decline_reason: null, decline_code: null}>
     */
    public function pendingItems(Card $card): array
    {
        $topups = CardTopUp::query()
            ->where('card_id', $card->id)
            ->whereIn('status', [...self::MOVING, CardTopUp::STATUS_AWAITING_DEPOSIT])
            ->orderByDesc('created_at')
            ->get();

        $waiting = $topups->where('status', CardTopUp::STATUS_AWAITING_DEPOSIT);
        $sends = $waiting->isEmpty() ? collect() : WalletSendRecord::query()
            ->where('user_id', $card->user_id)
            ->where('status', '!=', WalletSendRecord::STATUS_FAILED)
            ->where('created_at', '>=', $waiting->min('created_at')?->copy()->subSeconds(self::GRACE_SECONDS))
            ->get(['recipient_address', 'network', 'created_at']);

        $items = [];
        foreach ($topups as $topup) {
            if ($topup->status === CardTopUp::STATUS_AWAITING_DEPOSIT && ! $this->wasSent($topup, $sends)) {
                continue;
            }

            $items[] = [
                'id'               => "topup:{$topup->id}",
                'type'             => 'top_up',
                'direction'        => 'credit',
                'amount'           => self::decimal((string) $topup->amount, 2),
                'currency'         => (string) $topup->asset,
                'fee'              => '0.00',
                'status'           => 'pending',
                'merchant'         => null,
                'merchant_country' => null,
                'occurred_at'      => $topup->created_at?->toIso8601String(),
                'provider_type'    => null,
                'related_id'       => null,
                'local_amount'     => null,
                'local_currency'   => null,
                'decline_reason'   => null,
                'decline_code'     => null,
            ];
        }

        return $items;
    }

    /**
     * The user's own top-up addresses, from the top-ups and the funding accounts.
     *
     * @param  Collection<int, CardTopUp>  $topups
     * @return array<string, true>
     */
    private function ownAddresses(int $userId, Collection $topups): array
    {
        $addresses = [];
        foreach ($topups as $topup) {
            $addresses[self::address((string) $topup->deposit_address)] = true;
        }

        $accounts = CardFundingAccount::query()->where('user_id', $userId)->where('provider', 'lepo')->pluck('id');
        if ($accounts->isNotEmpty()) {
            foreach (CardDepositAddress::query()->whereIn('funding_account_id', $accounts)->pluck('address') as $address) {
                $addresses[self::address((string) $address)] = true;
            }
        }
        unset($addresses['']);

        return $addresses;
    }

    /**
     * @param  Collection<int, CardTopUp>  $topups
     */
    private function topUpFor(Collection $topups, string $address, string $network, string $amount, CarbonInterface $sentAt): ?CardTopUp
    {
        $candidates = $topups->filter(fn (CardTopUp $topup): bool => self::address((string) $topup->deposit_address) === $address
            && strtolower((string) $topup->network) === strtolower($network)
            && $topup->created_at !== null
            && $topup->created_at->betweenIncluded($sentAt->copy()->subMinutes(self::MATCH_MINUTES), $sentAt->copy()->addSeconds(self::GRACE_SECONDS)));

        $sent = self::decimal($amount, 6);
        $sameAmount = $candidates->filter(fn (CardTopUp $topup): bool => $sent !== '0.000000' && bccomp(self::decimal((string) $topup->amount, 6), $sent, 6) === 0);
        $pool = $sameAmount->isNotEmpty() ? $sameAmount : $candidates;

        /** @var CardTopUp|null $nearest */
        $nearest = $pool->sortBy(fn (CardTopUp $topup): float => abs($sentAt->diffInSeconds($topup->created_at, false)))->first();

        return $nearest;
    }

    /**
     * @param  Collection<int, WalletSendRecord>  $sends
     */
    private function wasSent(CardTopUp $topup, Collection $sends): bool
    {
        $address = self::address((string) $topup->deposit_address);
        $from = $topup->created_at?->copy()->subSeconds(self::GRACE_SECONDS);

        return $address !== '' && $from !== null && $sends->contains(fn (WalletSendRecord $send): bool => self::address((string) $send->recipient_address) === $address
            && strtolower((string) $send->network) === strtolower((string) $topup->network)
            && $send->created_at !== null && $send->created_at->greaterThanOrEqualTo($from));
    }

    /**
     * A positive decimal string with the given scale; anything else is zero.
     *
     * @return numeric-string
     */
    private static function decimal(string $value, int $scale): string
    {
        $value = trim($value);

        return is_numeric($value) ? bcadd($value, '0', $scale) : bcadd('0', '0', $scale);
    }

    /**
     * EVM addresses compare without case; the top-up networks are all EVM.
     */
    private static function address(string $address): string
    {
        $address = trim($address);

        return str_starts_with($address, '0x') || str_starts_with($address, '0X') ? strtolower($address) : $address;
    }
}
