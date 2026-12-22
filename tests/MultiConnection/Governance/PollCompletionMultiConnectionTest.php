<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Governance;

use App\Domain\Governance\Enums\PollStatus;
use App\Domain\Governance\Models\Poll;
use App\Domain\Governance\Services\GovernanceService;
use RuntimeException;

// Polls live on the tenant connection. A transaction on the default connection
// does not undo what was written to them, so a poll whose completion failed
// stayed closed and could not be completed again.
it('leaves the poll open when completing it fails after the first write', function (): void {
    $poll = Poll::factory()->createOne([
        'status'             => PollStatus::ACTIVE,
        'start_date'         => now()->subDays(2),
        'end_date'           => now()->subDay(),
        'execution_workflow' => null,
    ]);
    Poll::updated(fn () => throw new RuntimeException('broken listener'));

    try {
        expect(fn () => app(GovernanceService::class)->completePoll($poll))->toThrow(RuntimeException::class);
    } finally {
        Poll::flushEventListeners();
        Poll::clearBootedModels();
    }

    expect($poll->fresh()?->status)->toBe(PollStatus::ACTIVE);
});
