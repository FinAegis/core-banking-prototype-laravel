<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services\Conversion;

use App\Domain\MobilePayment\Enums\ActivityItemType;
use App\Domain\MobilePayment\Models\ActivityFeedItem;
use App\Domain\Relayer\Enums\SupportedNetwork;
use App\Domain\Relayer\Services\EthRpcClient;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\EvmTransactionProcessor;
use App\Domain\Wallet\Services\WalletPushNotifications;
use Throwable;

/**
 * The activity row of a confirmed token conversion: "Converted 10 pUSD to
 * 9.999329 USDC". Keyed like every EVM row (evm_tx + transaction), so the
 * row written at confirmation and the one the deposit webhook would write
 * for the incoming USDC are the same row, never two.
 */
final class ConversionActivity
{
    private const TRANSFER_TOPIC = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    public function __construct(
        private readonly EthRpcClient $rpc,
        private readonly WalletPushNotifications $pushes,
    ) {
    }

    public static function isConversion(WalletSendRecord $record): bool
    {
        return ($record->metadata['kind'] ?? null) === 'conversion';
    }

    /**
     * The one activity row of a conversion, keyed by its send record like a
     * send: the estimate while it runs, the USDC received once it is known.
     */
    public static function project(WalletSendRecord $record): ActivityFeedItem
    {
        $metadata = is_array($record->metadata) ? $record->metadata : [];
        $txHash = $record->tx_hash !== null ? strtolower($record->tx_hash) : null;

        return ActivityFeedItem::updateOrCreate(
            ['reference_type' => WalletSendRecord::class, 'reference_id' => $record->id],
            [
                'user_id'       => $record->user_id,
                'activity_type' => ActivityItemType::CONVERSION,
                'amount'        => (string) ($metadata['received'] ?? $metadata['estimated_receive'] ?? '0'),
                'asset'         => (string) ($metadata['receive_asset'] ?? 'USDC'),
                'network'       => $record->network,
                'status'        => $record->status,
                'protected'     => false,
                'from_address'  => null,
                'to_address'    => null,
                'occurred_at'   => $record->created_at ?? now(),
                'metadata'      => ['intent_id' => $record->public_id, 'tx_hash' => $txHash, 'from_asset' => 'pUSD', 'from_amount' => (string) $record->amount],
            ],
        );
    }

    /**
     * Once confirmed: store the USDC received (from the receipt, or what the
     * caller saw arrive) and show it on the row. A receive row the deposit
     * webhook may have written for the same transaction is removed.
     *
     * @param  string|null  $received  USDC received, when the caller knows it
     */
    public function record(WalletSendRecord $record, ?string $received = null): ?ActivityFeedItem
    {
        $txHash = strtolower((string) $record->tx_hash);
        if (! self::isConversion($record) || $record->status !== WalletSendRecord::STATUS_CONFIRMED || $txHash === '') {
            return null;
        }

        $metadata = is_array($record->metadata) ? $record->metadata : [];
        $received ??= $metadata['received'] ?? $this->receivedFromReceipt($record) ?? (string) ($metadata['min_receive'] ?? '0');
        if (($metadata['received'] ?? null) !== $received) {
            // Metadata only: the observer re-projects on status or hash.
            $record->forceFill(['metadata' => ['received' => $received] + $metadata])->saveQuietly();
        }

        ActivityFeedItem::query()
            ->where(['reference_type' => 'evm_tx', 'reference_id' => EvmTransactionProcessor::txHashToReferenceId($record->network, $txHash), 'user_id' => $record->user_id])
            ->delete();

        $item = self::project($record);
        $this->pushes->conversionDone($record, (string) $received);

        return $item;
    }

    /**
     * USDC transferred to the user's account in the conversion transaction,
     * from the receipt; null when it cannot be read.
     */
    private function receivedFromReceipt(WalletSendRecord $record): ?string
    {
        $network = SupportedNetwork::tryFrom($record->network);
        if ($network === null) {
            return null;
        }

        try {
            $receipt = $this->rpc->call($network, 'eth_getTransactionReceipt', [$record->tx_hash]);
        } catch (Throwable) {
            return null;
        }

        $logs = is_array($receipt) && is_array($receipt['logs'] ?? null) ? $receipt['logs'] : [];
        $to = '0x' . str_pad(strtolower(substr($record->sender_address, 2)), 64, '0', STR_PAD_LEFT);
        $total = '0';
        foreach ($logs as $log) {
            $topics = is_array($log['topics'] ?? null) ? $log['topics'] : [];
            if (
                strtolower((string) ($log['address'] ?? '')) === PusdConversion::USDC
                && strtolower((string) ($topics[0] ?? '')) === self::TRANSFER_TOPIC
                && strtolower((string) ($topics[2] ?? '')) === $to
            ) {
                $total = bcadd($total, self::hexToDec(substr((string) ($log['data'] ?? '0x0'), 2)));
            }
        }

        return $total === '0' ? null : bcdiv($total, '1000000', 6);
    }

    /**
     * @return numeric-string
     */
    private static function hexToDec(string $hex): string
    {
        $decimal = '0';
        foreach (str_split(ltrim($hex, '0')) as $char) {
            if (! ctype_xdigit($char)) {
                return '0';
            }
            $decimal = bcadd(bcmul($decimal, '16'), (string) (int) hexdec($char));
        }

        return $decimal;
    }
}
