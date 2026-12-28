<?php

/**
 * The real-time check of a transaction, with the real services. The tests of
 * FraudDetectionService replace those services, so they did not see that the
 * check read columns which the event table does not have.
 */

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\Transaction;
use App\Domain\Fraud\Models\AnomalyDetection;
use App\Domain\Fraud\Models\BehavioralProfile;
use App\Domain\Fraud\Models\FraudRule;
use App\Domain\Fraud\Models\FraudScore;
use App\Domain\Fraud\Services\BehavioralAnalysisService;
use App\Domain\Fraud\Services\FraudCaseService;
use App\Domain\Fraud\Services\FraudDetectionService;
use App\Domain\Fraud\Services\RuleEngineService;
use App\Models\User;
use App\Support\StaffRoles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    config(['cache.default' => 'array']);
});

/**
 * @param  list<int>  $amounts  in cents
 * @return array{0: User, 1: list<Transaction>}
 */
function userWithTransactions(array $amounts): array
{
    $user = User::factory()->createOne();
    $account = Account::factory()->createOne(['user_uuid' => $user->uuid]);
    $transactions = array_map(
        fn (int $amount): Transaction => Transaction::factory()->forAccount($account)->createOne([
            'event_properties' => ['amount' => $amount, 'assetCode' => 'USD', 'metadata' => []],
        ]),
        $amounts,
    );

    return [$user, $transactions];
}

function fakeRuleEngine(): MockInterface
{
    $rules = Mockery::mock(RuleEngineService::class);
    app()->instance(RuleEngineService::class, $rules);

    return $rules;
}

function fraudServiceCall(string $method, mixed ...$arguments): mixed
{
    $service = app(FraudDetectionService::class);

    return (new ReflectionMethod($service, $method))->invoke($service, ...$arguments);
}

it('checks a transaction to the end and saves the score', function (): void {
    [$user, $transactions] = userWithTransactions([2500, 12345]);

    $score = app(FraudDetectionService::class)->analyzeTransaction($transactions[1]);

    $saved = FraudScore::query()->findOrFail($score->id);
    $profile = BehavioralProfile::query()->where('user_id', $user->id)->firstOrFail();
    expect($saved->decision_factors)->not->toHaveKey('error')
        ->and((string) $saved->entity_id)->toBe((string) $transactions[1]->id)
        ->and($saved->entity?->is($transactions[1]))->toBeTrue()
        ->and($saved->behavioral_factors)->not->toBeEmpty()
        ->and((float) $profile->total_transaction_volume)->toBe(12345.0)
        ->and((float) $profile->avg_transaction_amount)->toBe(7422.5)
        ->and((float) $profile->max_transaction_amount)->toBe(12345.0)
        ->and((float) $profile->transaction_amount_std_dev)->toBe(4922.5);
});

it('compares an unusual transaction with the habits of the user', function (): void {
    [$user, $transactions] = userWithTransactions([...array_fill(0, 24, 1000), 900000]);
    BehavioralProfile::query()->forceCreate([
        'user_id'                      => $user->id,
        'typical_transaction_times'    => array_fill(0, 24, 4.17),
        'typical_transaction_days'     => array_fill(0, 7, 14.3),
        'common_locations'             => [['country' => 'LT', 'city' => 'Vilnius']],
        'location_history'             => [],
        'trusted_devices'              => [],
        'primary_country'              => 'LT',
        'is_established'               => true,
        'avg_transaction_amount'       => 1000,
        'transaction_amount_std_dev'   => 100,
        'max_transaction_amount'       => 1100,
        'max_daily_transactions'       => 5,
        'total_transaction_count'      => 40,
        'days_since_first_transaction' => 90,
        'created_at'                   => now()->subDays(90),
    ]);
    config(['fraud.anomaly_detection.enabled' => true]);
    app(RuleEngineService::class)->createDefaultRules();
    $last = $transactions[24];

    $score = app(FraudDetectionService::class)->analyzeTransaction($last, [
        'ip_address'  => '203.0.113.7',
        'ip_country'  => 'BR',
        'device_data' => ['fingerprint_id' => (string) Str::uuid()],
    ]);

    $saved = FraudScore::query()->findOrFail($score->id);
    expect($saved->decision_factors)->not->toHaveKey('error')
        ->and($saved->behavioral_factors['risk_factors'] ?? [])->toContain('unusual_transaction_amount')
        ->and((float) $saved->total_score)->toBeGreaterThan(40.0)
        ->and(AnomalyDetection::query()->where('entity_id', (string) $last->id)->exists())->toBeTrue()
        ->and($last->fresh()?->meta_data['fraud_score_id'] ?? null)->toBe($score->id);
});

