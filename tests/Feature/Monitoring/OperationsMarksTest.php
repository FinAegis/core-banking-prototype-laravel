<?php

declare(strict_types=1);

use App\Domain\Monitoring\Operations\OperationsMarks;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * Scheduled jobs record when they last succeeded or failed, and a success
 * also pings the job's BetterStack heartbeat when one is configured. A
 * missing ping is what makes BetterStack alert, so a failed job never pings.
 */

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    Http::fake();
});

function opsScheduleEvent(string $needle): Event
{
    $match = collect(app(Schedule::class)->events())
        ->first(fn (Event $e) => str_contains($e->command ?? '', $needle) || str_contains((string) $e->description, $needle));

    if (! $match instanceof Event) {
        throw new RuntimeException("Expected a scheduled event for {$needle}");
    }

    return $match;
}

it('pings the heartbeat only after a success', function (): void {
    config(['operations.heartbeats.ledger' => 'https://uptime.example.test/api/v1/heartbeat/abc']);
    $marks = app(OperationsMarks::class);

    $marks->failure('ledger', 'exited with an error');
    Http::assertNothingSent();

    $marks->success('ledger');
    Http::assertSent(fn (Request $r) => $r->url() === 'https://uptime.example.test/api/v1/heartbeat/abc');
    expect($marks->read('ledger')['success_at'] ?? null)->not->toBeNull();
});

it('keeps working when the heartbeat cannot be reached', function (): void {
    config(['operations.heartbeats.ledger' => 'https://uptime.example.test/api/v1/heartbeat/abc']);
    Http::fake(fn () => throw new Illuminate\Http\Client\ConnectionException('timeout'));

    app(OperationsMarks::class)->success('ledger');

    expect(app(OperationsMarks::class)->read('ledger')['success_at'] ?? null)->not->toBeNull();
});

it('records the nightly balance check from the schedule', function (): void {
    $event = opsScheduleEvent('ledger:verify-balances');

    $event->finish(app(), 0);
    expect(app(OperationsMarks::class)->read('ledger')['failure_at'] ?? null)->toBeNull();

    $event->finish(app(), 1);
    expect(app(OperationsMarks::class)->read('ledger')['failure_at'] ?? null)->not->toBeNull();
});

it('records the nightly backup from the schedule', function (): void {
    $event = opsScheduleEvent('backup:run');

    $event->finish(app(), 0);

    expect(app(OperationsMarks::class)->read('backup')['success_at'] ?? null)->not->toBeNull();
});

it('records a scheduler run every five minutes', function (): void {
    $event = opsScheduleEvent('scheduler heartbeat');

    expect($event->expression)->toBe('*/5 * * * *');

    $event->run(app());

    expect(app(OperationsMarks::class)->read('scheduler')['success_at'] ?? null)->not->toBeNull();
});
