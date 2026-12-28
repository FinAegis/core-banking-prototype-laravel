<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\Transaction;
use App\Domain\Fraud\Enums\AnomalyType;
use App\Domain\Fraud\Enums\DetectionMethod;
use App\Domain\Fraud\Models\AnomalyDetection;
use App\Domain\Fraud\Models\BehavioralProfile;
use App\Domain\Fraud\Services\AnomalyDetectionOrchestrator;
use App\Domain\Fraud\Services\FraudDetectionService;
use App\Domain\Fraud\Services\RuleEngineService;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

// Accounts belong to a user through accounts.user_uuid. The velocity checks
// matched accounts.user_id (a nullable treasury link that regular accounts
// leave empty) against users.id, so they always counted zero transactions.

it('counts the transactions of all accounts the user owns today', function (): void {
    config(['cache.default' => 'array']);
    Cache::flush();

    $user = User::factory()->create();
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    Transaction::factory()->forAccount($account)->count(2)->create();

    $other = Account::factory()->create(['user_uuid' => User::factory()->create()->uuid]);
    Transaction::factory()->forAccount($other)->create();

    $service = app(FraudDetectionService::class);
    $count = (new ReflectionMethod($service, 'getDailyTransactionCount'))->invoke($service, $user);

    expect($count)->toBe(2);
});

it('counts only the minutes of the window', function (): void {
    config(['cache.default' => 'array']);
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    Transaction::factory()->forAccount($account)->count(6)->create(['created_at' => now()->subMinutes(30)]);

    $windows = app(RuleEngineService::class)->evaluateSlidingWindows(['user' => ['id' => $user->id]]);

    expect($windows['5m']['count'])->toBe(0)
        ->and($windows['1h']['count'])->toBe(6);
});

it('reports an anomaly when a window is exceeded', function (): void {
    config(['cache.default' => 'array', 'fraud.anomaly_detection.enabled' => true]);
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    Transaction::factory()->forAccount($account)->count(11)->create();

    $result = app(AnomalyDetectionOrchestrator::class)->detectAnomalies(['user' => ['id' => $user->id]]);

    $velocity = collect($result['anomalies'] ?? $result['results'] ?? [])->firstWhere('anomaly_type', AnomalyType::Velocity);
    expect($velocity)->not->toBeNull()
        ->and($velocity['score'])->toBe(88.0); // 11 of at most 5 in five minutes
});

it('compares the volume with the window limits in whole units', function (int $cents, array $scores): void {
    config(['cache.default' => 'array', 'fraud.anomaly_detection.enabled' => true]);
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    $transaction = Transaction::factory()->forAccount($account)->createOne([
        'event_properties' => ['amount' => $cents, 'assetCode' => 'USD', 'metadata' => []],
    ]);

    $check = app(FraudDetectionService::class)->analyzeTransaction($transaction);

    $velocity = AnomalyDetection::query()->where('fraud_score_id', $check->id)->where('anomaly_type', AnomalyType::Velocity)->get();
    expect($velocity->map(fn (AnomalyDetection $anomaly): float => (float) $anomaly->anomaly_score)->all())->toBe($scores);
})->with([
    '30,000 dollars are within the limit of 250,000' => [3_000_000, []],
    '300,000 dollars are over it'                    => [30_000_000, [48.0]],
]);

it('reports a burst against the average of the customer', function (int $payments, bool $burst): void {
    config(['cache.default' => 'array']);
    $profile = new BehavioralProfile();
    $profile->forceFill(['is_established' => true, 'total_transaction_count' => 60, 'created_at' => now()->subDays(30)]);
    expect($profile->averageTransactionsPerDay())->toEqualWithDelta(2.0, 0.01);

    $detector = app(AnomalyDetectionOrchestrator::class);
    $result = (new ReflectionMethod($detector, 'runVelocityDetection'))->invoke($detector, ['hourly_transaction_count' => $payments], $profile);

    expect(($result['detection_method'] ?? null) === DetectionMethod::BurstDetection)->toBe($burst);
})->with([
    'one payment is no burst'         => [1, false],
    'six payments in an hour are one' => [6, true],
]);
