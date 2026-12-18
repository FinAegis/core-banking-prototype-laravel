<?php

declare(strict_types=1);

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Models\CardTopUp;
use App\Domain\Monitoring\Operations\CheckStatus;
use App\Domain\Monitoring\Operations\OperationsCheck;
use App\Domain\Monitoring\Operations\OperationsMarks;
use App\Domain\Monitoring\Operations\OperationsStatus;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * The operations checks behind the external monitor and the admin
 * Operations page. Each check reads our own database and cache only, so a
 * monitor that asks every few minutes costs nothing outside the server.
 */

beforeEach(function (): void {
    config(['cache.default' => 'array', 'operations.heartbeats' => []]);
    Http::fake();
    Queue::fake();
    config(['wallet.solana.sponsor.secret_key' => '']);
});

/**
 * @return array<string, OperationsCheck>
 */
function opsChecks(): array
{
    $checks = [];
    foreach (app(OperationsStatus::class)->checks() as $check) {
        $checks[$check->key] = $check;
    }

    return $checks;
}

function freshMarks(): void
{
    $marks = app(OperationsMarks::class);
    $marks->success('scheduler');
    $marks->success('ledger');
}

it('is ok when every job ran recently and nothing waits', function (): void {
    freshMarks();

    $checks = opsChecks();

    expect(array_keys($checks))->toContain('database', 'cache', 'scheduler', 'queues', 'failed_jobs', 'ledger', 'wallet_sends', 'cards')
        ->and($checks)->not->toHaveKey('backup')
        ->and($checks)->not->toHaveKey('solana_sponsor')
        ->and(OperationsStatus::overall(array_values($checks)))->toBe(CheckStatus::Ok);
    foreach ($checks as $check) {
        expect($check->status)->toBe(CheckStatus::Ok, $check->key . ': ' . $check->detail);
    }
});

/**
 * A queue connection whose waiting jobs are $pending. size() also counts
 * delayed and reserved jobs, so it answers far more and must not be used.
 *
 * @param  Closure(string): int  $pending
 */
function fakeQueue(Closure $pending): void
{
    Queue::shouldReceive('connection')->andReturn(new class ($pending) {
        public function __construct(private readonly Closure $pending)
        {
        }

        public function pendingSize(?string $queue = null): int
        {
            return ($this->pending)((string) $queue);
        }

        public function size(?string $queue = null): int
        {
            return 5000;
        }
    });
}

it('counts only the jobs that wait, not the delayed ones', function (): void {
    freshMarks();
    fakeQueue(fn (string $queue): int => 0);

    $check = opsChecks()['queues'];

    expect($check->status)->toBe(CheckStatus::Ok)
        ->and($check->detail)->toBe('No job is waiting.');
});

it('keeps the job records when the cache is cleared at a deploy', function (): void {
    app(OperationsMarks::class)->failure('ledger', 'A balance differs.');
    Illuminate\Support\Facades\Cache::flush();

    expect(opsChecks()['ledger']->status)->toBe(CheckStatus::Fail);
});

it('words a fresh scheduler run and a single waiting job as a person would', function (): void {
    freshMarks();
    fakeQueue(fn (string $queue): int => $queue === 'webhooks' ? 1 : 0);

    $checks = opsChecks();

    expect($checks['scheduler']->detail)->toBe('The scheduler last ran less than a minute ago.')
        ->and($checks['queues']->detail)->toBe('1 job is waiting, in the webhooks queue.');
});

it('fails when the scheduler stopped recording runs', function (): void {
    freshMarks();
    $this->travel(25)->minutes();
    app(OperationsMarks::class)->success('ledger');

    $check = opsChecks()['scheduler'];

    expect($check->status)->toBe(CheckStatus::Fail)
        ->and($check->detail)->toContain('25 minutes');
});

it('warns when the scheduler has not recorded a run yet', function (): void {
    expect(opsChecks()['scheduler']->status)->toBe(CheckStatus::Warn);
});

it('fails when the last balance check failed', function (): void {
    freshMarks();
    app(OperationsMarks::class)->failure('ledger', 'ledger:verify-balances exited with an error.');

    $check = opsChecks()['ledger'];

    expect($check->status)->toBe(CheckStatus::Fail)
        ->and($check->detail)->toContain('failed');
});

it('fails when the balance check has not succeeded for more than 26 hours', function (): void {
    freshMarks();
    $this->travel(27)->hours();
    app(OperationsMarks::class)->success('scheduler');

    expect(opsChecks()['ledger']->status)->toBe(CheckStatus::Fail);
});

