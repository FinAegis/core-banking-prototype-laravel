<?php

declare(strict_types=1);

namespace App\Domain\Account\Workflows;

use App\Domain\Account\Aggregates\TransactionAggregate;
use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Account\Exceptions\NotEnoughFunds;
use App\Domain\Account\Ledger\Exceptions\InsufficientFunds;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use InvalidArgumentException;
use Workflow\Activity;

/**
 * Reverses a USD transaction with the opposite posting through
 * LedgerPostingService, so the reversal reaches the account stream,
 * account_balances and the history together. It used to record legacy
 * MoneyAdded/MoneySubtracted events, which no projector applies. The
 * reference comes from the workflow and this activity's position in it, so a
 * retry reverses once.
 */
class TransactionReversalActivity extends Activity
{
    /**
     * The aggregate parameter is no longer used; it stays for the activity
     * signature that stored workflows replay with.
     *
     * @return array<string, mixed>
     *
     * @throws NotEnoughFunds when a reversed credit is no longer covered
     */
    public function execute(
        AccountUuid $accountUuid,
        Money $originalAmount,
        string $transactionType,
        string $reversalReason,
        ?string $authorizedBy,
        ?TransactionAggregate $transaction = null
    ): array {
        // Reverse the transaction by doing the opposite operation
        $delta = match ($transactionType) {
            'debit'  => $originalAmount->getAmount(),     // original was a debit, so credit it back
            'credit' => -$originalAmount->getAmount(),    // original was a credit, so debit it back
            default  => throw new InvalidArgumentException("Invalid transaction type: {$transactionType}"),
        };

        try {
            app(LedgerPostingService::class)->post(new PostingRequest(
                reference: "reversal:{$this->storedWorkflow->id}:{$this->index}",
                kind: $delta > 0 ? 'deposit' : 'withdrawal',
                legs: [new PostingLeg((string) $accountUuid, 'USD', $delta, $delta > 0 ? 'deposit' : 'withdrawal', "Reversal: {$reversalReason}")],
                metadata: ['reversal_reason' => $reversalReason, 'authorized_by' => $authorizedBy, 'original_type' => $transactionType],
            ));
        } catch (InsufficientFunds $short) {
            throw new NotEnoughFunds($short->getMessage(), 0, $short);
        }

        // Log the reversal for audit purposes
        $this->logReversal($accountUuid, $originalAmount, $transactionType, $reversalReason, $authorizedBy);

        return [
            'account_uuid'    => $accountUuid->getUuid(),
            'reversed_amount' => $originalAmount->getAmount(),
            'original_type'   => $transactionType,
            'reversal_reason' => $reversalReason,
            'authorized_by'   => $authorizedBy,
            'reversed_at'     => now()->toISOString(),
        ];
    }

    private function logReversal(
        AccountUuid $accountUuid,
        Money $amount,
        string $transactionType,
        string $reason,
        ?string $authorizedBy
    ): void {
        logger()->info(
            'Transaction reversed',
            [
                'account_uuid'  => $accountUuid->getUuid(),
                'amount'        => $amount->getAmount(),
                'original_type' => $transactionType,
                'reason'        => $reason,
                'authorized_by' => $authorizedBy,
                'timestamp'     => now()->toISOString(),
            ]
        );
    }
}
