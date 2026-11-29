<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Account\Workflows\BulkTransferWorkflow;
use App\Domain\Account\Workflows\DepositAccountWorkflow;
use App\Domain\Account\Workflows\TransactionReversalWorkflow;
use App\Domain\Account\Workflows\WithdrawAccountWorkflow;
use App\Domain\Asset\Workflows\AssetDepositWorkflow;
use App\Domain\Asset\Workflows\AssetTransferWorkflow;
use App\Domain\Asset\Workflows\AssetWithdrawWorkflow;
use App\Domain\Asset\Workflows\CurrencyConversionWorkflow;
use App\Domain\Asset\Workflows\OptimizedAssetTransferWorkflow;
use App\Domain\Batch\Workflows\ProcessBatchJobWorkflow;
use App\Domain\Payment\Workflows\ProcessBankWithdrawalWorkflow;
use App\Domain\Payment\Workflows\ProcessStripeDepositWorkflow;
use App\Domain\Payment\Workflows\TransferWorkflow;
use App\Domain\Wallet\Workflows\WalletConvertWorkflow;
use App\Domain\Wallet\Workflows\WalletDepositWorkflow;
use App\Domain\Wallet\Workflows\WalletTransferWorkflow;
use App\Domain\Wallet\Workflows\WalletWithdrawWorkflow;
use Illuminate\Console\Command;
use Workflow\Models\StoredWorkflow;

/**
 * Lists the money workflows that are still pending, running or waiting.
 *
 * Run it before deploying a release that changes these workflows or their
 * activities. A stored workflow replays its history by position, so one that
 * started under the old code can pick up an unrelated result when it resumes
 * under the new code. A transfer that has been retrying for days would also
 * run the moment its account is funded or aligned. Every row listed here
 * needs an owner's decision (let it finish first, or mark it failed) before
 * the deploy. Read-only; exits 1 when any are found.
 */
final class LedgerInFlightWorkflowsCommand extends Command
{
    protected $signature = 'ledger:in-flight-workflows
                            {--json : Print the workflows as JSON}';

    protected $description = 'List money workflows still pending, running or waiting (check before a deploy)';

    /** @var list<class-string> */
    public const array WORKFLOWS = [
        WalletTransferWorkflow::class,
        WalletDepositWorkflow::class,
        WalletWithdrawWorkflow::class,
        WalletConvertWorkflow::class,
        AssetDepositWorkflow::class,
        AssetWithdrawWorkflow::class,
        AssetTransferWorkflow::class,
        OptimizedAssetTransferWorkflow::class,
        CurrencyConversionWorkflow::class,
        DepositAccountWorkflow::class,
        WithdrawAccountWorkflow::class,
        TransactionReversalWorkflow::class,
        BulkTransferWorkflow::class,
        TransferWorkflow::class,
        ProcessBankWithdrawalWorkflow::class,
        ProcessStripeDepositWorkflow::class,
        ProcessBatchJobWorkflow::class,
    ];

    private const array OPEN = ['pending', 'running', 'waiting'];

    public function handle(): int
    {
        $rows = StoredWorkflow::query()
            ->whereIn('class', self::WORKFLOWS)
            ->whereIn('status', self::OPEN)
            ->orderBy('id')
            ->get(['id', 'class', 'status', 'created_at', 'updated_at'])
            ->map(fn (StoredWorkflow $workflow): array => [
                'id'         => (int) $workflow->id,
                'class'      => class_basename((string) $workflow->class),
                'status'     => (string) $workflow->getRawOriginal('status'),
                'created_at' => (string) $workflow->created_at,
                'updated_at' => (string) $workflow->updated_at,
            ])
            ->all();

        if ($this->option('json')) {
            $this->line((string) json_encode($rows, JSON_PRETTY_PRINT));
        } elseif ($rows === []) {
            $this->info('No money workflow is in flight.');
        } else {
            $this->warn(count($rows) . ' money workflow(s) in flight; decide each one before the deploy:');
            $this->table(['Id', 'Workflow', 'Status', 'Created', 'Updated'], $rows);
        }

        return $rows === [] ? self::SUCCESS : self::FAILURE;
    }
}