it('keeps the decision to block a very risky transaction', function (): void {
    [$user, $transactions] = userWithTransactions([5000]);
    fakeRuleEngine()->shouldReceive('evaluate')->andReturn([
        'total_score' => 100, 'triggered_rules' => ['BLOCK-1'], 'blocking_rules' => ['BLOCK-1'], 'rule_scores' => ['BLOCK-1' => 100], 'rule_details' => [],
    ]);

    $score = app(FraudDetectionService::class)->analyzeTransaction($transactions[0]);

    $saved = FraudScore::query()->findOrFail($score->id);
    expect($saved->decision)->toBe(FraudScore::DECISION_BLOCK)
        ->and($transactions[0]->fresh()?->meta_data['status'] ?? null)->toBe('blocked')
        ->and($saved->fraudCase()->exists())->toBe($saved->isHighRisk());
});

it('adds up the money that moved today, in and out', function (): void {
    [$user, $transactions] = userWithTransactions([2500, -1500]);
    Transaction::query()->whereKey($transactions[0]->id)->update(['created_at' => now()->subDays(2)]);
    Transaction::factory()->forAccount($user->accounts()->firstOrFail())->createOne(['event_properties' => ['amount' => 70000, 'assetCode' => 'BTC']]);
    Transaction::factory()->forAccount(Account::factory()->createOne())->createOne(['event_properties' => ['amount' => 999, 'assetCode' => 'USD']]);

    expect(fraudServiceCall('getDailyTransactionVolume', $user, 'USD'))->toBe(1500.0)
        ->and(fraudServiceCall('getDailyTransactionVolume', $user, 'BTC'))->toBe(70000.0);
});

it('checks a user with a transaction history', function (): void {
    [$user, $transactions] = userWithTransactions([10000, 20000]);

    $history = fraudServiceCall('getTransactionHistory', $user);
    $score = app(FraudDetectionService::class)->analyzeUser($user);

    expect(array_column($history, 'amount'))->toEqualCanonicalizing([10000, 20000])
        ->and($history[0])->toHaveKeys(['id', 'amount', 'currency', 'type', 'status', 'created_at'])
        ->and((string) $score->fresh()?->entity_id)->toBe((string) $user->id)
        ->and($score->score_breakdown)->toHaveKey('suspicious_patterns');
});

it('marks the transaction for review and keeps no half-made analysis when a step breaks', function (): void {
    [, $transactions] = userWithTransactions([5000]);
    fakeRuleEngine()->shouldReceive('evaluate')->andReturnUsing(
        fn () => DB::select('select * from a_table_that_does_not_exist')
    );

    $score = app(FraudDetectionService::class)->analyzeTransaction($transactions[0]);

    $saved = FraudScore::query()->findOrFail($score->id);
    expect($saved->decision)->toBe(FraudScore::DECISION_REVIEW)
        ->and((float) $saved->total_score)->toBe(50.0)
        ->and($saved->decision_factors)->toHaveKey('error');
});

it('sees a withdrawal of almost the whole balance', function (string $type, int $amount, int $left, bool $draining): void {
    [, $transactions] = userWithTransactions([$amount]);
    $service = app(BehavioralAnalysisService::class);

    // The balance is read when the withdrawal is already booked.
    $result = (new ReflectionMethod($service, 'detectAccountDraining'))
        ->invoke($service, $transactions[0], ['type' => $type, 'account_balance' => $left]);

    expect($result)->toBe($draining);
})->with([
    'nine tenths, stored as a negative amount' => ['withdrawal', -9000, 1000, true],
    'nine tenths, stored as a positive amount' => ['withdrawal', 9000, 1000, true],
    'everything'                               => ['withdrawal', 10000, 0, true],
    'half'                                     => ['withdrawal', 5000, 5000, false],
    'a deposit'                                => ['deposit', 9000, 1000, false],
]);

