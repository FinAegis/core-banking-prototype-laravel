<?php

declare(strict_types=1);

use App\Domain\Monitoring\Operations\OperationsMarks;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * GET /api/v1/ops/health is what the external monitor (BetterStack) asks
 * every few minutes. It answers only with the secret token in the
 * X-Ops-Token header; without the token it looks like any missing page.
 */

beforeEach(function (): void {
    config(['cache.default' => 'array', 'operations.heartbeats' => [], 'wallet.solana.sponsor.secret_key' => '']);
    Http::fake();
    Queue::fake();
});

it('does not exist while no token is configured', function (): void {
    config(['operations.health_token' => '']);

    $this->getJson('/api/v1/ops/health', ['X-Ops-Token' => ''])->assertNotFound();
});

it('looks like a missing page without the right token', function (): void {
    config(['operations.health_token' => str_repeat('t', 40)]);

    $this->getJson('/api/v1/ops/health')->assertNotFound();
    $this->getJson('/api/v1/ops/health', ['X-Ops-Token' => str_repeat('x', 40)])->assertNotFound();
});

it('answers 200 with every check when nothing is wrong', function (): void {
    config(['operations.health_token' => str_repeat('t', 40)]);
    app(OperationsMarks::class)->success('scheduler');
    app(OperationsMarks::class)->success('ledger');

    $this->getJson('/api/v1/ops/health', ['X-Ops-Token' => str_repeat('t', 40)])
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('status', 'ok')
        ->assertJsonFragment(['key' => 'scheduler', 'status' => 'ok']);
});

it('answers 503 when a check fails, so the monitor alerts', function (): void {
    config(['operations.health_token' => str_repeat('t', 40)]);
    app(OperationsMarks::class)->success('scheduler');
    app(OperationsMarks::class)->failure('ledger', 'ledger:verify-balances exited with an error.');

    $this->getJson('/api/v1/ops/health', ['X-Ops-Token' => str_repeat('t', 40)])
        ->assertStatus(503)
        ->assertJsonPath('status', 'fail')
        ->assertJsonFragment(['key' => 'ledger', 'status' => 'fail']);
});

it('answers 200 while only warnings are open', function (): void {
    config(['operations.health_token' => str_repeat('t', 40)]);
    app(OperationsMarks::class)->success('ledger');

    $this->getJson('/api/v1/ops/health', ['X-Ops-Token' => str_repeat('t', 40)])
        ->assertOk()
        ->assertJsonPath('status', 'warn');
});

it('keeps the health token out of Telescope', function (): void {
    expect(config('telescope.ignore_paths'))->toContain('api/v1/ops/health')
        ->and(config('telescope.ignore_paths'))->toContain('v1/ops/health');
});
