<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Observers;

use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\Wallet\Services\HeliusWebhookSyncService;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Observes BlockchainAddress model events to sync Solana
 * addresses with Helius webhook monitoring.
 *
 * Queued via afterCommit to avoid blocking user registration
 * and to ensure the address is persisted before sync.
 */
class BlockchainAddressObserver
{
    public function created(BlockchainAddress $address): void
    {
        if ($address->chain !== 'solana' || ! $address->is_active) {
            return;
        }

        // A static closure with the address only: a queued closure that
        // captured this observer (and its HTTP services) cannot be stored by
        // a Redis queue, which failed the whole address registration.
        $value = (string) $address->address;
        dispatch(static function () use ($value): void {
            try {
                app(HeliusWebhookSyncService::class)->addAddress($value);
            } catch (Throwable $e) {
                Log::error('Solana webhook: Failed to sync new Solana address', [
                    'address' => $value,
                    'error'   => SecretRedactor::message($e),
                ]);
            }
        })->afterCommit();
    }

    public function deleted(BlockchainAddress $address): void
    {
        if ($address->chain !== 'solana') {
            return;
        }

        // A static closure with the address only: a queued closure that
        // captured this observer (and its HTTP services) cannot be stored by
        // a Redis queue, which failed the whole address registration.
        $value = (string) $address->address;
        dispatch(static function () use ($value): void {
            try {
                app(HeliusWebhookSyncService::class)->removeAddress($value);
            } catch (Throwable $e) {
                Log::error('Solana webhook: Failed to remove Solana address', [
                    'address' => $value,
                    'error'   => SecretRedactor::message($e),
                ]);
            }
        })->afterCommit();
    }
}
