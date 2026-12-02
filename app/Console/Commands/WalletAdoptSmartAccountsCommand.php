<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\Wallet\Services\PrivyAddressRegistrar;
use App\Domain\Wallet\Services\SmartAccount\SimpleAccountV06;
use App\Models\User;
use Illuminate\Console\Command;
use Throwable;

/**
 * Moves users whose Privy embedded signer was stored as their EVM "smart
 * account" onto the real smart account that the signer owns. The signer row
 * stays, inactive, and is still watched for deposits. Dry run unless
 * --apply is given.
 */
class WalletAdoptSmartAccountsCommand extends Command
{
    protected $signature = 'wallet:adopt-smart-accounts
        {--apply : Write the changes (without it, only counts are printed)}';

    protected $description = 'Give users whose signer was stored as the EVM smart account their real smart account';

    public function handle(PrivyAddressRegistrar $registrar, SimpleAccountV06 $accounts): int
    {
        $legacy = $this->legacySigners();
        $this->info(count($legacy) . ' user(s) to move.');

        if (! $this->option('apply')) {
            $this->line('Dry run. Nothing was changed. Run again with --apply to move them.');

            return self::SUCCESS;
        }

        $moved = 0;
        $failed = 0;
        foreach ($legacy as $userUuid => $signer) {
            $user = User::query()->where('uuid', $userUuid)->first();
            if (! $user instanceof User) {
                continue;
            }

            // Only an embedded wallet can sign for a smart account. An address
            // with contract code (a smart wallet) is left for an operator.
            try {
                $isContract = $accounts->isDeployed($signer, 'polygon');
            } catch (Throwable $e) {
                $failed++;
                $this->error("User {$user->id}: not moved (the chain could not be read: {$e->getMessage()}).");

                continue;
            }
            if ($isContract) {
                $failed++;
                $this->error("User {$user->id}: not moved ({$signer} has contract code, so it cannot sign).");

                continue;
            }

            try {
                $registrar->adoptSmartAccount($user, $signer);
                $moved++;
            } catch (Throwable $e) {
                $failed++;
                $this->error("User {$user->id}: not moved ({$e->getMessage()}).");
            }
        }

        $this->info("Moved {$moved} user(s).");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Users with an active Privy EVM row marked as the smart account but
     * without an owner: that address is the embedded signer itself.
     *
     * @return array<string, string> user uuid => signer address
     */
    private function legacySigners(): array
    {
        $signers = [];

        BlockchainAddress::query()
            ->where('chain', 'polygon')
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->each(function (BlockchainAddress $row) use (&$signers): void {
                $metadata = is_array($row->metadata) ? $row->metadata : [];
                if (
                    ($metadata['provider'] ?? null) === 'privy'
                    && ($metadata['wallet_kind'] ?? null) === PrivyAddressRegistrar::KIND_SMART_ACCOUNT
                    && ! isset($metadata['owner_address'])
                    && ! isset($signers[$row->user_uuid])
                ) {
                    $signers[$row->user_uuid] = $row->address;
                }
            });

        return $signers;
    }
}
