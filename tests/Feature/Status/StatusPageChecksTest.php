<?php

declare(strict_types=1);

use App\Models\SystemHealthCheck;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * The status page reports whether the website and the app interface answer.
 * The scheduled check of the app interface used to call /api/status, which
 * is the status report itself and adds up 30 days of checks on every call.
 * It always took more than half a second, so the interface was never shown
 * as working. The check now calls the light /api/health address.
 */

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    Cache::flush();
});

it('checks the app interface through the light health address, not the status report', function (): void {
    Http::fake(['*' => Http::response(['status' => 'healthy'], 200)]);
    app()['env'] = 'production';

    try {
        $this->artisan('system:health-check')->assertSuccessful();
    } finally {
        app()['env'] = 'testing';
    }

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/health'));
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/status'));

    $api = SystemHealthCheck::where('service', 'api')->latest('id')->first();
    expect($api)->not->toBeNull()
        ->and($api?->status)->not->toBe('down');
});

it('counts a slow answer as available in the 30-day figures', function (): void {
    foreach (['operational', 'degraded', 'down', 'operational'] as $i => $status) {
        SystemHealthCheck::create([
            'service'    => 'api',
            'check_type' => 'scheduled',
            'status'     => $status,
            'checked_at' => now()->subHours($i + 1),
        ]);
    }

    // Three of the four checks got an answer; only the one that got none counts against it.
    expect(SystemHealthCheck::calculateUptime('api', 30))->toBe(75.0);

    $page = (string) $this->get('/status')->assertOk()->getContent();
    $text = (string) preg_replace('/\s+/', ' ', strip_tags($page));

    expect($text)->toContain('75%')
        ->and($text)->toContain('Checks answered in 30 days')
        ->and($text)->not->toContain('Checks passed in 30 days');
});

it('reuses the 30-day figures for a few minutes instead of adding them up on every view', function (): void {
    SystemHealthCheck::create([
        'service'    => 'web',
        'check_type' => 'scheduled',
        'status'     => 'operational',
        'checked_at' => now()->subMinutes(2),
    ]);

    $this->get('/api/status')->assertOk();

    DB::enableQueryLog();
    $this->get('/api/status')->assertOk();
    $counts = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains(strtolower($query['query']), 'count('));
    DB::disableQueryLog();

    expect($counts)->toHaveCount(0);
});