it('knows from the ledger event whether money came in or went out', function (string $event, string $type): void {
    [, $transactions] = userWithTransactions([5000]);
    $transactions[0]->forceFill(['event_class' => $event, 'meta_data' => []])->save();

    $score = app(FraudDetectionService::class)->analyzeTransaction($transactions[0]);

    expect($score->entity_snapshot['type'] ?? null)->toBe($type);
})->with([
    ['asset_balance_added', 'deposit'],
    ['asset_balance_subtracted', 'withdrawal'],
    [App\Domain\Account\Events\MoneySubtracted::class, 'withdrawal'],
    ['asset_balance_aligned', 'unknown'],
]);

it('looks up the device of a transaction', function (): void {
    $service = app(RuleEngineService::class);

    expect((new ReflectionMethod($service, 'isDeviceTrusted'))->invoke($service, (string) Str::uuid()))->toBeFalse()
        ->and((new ReflectionMethod($service, 'isNewDevice'))->invoke($service, (string) Str::uuid()))->toBeFalse();
});

function blockingRules(): void
{
    fakeRuleEngine()->shouldReceive('evaluate')->andReturn([
        'total_score' => 100, 'triggered_rules' => ['BLOCK-1'], 'blocking_rules' => ['BLOCK-1'], 'rule_scores' => ['BLOCK-1' => 100], 'rule_details' => [],
    ]);
}

it('keeps the block when a later step breaks', function (string $service, string $method): void {
    [, $transactions] = userWithTransactions([5000]);
    blockingRules();
    config(['fraud.ml.enabled' => false]);
    $broken = Mockery::mock(app($service))->makePartial();
    $broken->shouldReceive($method)->andReturnUsing(fn () => DB::select('select * from a_table_that_does_not_exist'));
    app()->instance($service, $broken);

    $score = app(FraudDetectionService::class)->analyzeTransaction($transactions[0]);

    $saved = FraudScore::query()->findOrFail($score->id);
    expect($saved->decision)->toBe(FraudScore::DECISION_BLOCK)
        ->and($saved->decision_factors)->not->toHaveKey('error')
        ->and($transactions[0]->fresh()?->meta_data['status'] ?? null)->toBe('blocked');
})->with([
    'the update of the habits' => [BehavioralAnalysisService::class, 'updateProfile'],
]);

it('keeps the block when the fraud case cannot be opened', function (): void {
    [, $transactions] = userWithTransactions([5000]);
    $score = FraudScore::factory()->createOne([
        'entity_id'   => (string) $transactions[0]->id, 'entity_type' => Transaction::class,
        'total_score' => 90, 'risk_level' => FraudScore::RISK_LEVEL_VERY_HIGH, 'decision' => FraudScore::DECISION_BLOCK,
    ]);
    $cases = Mockery::mock(FraudCaseService::class);
    $cases->shouldReceive('createFromFraudScore')->once()->andReturnUsing(fn () => DB::select('select * from a_table_that_does_not_exist'));
    app()->instance(FraudCaseService::class, $cases);

    fraudServiceCall('executeDecision', $transactions[0], $score, FraudScore::DECISION_BLOCK);

    expect($transactions[0]->fresh()?->meta_data['status'] ?? null)->toBe('blocked');
});

it('opens a case for a risky payment in an asset with a long code', function (): void {
    [, $transactions] = userWithTransactions([5000]);
    $score = FraudScore::factory()->createOne([
        'entity_id'       => (string) $transactions[0]->id, 'entity_type' => Transaction::class,
        'total_score'     => 90, 'risk_level' => FraudScore::RISK_LEVEL_VERY_HIGH,
        'entity_snapshot' => ['transaction_id' => $transactions[0]->id, 'amount' => 5000000, 'currency' => 'USDC'],
    ]);

    expect(app(FraudCaseService::class)->createFromFraudScore($score)->fresh()?->currency)->toBe('USDC');
});

it('keeps the habits of a user who moves an asset with many decimals', function (): void {
    [$user, $transactions] = userWithTransactions([5_000_000_000_000_000_000]);

    $score = app(FraudDetectionService::class)->analyzeTransaction($transactions[0]);

    $profile = BehavioralProfile::query()->where('user_id', $user->id)->firstOrFail();
    expect($score->decision_factors)->not->toHaveKey('error')
        ->and((float) $profile->max_transaction_amount)->toBe(5.0e18)
        ->and((float) $profile->total_transaction_volume)->toBe(5.0e18);
});

