<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use App\Domain\Mobile\Models\MobilePushNotification;
use App\Domain\Mobile\Services\PushNotificationService;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Conversion\ConversionActivity;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Phone notifications for the wallet: a send or conversion that failed after
 * the person left the screen, and a finished conversion. Each is sent once
 * per send record. A push that cannot be sent never stops the send flow.
 */
final class WalletPushNotifications
{
    public const FAILED_TYPE = MobilePushNotification::TYPE_TRANSACTION_FAILED;

    public const CONVERTED_TYPE = MobilePushNotification::TYPE_TRANSACTION_CONVERTED;

    public function __construct(private readonly PushNotificationService $push)
    {
    }

    /**
     * A send that was submitted and then failed. A failure while the person
     * is still on the send screen is shown there, so it is not pushed.
     */
    public function sendFailed(WalletSendRecord $record): void
    {
        $amount = self::amount($record->amount);
        if ($amount === null) {
            return;
        }

        [$title, $body] = ConversionActivity::isConversion($record)
            ? ['Your conversion did not go through', "{$amount} " . self::asset($record->asset) . ' was not changed. The money is still in your wallet.']
            : ['Your payment did not go through', "{$amount} " . self::asset($record->asset) . ' was not sent. The money is still in your wallet.'];

        $this->sendOnce($record, self::FAILED_TYPE, $title, $body);
    }

    /**
     * A confirmed conversion, with the amount received.
     */
    public function conversionDone(WalletSendRecord $record, string $received): void
    {
        $from = self::amount($record->amount);
        $to = self::amount($received);
        if ($from === null || $to === null) {
            return;
        }

        $metadata = is_array($record->metadata) ? $record->metadata : [];
        $receiveAsset = self::asset((string) ($metadata['receive_asset'] ?? 'USDC'));

        $this->sendOnce(
            $record,
            self::CONVERTED_TYPE,
            'Conversion done',
            "{$from} " . self::asset($record->asset) . " was changed to {$to} {$receiveAsset}.",
        );
    }

    private function sendOnce(WalletSendRecord $record, string $type, string $title, string $body): void
    {
        $user = User::query()->find($record->user_id);
        if (! $user instanceof User) {
            return;
        }

        if (! Cache::add("wallet:push:{$type}:{$record->public_id}", 1, now()->addDays(2))) {
            return;
        }

        $sent = MobilePushNotification::query()
            ->where('user_id', $user->id)
            ->where('notification_type', $type)
            ->toBase()
            ->where('data->intent_id', $record->public_id)
            ->exists();
        if ($sent) {
            return;
        }

        try {
            $this->push->sendToUser($user, $type, $title, $body, ['type' => $type, 'intent_id' => (string) $record->public_id]);
        } catch (Throwable) {
            // Never stops the send flow.
        }
    }

    /**
     * Two decimals, or null for anything that is not a positive number.
     */
    private static function amount(mixed $value): ?string
    {
        if (! is_string($value) || ! is_numeric($value)) {
            return null;
        }

        $amount = bcadd($value, '0', 2);

        return bccomp($amount, '0', 2) === 1 ? $amount : null;
    }

    private static function asset(string $asset): string
    {
        return strtoupper($asset) === 'PUSD' ? 'pUSD' : strtoupper($asset);
    }
}
