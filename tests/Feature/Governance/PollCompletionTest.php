<?php

declare(strict_types=1);

use App\Domain\Governance\Activities\CalculateBasketCompositionActivity;
use App\Domain\Governance\Activities\GetPollActivity;
use App\Domain\Governance\Enums\PollStatus;
use App\Domain\Governance\Models\Poll;
use App\Domain\Governance\Models\Vote;
use App\Domain\Governance\Services\GovernanceService;
use App\Domain\Governance\Services\VotingTemplateService;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * @param  array<string, int>  $votes  option id => voting power
 */
function endedPollWithVotes(array $votes): Poll
{
    $poll = Poll::factory()->createOne([
        'type'                   => 'single_choice',
        'status'                 => PollStatus::ACTIVE,
        'start_date'             => now()->subDays(2),
        'end_date'               => now()->subDay(),
        'options'                => [['id' => 'yes', 'label' => 'Yes'], ['id' => 'no', 'label' => 'No']],
        'required_participation' => 0,
        'execution_workflow'     => null,
        'voting_power_strategy'  => 'one_user_one_vote',
    ]);

    foreach ($votes as $option => $power) {
        Vote::factory()->createOne(['poll_id' => $poll->id, 'selected_options' => [$option], 'voting_power' => $power]);
    }

    return $poll;
}

it('completes an ended poll and keeps its result', function (): void {
    $poll = endedPollWithVotes(['yes' => 7, 'no' => 3]);

    $result = app(GovernanceService::class)->completePoll($poll);

    $saved = $poll->fresh();
    assert($saved instanceof Poll);
    expect($result->winningOption)->toBe('yes')
        ->and($result->totalVotes)->toBe(2)
        ->and($result->totalVotingPower)->toBe(10)
        ->and($saved->status)->toBe(PollStatus::CLOSED)
        ->and($saved->metadata['results']['winning_option'] ?? null)->toBe('yes');
});

it('lets the creator complete the poll and read its result through the API', function (): void {
    $poll = endedPollWithVotes(['yes' => 2, 'no' => 5]);
    $creator = User::query()->where('uuid', $poll->created_by)->firstOrFail();
    $this->actingAs($creator, 'sanctum');

    $this->postJson('/graphql', [
        'query'     => 'mutation ($id: ID!) { completePoll(id: $id) { id } }',
        'variables' => ['id' => $poll->id],
    ])->assertOk()->assertJsonMissingPath('errors');

    $this->postJson('/graphql', [
        'query'     => 'query ($id: ID!) { pollResults(poll_id: $id) { total_votes total_voting_power results } }',
        'variables' => ['id' => $poll->id],
    ])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.pollResults.total_votes', 2);

    expect($poll->fresh()?->status)->toBe(PollStatus::CLOSED);
});

it('leaves no open transaction when completing a poll fails with a PHP error', function (): void {
    $poll = endedPollWithVotes(['yes' => 1]);
    Poll::updating(fn () => throw new TypeError('broken listener'));
    $level = DB::transactionLevel();

    try {
        expect(fn () => app(GovernanceService::class)->completePoll($poll))->toThrow(RuntimeException::class)
            ->and(DB::transactionLevel())->toBe($level)
            ->and($poll->fresh()?->status)->toBe(PollStatus::ACTIVE);
    } finally {
        Poll::flushEventListeners();
        Poll::clearBootedModels();
    }
});

it('completes a poll whose options are numbered', function (): void {
    $poll = endedPollWithVotes([]);
    $poll->update(['options' => [['id' => '1', 'label' => 'First'], ['id' => '2', 'label' => 'Second']]]);
    Vote::factory()->createOne(['poll_id' => $poll->id, 'selected_options' => ['2'], 'voting_power' => 4]);

    $result = app(GovernanceService::class)->completePoll($poll);

    expect($result->winningOption)->toBe('2')
        ->and($result->getOptionResult('2')['power'] ?? null)->toBe(4);
});

/**
 * @param  list<array{0: array<string, int>, 1: int}>  $votes  allocations and voting power
 */
function endedBasketPoll(array $votes): Poll
{
    $poll = app(VotingTemplateService::class)->createMonthlyBasketVotingPoll();
    $poll->update(['status' => PollStatus::ACTIVE, 'start_date' => now()->subDays(8), 'end_date' => now()->subDay()]);

    foreach ($votes as [$allocations, $power]) {
        Vote::factory()->createOne(['poll_id' => $poll->id, 'selected_options' => ['allocations' => $allocations], 'voting_power' => $power]);
    }

    return $poll;
}

it('completes a basket poll, where a vote divides the basket between currencies', function (): void {
    $poll = endedBasketPoll([[['USD' => 40, 'EUR' => 60], 3], [['USD' => 80, 'EUR' => 20], 1]]);

    $result = app(GovernanceService::class)->completePoll($poll);

    $vote = $poll->votes()->orderBy('id')->firstOrFail();
    expect($result->totalVotes)->toBe(2)
        ->and($result->totalVotingPower)->toBe(4)
        ->and($result->getOptionResult('basket_weights')['votes'] ?? null)->toBe(2)
        ->and($poll->fresh()?->status)->toBe(PollStatus::CLOSED)
        ->and($vote->toArray()['selected_options_string'])->toBe('USD 40%, EUR 60%');
});

it('works out the basket from the votes', function (): void {
    $poll = endedBasketPoll([[['USD' => 40, 'EUR' => 60], 3], [['USD' => 80, 'EUR' => 20], 1]]);

    $basket = (new ReflectionClass(CalculateBasketCompositionActivity::class))->newInstanceWithoutConstructor()->execute($poll->uuid);
    $found = (new ReflectionClass(GetPollActivity::class))->newInstanceWithoutConstructor()->execute($poll->uuid);

    expect($basket['USD'])->toBe(50.0)
        ->and($basket['EUR'])->toBe(50.0)
        ->and($found?->is($poll))->toBeTrue();
});

it('completes the poll and records the failure when its workflow breaks with a PHP error', function (): void {
    $poll = endedPollWithVotes(['yes' => 1]);
    $poll->update(['execution_workflow' => 'AddAssetWorkflow', 'metadata' => ['asset_data' => 'not a list']]);

    app(GovernanceService::class)->completePoll($poll);

    $saved = $poll->fresh();
    assert($saved instanceof Poll);
    expect($saved->status)->toBe(PollStatus::CLOSED)
        ->and($saved->metadata['workflow_execution']['success'] ?? null)->toBeFalse();
});
