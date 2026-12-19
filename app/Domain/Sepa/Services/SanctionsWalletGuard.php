<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaException;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * We pay the network fee of every wallet send, so a send to the wallet of a
 * listed person makes funds available to them (owner decision 2026-12-19).
 * The wallet send endpoint asks this guard at prepare and again at submit.
 *
 * A customer is held when their stored screening holds them, as
 * CustomerScreening::blockingRow() says: an open or confirmed hit of their
 * own, or of the owner of a business in which they hold a SEPA account.
 * Incoming SEPA money for such a customer is frozen already. Only our own
 * tables are read. Neither answer names sanctions.
 */
final class SanctionsWalletGuard
{
    public const string CASE_TYPE = 'wallet_send_refused';

    public const string SENDER_CODE = 'SEND_NOT_AVAILABLE';

    public const string SENDER_MESSAGE = 'Sends are not available on your account right now. Please contact support.';

    public const string RECIPIENT_CODE = 'RECIPIENT_NOT_AVAILABLE';

    public const string RECIPIENT_MESSAGE = 'Sends to this address are not available. Please contact support.';

    /** The EVM networks on which wallet addresses are registered. */
    private const array EVM_CHAINS = ['ethereum', 'polygon', 'arbitrum', 'base'];

    public function __construct(private readonly SepaExceptionQueue $exceptions)
    {
    }

    /**
     * Whether the sender's own screening holds them. A confirmed customer is
     * blocked and never gets here; this catches a hit that is still open.
     */
    public function senderHeld(User $sender): bool
    {
        return CustomerScreening::blockingRow($sender) instanceof SepaCustomerScreening;
    }

    /**
     * Whether the address belongs to a held customer. Opens one case per
     * sender and held customer for the operator.
     *
     * @param array{network: string, asset: string, amount: string} $send
     */
    public function recipientHeld(User $sender, string $network, string $address, array $send): bool
    {
        $holder = self::holderOf($network, $address);
        if (! $holder instanceof User) {
            return false;
        }
        $row = CustomerScreening::blockingRow($holder);
        if (! $row instanceof SepaCustomerScreening) {
            return false;
        }

        try {
            $stored = strtolower($network) === 'solana' ? trim($address) : strtolower(trim($address));
            $this->openCase($sender, $holder, $row, $stored, $send);
        } catch (Throwable $e) {
            // The refusal stands even when the case could not be written.
            Log::error('SEPA: a refused wallet send could not open its case.', ['exception' => $e::class, 'holder_id' => $holder->id]);
        }

        return true;
    }

    /**
     * The customer who registered this address with us, or null. An EVM
     * address is stored in lower case and is the same on every EVM network;
     * a Solana address is case-sensitive. The database may compare without
     * case, so the match is made exact here. Inactive rows count: the signer
     * of a smart account is one.
     */
    public static function holderOf(string $network, string $address): ?User
    {
        $address = trim($address);
        if ($address === '') {
            return null;
        }
        $solana = strtolower($network) === 'solana';
        $wanted = $solana ? $address : strtolower($address);
        $row = BlockchainAddress::query()
            ->whereIn('chain', $solana ? ['solana'] : self::EVM_CHAINS)
            ->where('address', $wanted)
            ->orderBy('id')
            ->get(['user_uuid', 'address'])
            ->first(fn (BlockchainAddress $row): bool => ($solana ? (string) $row->address : strtolower((string) $row->address)) === $wanted);

        return $row instanceof BlockchainAddress && $row->user_uuid !== '' ? User::query()->where('uuid', $row->user_uuid)->first() : null;
    }

    /**
     * @param array{network: string, asset: string, amount: string} $send
     */
    private function openCase(User $sender, User $holder, SepaCustomerScreening $row, string $address, array $send): void
    {
        $open = SepaException::query()
            ->where('type', self::CASE_TYPE)
            ->where('user_id', $holder->id)
            ->where('status', SepaException::OPEN)
            ->get()
            ->contains(fn (SepaException $case): bool => ($case->details['sender_user_id'] ?? null) === $sender->id);
        if ($open) {
            return;
        }

        $confirmed = $row->confirmed_at !== null;
        $this->exceptions->open(self::CASE_TYPE, null, [
            'user_id'           => $holder->id,
            'user_uuid'         => $holder->uuid,
            'held_by_user_id'   => $row->user_id,
            'hit'               => $confirmed ? 'confirmed' : 'open',
            'sender_user_id'    => $sender->id,
            'sender_uuid'       => $sender->uuid,
            'network'           => $send['network'],
            'asset'             => $send['asset'],
            'amount'            => $send['amount'],
            'recipient_address' => $address,
            'note'              => 'A customer tried to send money from their wallet to a wallet address of a customer whose sanctions screening holds them. '
                . 'We refused to prepare or broadcast the send, because we pay its network fee. '
                . 'The sender was told only that sends to this address are not available. '
                . ($confirmed
                    ? 'The hit is confirmed. Add this attempt to the report on the held customer\'s task under SEPA sanctions reports.'
                    : 'The hit is still open. Decide it first. If it is confirmed, add this attempt to the report on the held customer\'s task.'),
        ]);
    }
}
