<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\Turnover;
use App\Domain\Account\Repositories\TurnoverRepository;
use App\Domain\Monitoring\Services\EventStoreService;
use App\Domain\Monitoring\Services\PrometheusExporter;
use App\Domain\Performance\Models\PerformanceMetric;
use App\Domain\Performance\Services\MetricsCollectorService;
use App\Domain\Performance\Services\PerformanceReportService;
use App\Filament\Admin\Resources\AccountResource\Widgets\AccountGrowthChart;
use App\Filament\Admin\Resources\AccountResource\Widgets\RecentTransactionsChart;
use App\Http\Controllers\Api\WorkflowMonitoringController;
use App\Services\DynamicRateLimitService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Workflow\Models\StoredWorkflow;

beforeEach(function (): void {
    config(['cache.default' => 'array']);
});

function monitoringQuery(object $target, string $method, mixed ...$arguments): mixed
{
    return (new ReflectionMethod($target, $method))->invoke($target, ...$arguments);
}

it('adds bookings of one day to one turnover', function (): void {
    $account = Account::factory()->create();
    $turnovers = app(TurnoverRepository::class);

    $first = $turnovers->incrementForDateById(now(), $account->uuid, 100);
    $second = $turnovers->incrementForDateById(now(), $account->uuid, -30);
    $turnovers->incrementForDateById(now()->subDay(), $account->uuid, 7);

    expect((int) $first->count)->toBe(1)
        ->and((int) $first->amount)->toBe(100)
        ->and($second->id)->toBe($first->id)
        ->and((int) $second->count)->toBe(2)
        ->and((int) $second->amount)->toBe(70)
        ->and((int) $second->credit)->toBe(100)
        ->and((int) $second->debit)->toBe(30)
        ->and($second->created_at)->not->toBeNull()
        ->and(Turnover::where('account_uuid', $account->uuid)->count())->toBe(2);
});

it('shows a new account in every period of the growth chart', function (string $today, string $period): void {
    Account::query()->update(['created_at' => '2020-01-01 00:00:00']);
    $this->travelTo($today);
    $before = Account::count();
    Account::factory()->count(2)->create();

    $data = monitoringQuery(new AccountGrowthChart(), 'getGrowthData', $period);

    expect((int) $data->sum('new'))->toBe(2)
        ->and((int) $data->last()['new'])->toBe(2)
        ->and((int) $data->last()['cumulative'])->toBe($before + 2);
})->with(['a Wednesday' => '2026-12-23 10:30:00', 'the first day of a year' => '2027-01-01 00:05:00', 'the last day of a month' => '2026-03-31 23:50:00'])
    ->with(['7d', '30d', '90d', '365d']);

it('shows a new movement in every period of the transaction chart', function (string $period): void {
    $this->travelTo('2026-12-23 10:30:00');
    foreach ([['MoneyAdded', now()], ['MoneyAdded', now()], ['MoneySubtracted', now()], ['MoneyTransferred', now()->subDay()->addMinute()]] as $i => [$event, $at]) {
        DB::table('transactions')->insert([
            'aggregate_uuid'    => (string) Str::uuid(),
            'aggregate_version' => 1,
            'event_version'     => 1,
            'event_class'       => 'App\Domain\Account\Events\\' . $event,
            'event_properties'  => '{}',
            'meta_data'         => '{}',
            'created_at'        => $at,
        ]);
    }

    $data = monitoringQuery(new RecentTransactionsChart(), 'getTransactionData', $period);

    // The movement of yesterday at the same hour is not counted as one of today.
    expect((int) $data->last()['deposits'])->toBe(2)
        ->and((int) $data->last()['withdrawals'])->toBe(1)
        ->and((int) $data->last()['transfers'])->toBe(0)
        ->and((int) $data->sum('deposits'))->toBe(2)
        ->and((int) $data->sum('transfers'))->toBe(1);
})->with(['24h', '7d', '30d', '90d']);

