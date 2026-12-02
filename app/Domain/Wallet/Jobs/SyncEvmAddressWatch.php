<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Jobs;

use App\Domain\Wallet\Services\AlchemyWebhookManager;
use App\Support\SecretRedactor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Adds an EVM address to, or removes it from, the Alchemy address-activity
 * webhook for its network. Holds plain values only, so a real (Redis) queue
 * can store it. Best effort: a failure is logged and never reaches the user.
 */
final class SyncEvmAddressWatch implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public readonly string $address,
        public readonly string $network,
        public readonly bool $add,
    ) {
        $this->afterCommit();
    }

    public function handle(AlchemyWebhookManager $manager): void
    {
        try {
            $this->add
                ? $manager->addAddress($this->address, $this->network)
                : $manager->removeAddress($this->address, $this->network);
        } catch (Throwable $e) {
            Log::error('EVM webhook: Failed to sync a registered address', [
                'address' => $this->address,
                'network' => $this->network,
                'add'     => $this->add,
                'error'   => SecretRedactor::message($e),
            ]);
        }
    }
}
