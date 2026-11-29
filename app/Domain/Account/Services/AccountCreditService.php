<?php

declare(strict_types=1);

namespace App\Domain\Account\Services;

use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use Illuminate\Support\Str;

/**
 * Credits an account by an integer minor-unit amount (e.g. cents), for
 * event-sourcing activities and inbound payment webhooks (HyperSwitch,
 * Stripe).
 *
 * The credit is a LedgerPostingService posting: the account's stream, the
 * balance row and a history row change together on the balances' (tenant)
 * connection, never the default connection (the cross-connection
 * self-deadlock documented in CLAUDE.md). With a reference, the credit is
 * booked once: a webhook delivered again credits nothing more.
 */
class AccountCreditService
{
    public function __construct(
        private readonly LedgerPostingService $ledger,
    ) {
    }

    /**
     * @param  string|null  $reference  the idempotency key, for example
     *                                  "credit:hyperswitch:{paymentId}"; null books a new credit
     */
    public function credit(string $accountUuid, int $amountMinor, string $assetCode, ?string $reference = null): void
    {
        $this->ledger->post(new PostingRequest(
            reference: $reference ?? 'credit:' . Str::uuid(),
            kind: 'deposit',
            legs: [new PostingLeg($accountUuid, $assetCode, $amountMinor, 'deposit', "Deposit {$assetCode}")],
        ));
    }
}