it('counts the events of each minute', function (): void {
    $this->travelTo('2026-12-23 10:30:30');
    foreach (['10:30:05', '10:30:20', '10:29:59', '08:00:00'] as $i => $time) {
        DB::table('stored_events')->insert([
            'aggregate_uuid'    => (string) Str::uuid(),
            'aggregate_version' => 1,
            'event_version'     => 1,
            'event_class'       => 'monitoring_test',
            'event_properties'  => '{}',
            'meta_data'         => '{}',
            'created_at'        => "2026-12-23 {$time}",
        ]);
    }

    $throughput = app(EventStoreService::class)->getEventThroughput('stored_events');

    expect(array_map(intval(...), $throughput))->toMatchArray(['2026-12-23 10:29' => 1, '2026-12-23 10:30' => 2])
        ->and($throughput)->not->toHaveKey('2026-12-23 08:00');
});

it('counts the metrics of today', function (): void {
    $this->travelTo('2026-12-23 10:30:00');
    foreach ([['2026-12-23 00:00:00', 100], ['2026-12-23 10:00:00', 200], ['2026-12-22 23:59:59', 300], ['2026-12-20 12:00:00', 900]] as [$at, $value]) {
        $metric = new PerformanceMetric(['metric_id' => 'm', 'system_id' => 's', 'name' => 'n', 'value' => $value, 'type' => 'response_time', 'recorded_at' => $at]);
        $metric->created_at = $at;
        $metric->save();
    }

    expect(app(PerformanceReportService::class)->getSummary())
        ->toBe(['total_metrics' => 4, 'metrics_today' => 2, 'avg_response_time' => 200.0]);
});

it('measures how long workflows run', function (): void {
    foreach ([['Slow', 'completed', 90], ['Slow', 'completed', 60], ['Quick', 'failed', 10]] as [$class, $status, $seconds]) {
        $workflow = new StoredWorkflow();
        $workflow->timestamps = false;
        $workflow->forceFill(['class' => $class, 'status' => 'created', 'created_at' => '2026-12-23 10:00:00.250000', 'updated_at' => now()])->save();
        DB::table($workflow->getTable())->where('id', $workflow->id)->update([
            'status'     => $status,
            'updated_at' => now()->parse('2026-12-23 10:00:00.250000')->addSeconds($seconds)->format('Y-m-d H:i:s.u'),
        ]);
    }

    $controller = app(WorkflowMonitoringController::class);
    $types = collect(monitoringQuery($controller, 'getWorkflowTypeMetrics'))->keyBy('class');
    $performance = monitoringQuery($controller, 'getPerformanceMetrics');

    expect((int) $types['Slow']['executions'])->toBe(2)
        ->and($types['Slow']['avg_duration_seconds'])->toBe(75.0)
        ->and($types['Quick']['avg_duration_seconds'])->toBe(10.0)
        ->and(array_column($performance['slow_workflows'], 'duration_seconds'))->toBe([90, 60])
        ->and($performance['average_duration_by_status'])->toEqual(['completed' => 75.0, 'failed' => 10.0])
        ->and(monitoringQuery($controller, 'getAverageDuration', now()->parse('2026-12-01')))->toBe(53.33);
});

it('reports how the database performs', function (): void {
    PerformanceMetric::create(['metric_id' => 'm', 'system_id' => 's', 'name' => 'database.query', 'value' => 12.5, 'type' => 'timer', 'recorded_at' => now()]);

    $performance = monitoringQuery(app(MetricsCollectorService::class), 'getDatabasePerformance', now()->subHour());

    expect($performance['avg_query_time'])->toBe(12.5)
        ->and($performance['max_query_time'])->toBe(12.5)
        ->and($performance['connection_count'])->toBeInt()
        ->and($performance['connection_count'] > 0)->toBe(DB::getDriverName() !== 'sqlite');
});

it('reads the number of database connections', function (): void {
    $log = Log::spy();
    $load = monitoringQuery(app(DynamicRateLimitService::class), 'getDatabaseLoad');
    $metrics = monitoringQuery(app(PrometheusExporter::class), 'exportInfrastructureMetrics');

    expect(preg_match('/^infra_db_connections (\d+)$/m', $metrics, $match))->toBe(1);
    if (DB::getDriverName() === 'sqlite') {
        // SQLite has no server: the load counts as half, as before.
        expect($load)->toBe(0.5)->and((int) ($match[1] ?? 0))->toBe(0);
    } else {
        expect($load)->toBeGreaterThan(0.0)->toBeLessThanOrEqual(1.0)->and((int) ($match[1] ?? 0))->toBeGreaterThan(0);
    }
    $log->shouldNotHaveReceived('warning');
});