it('checks the nightly backup only where it is scheduled', function (): void {
    freshMarks();
    app()->detectEnvironment(fn () => 'production');

    $check = opsChecks()['backup'];
    expect($check->status)->toBe(CheckStatus::Warn);

    app(OperationsMarks::class)->success('backup');
    expect(opsChecks()['backup']->status)->toBe(CheckStatus::Ok);

    app(OperationsMarks::class)->failure('backup', 'backup:run failed.');
    expect(opsChecks()['backup']->status)->toBe(CheckStatus::Fail);
});

it('warns on a failed job in the last hour and fails on many', function (): void {
    freshMarks();
    $failed = fn (int $n) => DB::table('failed_jobs')->insert(array_map(fn (int $i) => [
        'uuid'       => (string) Str::uuid(),
        'connection' => 'redis',
        'queue'      => 'default',
        'payload'    => '{}',
        'exception'  => 'RuntimeException',
        'failed_at'  => now()->subMinutes(5),
    ], range(1, $n)));

    $failed(1);
    expect(opsChecks()['failed_jobs']->status)->toBe(CheckStatus::Warn);

    $failed(24);
    expect(opsChecks()['failed_jobs']->status)->toBe(CheckStatus::Fail);
});

it('fails when the Solana sponsor balance is below its threshold', function (): void {
    freshMarks();
    config(['wallet.solana.sponsor.secret_key' => 'configured']);

    expect(opsChecks()['solana_sponsor']->status)->toBe(CheckStatus::Warn);

    app(OperationsMarks::class)->success('solana_sponsor', ['lamports' => 50_000_000, 'threshold' => 100_000_000]);
    $check = opsChecks()['solana_sponsor'];
    expect($check->status)->toBe(CheckStatus::Fail)
        ->and($check->detail)->toContain('0.05 SOL');

    app(OperationsMarks::class)->success('solana_sponsor', ['lamports' => 587_800_000, 'threshold' => 100_000_000]);
    expect(opsChecks()['solana_sponsor']->status)->toBe(CheckStatus::Ok);
});

it('warns when a submitted send waits more than 30 minutes', function (): void {
    freshMarks();
    $user = User::factory()->create();
    WalletSendRecord::query()->create([
        'public_id'         => 'ws_' . Str::random(12),
        'user_id'           => $user->id,
        'network'           => 'polygon',
        'asset'             => 'USDC',
        'amount'            => '1.00',
        'recipient_address' => '0x' . str_repeat('a', 40),
        'sender_address'    => '0x' . str_repeat('b', 40),
        'status'            => WalletSendRecord::STATUS_SUBMITTED,
        'submitted_at'      => now()->subMinutes(45),
    ]);

    $check = opsChecks()['wallet_sends'];

    expect($check->status)->toBe(CheckStatus::Warn)
        ->and($check->detail)->toContain('1 send');
});

it('warns when a card top-up needs an operator', function (): void {
    freshMarks();
    $user = User::factory()->create();
    $cardholder = new Cardholder();
    $cardholder->forceFill([
        'user_id'    => $user->id,
        'provider'   => 'lepo',
        'first_name' => 'Test',
        'last_name'  => 'Holder',
        'email'      => 'holder@example.com',
        'kyc_status' => 'verified',
    ])->save();
    $card = Card::create([
        'user_id'           => $user->id, 'cardholder_id' => $cardholder->id, 'issuer' => 'lepo', 'status' => 'active',
        'issuer_card_token' => '555', 'last4' => '1234', 'network' => 'visa', 'currency' => 'USD',
    ]);
    CardTopUp::create([
        'user_id' => $user->id, 'card_id' => $card->id, 'provider' => 'lepo', 'source' => 'app', 'asset' => 'USDC',
        'network' => 'polygon', 'amount' => '25.000000', 'deposit_address' => '0xpoly',
        'status'  => CardTopUp::STATUS_NEEDS_ATTENTION, 'expires_at' => now(),
    ]);

    $check = opsChecks()['cards'];

    expect($check->status)->toBe(CheckStatus::Warn)
        ->and($check->detail)->toContain('1 card top-up');
});

it('turns a check that throws into a failure instead of an error page', function (): void {
    freshMarks();
    fakeQueue(fn (string $queue): int => throw new RuntimeException('connection refused'));

    $check = opsChecks()['queues'];

    expect($check->status)->toBe(CheckStatus::Fail)
        ->and($check->detail)->toContain('could not');
});
