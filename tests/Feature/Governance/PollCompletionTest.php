<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Asset\Models\Asset;
use App\Domain\Governance\Activities\CalculateBasketCompositionActivity;
use App\Domain\Governance\Activities\GetPollActivity;
use App\Domain\Governance\Enums\PollStatus;
use App\Domain\Governance\Models\Poll;
use App\Domain\Governance\Models\Vote;
use App\Domain\Governance\Services\Cache\PollCacheService;
use App\Domain\Governance\Services\GovernanceService;
use App\Domain\Governance\Services\VotingTemplateService;
use App\Domain\Governance\ValueObjects\PollOption;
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
        ->and($vote->toArray()['selected_options_string'])->toBe('EUR 60%, USD 40%');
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

it('measures participation against everyone who can vote', function (): void {
    $poll = endedPollWithVotes(['yes' => 1]);
    $poll->update(['required_participation' => 30, 'execution_workflow' => 'FeatureToggleWorkflow']);
    User::factory()->count(8)->create();

    $result = app(GovernanceService::class)->completePoll($poll);

    expect($result->participationRate)->toEqual(100 / User::query()->count())
        ->and($result->participationRate)->toBeLessThan(30)
        ->and($poll->fresh()?->metadata)->not->toHaveKey('workflow_execution');
});

it('counts the balances of all users in a poll weighted by balance', function (): void {
    Asset::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
    foreach ([[40000, 20000], [30000], [50]] as $balances) {
        $user = User::factory()->create();
        foreach ($balances as $balance) {
            $account = Account::factory()->create(['user_uuid' => $user->uuid]);
            AccountBalance::query()->updateOrCreate(['account_uuid' => $account->uuid, 'asset_code' => 'USD'], ['balance' => $balance]);
        }
    }
    $poll = endedPollWithVotes(['yes' => 3]);
    $poll->update(['voting_power_strategy' => 'asset_weighted_vote']);

    // 600 dollars give six votes, 300 give three, and 50 cents give none.
    expect($poll->eligibleVotingPower())->toBe(9)
        ->and($poll->calculateResults()->participationRate)->toEqual(3 / 9 * 100);
});

it('has no winner when two options share the first place', function (): void {
    $poll = endedPollWithVotes(['yes' => 5, 'no' => 5]);
    $poll->update(['execution_workflow' => 'FeatureToggleWorkflow']);

    $result = app(GovernanceService::class)->completePoll($poll);

    expect($result->hasWinner())->toBeFalse()
        ->and($poll->fresh()?->metadata)->not->toHaveKey('workflow_execution');
});

it('shows the new result after a vote that did not come through the poll endpoint', function (): void {
    config(['cache.default' => 'array']);
    $poll = endedPollWithVotes(['yes' => 5]);
    $cache = app(PollCacheService::class);
    expect($cache->getPollResults($poll->uuid)?->totalVotes)->toBe(1);

    $vote = Vote::factory()->createOne(['poll_id' => $poll->id, 'selected_options' => ['no'], 'voting_power' => 7]);

    expect($cache->getPollResults($poll->uuid)?->winningOption)->toBe('no')
        ->and($cache->hasUserVoted($vote->user_uuid, $poll->uuid))->toBeTrue();
});

it('gives the options of a poll as objects', function (): void {
    $options = endedPollWithVotes([])->getOptionsAsObjects();

    expect($options)->toHaveCount(2)
        ->and($options[0])->toBeInstanceOf(PollOption::class)
        ->and($options[0]->label)->toBe('Yes');
});

it('lists the active polls about the basket with their results', function (): void {
    $poll = endedPollWithVotes(['yes' => 2, 'no' => 1]);
    $poll->update(['end_date' => now()->addDay(), 'metadata' => ['basket_code' => config('baskets.primary_code')]]);

    $this->getJson('/api/v2/gcu/governance/active-polls')
        ->assertOk()
        ->assertJsonPath('data.0.id', $poll->id)
        ->assertJsonPath('data.0.current_results.yes.power', 2);
});

it('refuses a poll with an unknown voting power strategy', function (): void {
    app(GovernanceService::class)->createPoll([
        'title'                 => 'Poll',
        'type'                  => 'yes_no',
        'options'               => [['id' => 'yes', 'label' => 'Yes']],
        'start_date'            => now(),
        'end_date'              => now()->addDay(),
        'created_by'            => 'somebody',
        'voting_power_strategy' => 'whatever',
    ]);
})->throws(InvalidArgumentException::class, 'Unknown voting power strategy');
