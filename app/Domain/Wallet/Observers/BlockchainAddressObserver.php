<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Observers;

use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\Wallet\Jobs\SyncEvmAddressWatch;
use App\Domain\Wallet\Services\AlchemyWebhookManager;
use App\Domain\Wallet\Services\HeliusWebhookSyncService;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Observes BlockchainAddress model events to keep inbound-transfer
 * monitoring in step: Solana addresses go to Helius, EVM addresses
 * (polygon, base, arbitrum, ethereum) to the Alchemy address-activity
 * webhooks. Without the EVM half, a deposit to an address the app
 * registered never produced an activity item or a push.
 *
 * Queued via afterCommit to avoid blocking user registration
 * and to ensure the address is persisted before sync.
 */
class BlockchainAddressObserver
{
    public function created(BlockchainAddress $address): void
    {
        if (AlchemyWebhookManager::supportsNetwork((string) $address->chain)) {
            // EVM: inbound transfers reach us through Alchemy. Watched even
            // when inactive, since money can still arrive at the address.
            SyncEvmAddressWatch::dispatch((string) $address->address, (string) $address->chain, true);

            return;
        }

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
        if (AlchemyWebhookManager::supportsNetwork((string) $address->chain)) {
            SyncEvmAddressWatch::dispatch((string) $address->address, (string) $address->chain, false);

            return;
        }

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
