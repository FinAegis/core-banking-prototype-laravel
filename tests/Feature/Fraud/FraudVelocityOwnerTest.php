<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\Transaction;
use App\Domain\Fraud\Enums\AnomalyType;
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
