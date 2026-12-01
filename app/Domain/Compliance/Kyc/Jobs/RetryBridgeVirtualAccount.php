<?php

declare(strict_types=1);

namespace App\Domain\Compliance\Kyc\Jobs;

use App\Domain\Compliance\Kyc\Models\BridgeCustomer;
use App\Domain\Compliance\Kyc\Services\BridgePostKycHandler;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A Polygon address was registered: create the user's Bridge virtual account
 * if their Bridge identity check is approved and they have none yet.
 *
 * The job holds only the user's uuid. The handler is resolved when it runs,
 * so the queue never has to store services (the push service holds a cache
 * adapter that cannot be serialized).
 */
final class RetryBridgeVirtualAccount implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public readonly string $userUuid)
    {
        $this->afterCommit();
    }

    public function handle(BridgePostKycHandler $postKyc): void
    {
        try {
            $customer = BridgeCustomer::query()
                ->whereHas('user', fn ($q) => $q->where('uuid', $this->userUuid))
                ->first();

            if ($customer === null || ! $customer->isKycApproved() || $customer->hasVirtualAccount()) {
                return;
            }

            $postKyc->tryProvisionVirtualAccount($customer);
        } catch (Throwable $e) {
            Log::error('RetryBridgeVirtualAccount: VA retry failed', [
                'user_uuid' => $this->userUuid,
                'error'     => $e->getMessage(),
            ]);
        }
    }
}
