<?php

/**
 * Some flows note a failure and go on in the same transaction. On PostgreSQL
 * the failed statement must run in a savepoint, or the note cannot be written.
 */

declare(strict_types=1);

use App\Domain\Asset\Models\Asset;
use App\Domain\Governance\Enums\PollStatus;
use App\Domain\Governance\Models\Poll;
use App\Domain\Governance\Services\GovernanceService;
use App\Domain\Governance\ValueObjects\PollResult;
use App\Domain\Subscription\Jobs\ProjectRevenueOutbox;
use App\Domain\Subscription\Models\RevenueEvent;
use App\Domain\Subscription\Models\RevenueOutboxEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function failInTheDatabase(): void
{
    DB::select('select * from a_table_that_is_not_there');
}

it('keeps the reason when the asset of a poll cannot be added', function () {
    $poll = Poll::query()->create([
        'title'                  => 'Add an asset',
        'created_by'             => User::factory()->create()->uuid,
        'voting_power_strategy'  => 'one_user_one_vote',
        'type'                   => 'single_choice',
        'status'                 => PollStatus::ACTIVE,
        'start_date'             => now()->subDays(2),
        'end_date'               => now()->subDay(),
        'options'                => [['id' => 'yes', 'label' => 'Yes'], ['id' => 'no', 'label' => 'No']],
        'required_participation' => 0,
        'execution_workflow'     => 'AddAssetWorkflow',
        'metadata'               => ['asset_data' => ['code' => 'POLLX', 'name' => 'Poll asset', 'type' => 'crypto', 'precision' => 2]],
    ]);
    $result = PollResult::calculate($poll->uuid, [['selected_options' => ['yes'], 'voting_power' => 5]], $poll->options, 5);
    Asset::creating(failInTheDatabase(...));

    // completePoll() runs this step in its transaction.
    $execute = new ReflectionMethod(GovernanceService::class, 'executeWorkflow');
    DB::transaction(fn () => $execute->invoke(app(GovernanceService::class), $poll, $result));

    $workflow = $poll->fresh()?->metadata['workflow_execution'] ?? null;
    expect($workflow['success'] ?? null)->toBeFalse()
        ->and($workflow['message'] ?? '')->toContain('Failed to add asset')
        ->and(Asset::query()->where('code', 'POLLX')->exists())->toBeFalse();
});

it('counts the attempt and keeps the reason when an income event cannot be written', function () {
    config(['subscription.outbox.max_attempts' => 1]);
    $row = RevenueOutboxEvent::query()->create([
        'source_type'     => RevenueOutboxEvent::SOURCE_STRIPE,
        'source_event_id' => 'evt_swallowed',
        'event_kind'      => 'invoice.payment_succeeded',
        'payload'         => ['amount' => 499, 'decimals' => 2, 'denomination' => 'EUR'],
        'status'          => RevenueOutboxEvent::STATUS_PENDING,
        'attempts'        => 0,
    ]);
    RevenueEvent::creating(failInTheDatabase(...));

    (new ProjectRevenueOutbox($row->id))->handle();

    $row->refresh();
    expect($row->status)->toBe(RevenueOutboxEvent::STATUS_FAILED)
        ->and($row->attempts)->toBe(1)
        ->and($row->failed_reason)->toContain('a_table_that_is_not_there');
});