it('marks the transaction for review when a step breaks with a PHP error', function (): void {
    [, $transactions] = userWithTransactions([5000]);
    fakeRuleEngine()->shouldReceive('evaluate')->andThrow(new TypeError('broken rule'));

    $score = app(FraudDetectionService::class)->analyzeTransaction($transactions[0]);

    expect((float) $score->fresh()?->total_score)->toBe(50.0)
        ->and($score->decision_factors)->toHaveKey('error');
});

it('sees a sleeping account that wakes up in a new country', function (): void {
    [$user, $transactions] = userWithTransactions([1000]);
    $profile = BehavioralProfile::query()->forceCreate([
        'user_id'                      => $user->id,
        'typical_transaction_times'    => array_fill(0, 24, 4.17),
        'typical_transaction_days'     => array_fill(0, 7, 14.3),
        'common_locations'             => [['country' => 'LT', 'city' => 'Vilnius']],
        'location_history'             => [],
        'trusted_devices'              => [],
        'primary_country'              => 'LT',
        'is_established'               => true,
        'total_transaction_count'      => 40,
        'days_since_first_transaction' => 200,
        'created_at'                   => now()->subDays(200),
    ]);
    BehavioralProfile::query()->whereKey($profile->getKey())->toBase()->update(['updated_at' => now()->subDays(120)]);

    $result = app(BehavioralAnalysisService::class)->analyze($user, $transactions[0], ['ip_country' => 'BR']);

    expect($result['risk_factors'])->toContain('dormant_account_active', 'unusual_location')
        ->and($profile->fresh()?->location_history)->toHaveCount(1);
});

it('lets compliance staff check a transaction and a user, and nobody else', function (): void {
    [$user, $transactions] = userWithTransactions([5000]);
    $transactionUrl = "/api/fraud/detection/analyze/transaction/{$transactions[0]->id}";
    $userUrl = "/api/fraud/detection/analyze/user/{$user->id}";

    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    $this->postJson($transactionUrl)->assertForbidden();
    $this->postJson($userUrl)->assertForbidden();

    $officer = User::factory()->createOne();
    $officer->assignRole(Role::findOrCreate(StaffRoles::COMPLIANCE[0], 'web'));
    Sanctum::actingAs($officer, ['read', 'write', 'delete']);
    $this->postJson($transactionUrl, ['device_data' => 'a phone'])->assertUnprocessable()->assertJsonValidationErrors('device_data');
    $this->postJson($transactionUrl, ['device_data' => ['fingerprint_id' => 'not-a-uuid']])
        ->assertOk()->assertJsonMissingPath('fraud_score.decision_factors.error');
    $this->postJson($userUrl)->assertOk();
});

it('reads the limits of a rule in whole units of the asset, for money in and out', function (int $cents, array $fired): void {
    [, $transactions] = userWithTransactions([$cents]);
    app(RuleEngineService::class)->createDefaultRules();

    $score = app(FraudDetectionService::class)->analyzeTransaction($transactions[0]);

    expect($score->decision_factors)->not->toHaveKey('error')
        ->and($score->triggered_rules)->toBe($fired);
})->with([
    '600 dollars'       => [60000, []],
    '30000 dollars'     => [3000000, ['AMT-001']],
    '30000 dollars out' => [-3000000, ['AMT-001']],
]);

it('goes on to the blocking rule when another rule breaks', function (): void {
    $rule = ['description' => 'Test', 'category' => 'amount', 'severity' => 'high', 'conditions' => [], 'actions' => ['flag'], 'base_score' => 50];
    FraudRule::query()->create([...$rule, 'code' => 'BROKEN', 'name' => 'Broken', 'category' => 'geography', 'conditions' => ['high_risk_countries' => 'NG'], 'base_score' => 90]);
    FraudRule::query()->create([...$rule, 'code' => 'BLOCK', 'name' => 'Block', 'thresholds' => ['max_amount' => 10], 'is_blocking' => true]);

    $result = app(RuleEngineService::class)->evaluate(['amount' => 11, 'ip_country' => 'NG']);

    expect($result['blocking_rules'])->toBe(['BLOCK']);
});
