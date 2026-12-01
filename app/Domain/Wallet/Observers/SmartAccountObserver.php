<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Observers;

use App\Domain\Relayer\Models\SmartAccount;
use App\Domain\Relayer\Services\SmartAccountService;
use App\Domain\Wallet\Services\AlchemyWebhookManager;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Observes SmartAccount model events to sync EVM addresses
 * with Alchemy Notify webhook monitoring.
 *
 * Best-effort: webhook failures are logged but never block the
 * user flow. Uses dispatch()->afterCommit() so the address is
 * persisted before the Alchemy API call fires.
 */
class SmartAccountObserver
{
    public function created(SmartAccount $account): void
    {
        // Every watched address costs webhook capacity: a user past the
        // owner-address cap (a row created outside SmartAccountService) is
        // not watched.
        if (count(SmartAccountService::ownerAddressesOf((int) $account->user_id)) > SmartAccountService::maxOwnerAddressesPerUser()) {
            Log::warning('EVM webhook: smart account over the owner-address cap, not watched', [
                'address' => $account->account_address,
                'network' => $account->network,
                'user_id' => $account->user_id,
            ]);

            return;
        }

        // A static closure with plain values only (see BlockchainAddressObserver).
        $address = (string) $account->account_address;
        $network = (string) $account->network;
        dispatch(static function () use ($address, $network): void {
            try {
                app(AlchemyWebhookManager::class)->addAddress($address, $network);
            } catch (Throwable $e) {
                Log::error('EVM webhook: Failed to register address', [
                    'address' => $address,
                    'network' => $network,
                    'error'   => $e->getMessage(),
                ]);
            }
        })->afterCommit();
    }

    public function deleted(SmartAccount $account): void
    {
        // A static closure with plain values only (see BlockchainAddressObserver).
        $address = (string) $account->account_address;
        $network = (string) $account->network;
        dispatch(static function () use ($address, $network): void {
            try {
                app(AlchemyWebhookManager::class)->removeAddress($address, $network);
            } catch (Throwable $e) {
                Log::error('EVM webhook: Failed to unregister address', [
                    'address' => $address,
                    'network' => $network,
                    'error'   => $e->getMessage(),
                ]);
            }
        })->afterCommit();
    }
}
