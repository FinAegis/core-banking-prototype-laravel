<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

/*
 * Since v7.18.0 nobody can add liquidity, so no position exists to reward.
 * The hourly reward run is no longer scheduled; market making still is.
 */
it('no longer schedules the liquidity reward run', function (): void {
    expect(config('trading.enabled'))->toBeTrue();

    $commands = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command);

    expect($commands->contains(fn (string $c) => str_contains($c, 'liquidity:distribute-rewards')))->toBeFalse()
        ->and($commands->contains(fn (string $c) => str_contains($c, 'liquidity:update-market-making')))->toBeTrue();
});
