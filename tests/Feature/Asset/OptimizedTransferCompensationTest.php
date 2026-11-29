<?php

declare(strict_types=1);

use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Asset\Workflows\Activities\CompleteAssetTransferActivity;
use App\Domain\Asset\Workflows\Activities\FailAssetTransferActivity;
use App\Domain\Asset\Workflows\Activities\OptimizedInitiateAssetTransferActivity;
use App\Domain\Asset\Workflows\OptimizedAssetTransferWorkflow;
use Illuminate\Support\Str;
use Workflow\WorkflowStub;

/*
 * When completing the transfer fails, the optimized workflow compensates with
 * FailAssetTransferActivity. It passed only the transfer id and a reason,
 * while the activity takes seven arguments, so the compensation itself threw
 * a TypeError and the transfer record was never closed.
 */

it('compensates a failed completion with the full fail-activity arguments', function (): void {
    WorkflowStub::fake();
    WorkflowStub::mock(OptimizedInitiateAssetTransferActivity::class, 'transfer-1');
    WorkflowStub::mock(CompleteAssetTransferActivity::class, function (): never {
        throw new RuntimeException('completion failed');
    });
    WorkflowStub::mock(FailAssetTransferActivity::class, true);

    $from = new AccountUuid((string) Str::uuid());
    $to = new AccountUuid((string) Str::uuid());
    $workflow = WorkflowStub::make(OptimizedAssetTransferWorkflow::class);
    $workflow->start($from, $to, 'USD', 'USD', new Money(1_000), 'Test');

    WorkflowStub::assertDispatched(
        FailAssetTransferActivity::class,
        fn (?string $transferId, AccountUuid $fromUuid, AccountUuid $toUuid, string $fromAsset, string $toAsset, Money $amount, string $reason): bool => $transferId === 'transfer-1'
            && (string) $fromUuid === (string) $from
            && (string) $toUuid === (string) $to
            && $fromAsset === 'USD' && $toAsset === 'USD'
            && $amount->getAmount() === 1_000
            && $reason !== ''
    );
});
