<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\CardIssuance\Models\CardTopUp;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Finds the card top-up a wallet send pays for, so the send quote and the
 * prepared operation carry the Zelta fee stored on it (pricing phase 2).
 * Only the person's own top-up that still waits for its deposit matches:
 * same deposit address (any letter case), network, asset and amount, with a
 * fee above zero. The fee is never recomputed here.
 */
final class TopUpFeeForSend
{
    public function __construct(private readonly TopUpFeeSwitch $switch)
    {
    }

    public function forRecipient(User $user, string $network, string $asset, string $to, string $amount): ?CardTopUp
    {
        // A plain decimal only: is_numeric() also takes "1e3", which bcmath refuses.
        if (! is_numeric($amount) || preg_match('/^\d+(\.\d+)?$/', $amount) !== 1 || preg_match('/^0x[0-9a-fA-F]{40}$/', $to) !== 1) {
            return null;
        }

        $amount = bcadd($amount, '0', 6);

        return CardTopUp::query()
            ->where('user_id', $user->id)
            ->where('status', CardTopUp::STATUS_AWAITING_DEPOSIT)
            ->where('network', strtolower($network))
            ->where('asset', strtoupper($asset))
            ->whereRaw('LOWER(deposit_address) = ?', [strtolower($to)])
            ->where('zelta_fee_cents', '>', 0)
            ->whereNotNull('zelta_fee_wallet')
            ->orderByDesc('created_at')
            ->get()
            ->first(static function (CardTopUp $topup) use ($amount): bool {
                $stored = (string) $topup->amount;

                return is_numeric($stored) && bccomp(bcadd($stored, '0', 6), $amount, 6) === 0;
            });
    }

    /**
     * The quote's fee lines: Zelta pays the network fee, and the service
     * fee is Zelta's stored fee when this build can show it.
     *
     * @return array{fees: list<array<string, mixed>>, fee: numeric-string}
     */
    public function quoteFees(Request $request, User $user, string $network, string $asset, string $to, string $amount): array
    {
        $fees = [['kind' => 'network', 'paid_by' => 'zelta']];

        $topup = ClientCapabilities::fromRequest($request)->has(ClientCapabilities::TOPUP_FEE_V1)
            ? $this->forRecipient($user, $network, $asset, $to, $amount)
            : null;

        if ($topup === null || $this->switch->feeWallet() === null) {
            return ['fees' => $fees, 'fee' => '0'];
        }

        $fee = bcdiv((string) $topup->zelta_fee_cents, '100', 2);
        $fees[] = ['kind' => 'service', 'amount' => $fee, 'asset' => $topup->asset, 'to' => (string) $topup->zelta_fee_wallet, 'waived' => false];

        return ['fees' => $fees, 'fee' => $fee];
    }
}
