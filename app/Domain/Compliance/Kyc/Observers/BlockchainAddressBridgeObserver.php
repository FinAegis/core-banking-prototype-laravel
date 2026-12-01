<?php

declare(strict_types=1);

namespace App\Domain\Compliance\Kyc\Observers;

use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\Compliance\Kyc\Jobs\RetryBridgeVirtualAccount;

/**
 * When a Polygon address is registered for a user whose Bridge KYC is
 * already approved but whose virtual account hasn't been provisioned
 * yet, trigger the VA creation.
 *
 * Why this exists: KYC can complete before mobile finishes wallet setup.
 * In that race, the post-KYC handler logs "deferring VA provisioning"
 * and stops. Without this observer the VA would never get created —
 * mobile would have to add an explicit retry endpoint. With it, the
 * provisioning happens transparently the moment the address shows up.
 *
 * Observer is registered separately from the existing
 * Wallet/BlockchainAddressObserver (which handles Solana → Helius sync)
 * so the two cross-domain concerns stay independent and either can be
 * disabled without affecting the other.
 *
 * @see docs/BACKEND_HANDOVER_BRIDGE_RAMP.md §3.1
 */
final class BlockchainAddressBridgeObserver
{
    public function created(BlockchainAddress $address): void
    {
        if ($address->chain !== 'polygon' || ! is_string($address->user_uuid) || $address->user_uuid === '') {
            return;
        }

        // After the commit, so the address row is visible to the provisioning
        // call (it reads it back for Bridge's destination block). The job
        // holds only the uuid: a queued closure captured this observer and
        // its services, which a Redis queue cannot store, and that failed
        // every wallet address registration with 500.
        RetryBridgeVirtualAccount::dispatch($address->user_uuid);
    }
}
