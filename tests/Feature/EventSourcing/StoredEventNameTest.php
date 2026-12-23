<?php

declare(strict_types=1);

use App\Domain\Account\Events\MoneyAdded;
use App\Domain\AgentProtocol\Enums\KycVerificationLevel;
use App\Domain\AgentProtocol\Events\AgentKycVerified;
use App\Domain\AgentProtocol\Repositories\AgentProtocolEventRepository;
use App\Domain\AgentProtocol\Services\RegulatoryReportingService;
use App\Domain\Shared\EventSourcing\StoredEventName;
use App\Domain\Treasury\Aggregates\PortfolioAggregate;
use App\Domain\Treasury\Services\PerformanceTrackingService;
use App\Domain\Treasury\Services\PortfolioManagementService;
use App\Domain\Treasury\Services\RebalancingService;
use App\Domain\Treasury\ValueObjects\PortfolioMetrics;
use App\Models\Agent;
use App\Models\RegulatoryReport;
use Illuminate\Support\Str;

beforeEach(fn () => config(['cache.default' => 'array']));

it('knows both names an event can be stored under', function (): void {
    expect(StoredEventName::all(MoneyAdded::class))->toBe(['money_added', MoneyAdded::class])
        ->and(StoredEventName::all('App\Domain\Unknown\Events\NeverMapped'))->toBe(['App\Domain\Unknown\Events\NeverMapped'])
        ->and(StoredEventName::short('money_added'))->toBe('MoneyAdded')
        ->and(StoredEventName::short(MoneyAdded::class))->toBe('MoneyAdded')
        ->and(StoredEventName::short('an_old_name'))->toBe('an_old_name');
});

describe('portfolio history', function (): void {
    beforeEach(function (): void {
        $this->portfolio = app(PortfolioManagementService::class)->createPortfolio('treasury-1', 'Test', [
            'riskProfile'        => 'moderate',
            'rebalanceThreshold' => 5.0,
            'targetReturn'       => 0.07,
        ]);
        $this->rebalance = function (string $at): void {
            $this->travelTo($at);
            PortfolioAggregate::retrieve($this->portfolio)
                ->rebalancePortfolio((string) Str::uuid(), [['assetClass' => 'equities', 'targetWeight' => 100.0, 'currentWeight' => 100.0, 'drift' => 0.0, 'amount' => 1000.0]], 'yearly review', 'an operator')
                ->persist();
        };
    });

    it('lists the rebalances of a portfolio and the days between them', function (): void {
        ($this->rebalance)('2026-12-01 10:00:00');
        ($this->rebalance)('2026-12-11 10:00:00');

        $history = app(RebalancingService::class)->getRebalancingHistory($this->portfolio);
        $metrics = app(RebalancingService::class)->getRebalancingMetrics($this->portfolio);

        expect($history->pluck('event_type')->all())->toBe(['PortfolioRebalanced', 'PortfolioRebalanced'])
            ->and($history->pluck('reason')->unique()->all())->toBe(['yearly review'])
            ->and($metrics['total_rebalances'])->toBe(2)
            ->and((float) $metrics['average_frequency_days'])->toBe(10.0);
    });

    it('lists the recorded performance of a portfolio', function (): void {
        PortfolioAggregate::retrieve($this->portfolio)
            ->recordPerformance((string) Str::uuid(), new PortfolioMetrics(1000.0, 0.05, 1.2, 0.1), 'daily', 'an operator')
            ->persist();

        $service = app(PerformanceTrackingService::class);
        $forCalculations = (new ReflectionMethod($service, 'getPortfolioPerformanceHistory'))->invoke($service, $this->portfolio);

        expect($service->getPerformanceHistory($this->portfolio))->toHaveCount(1)
            ->and((float) $service->getPerformanceHistory($this->portfolio)->first()['metrics']['totalValue'])->toBe(1000.0)
            ->and($forCalculations)->toHaveCount(1)
            ->and((float) $forCalculations->first()['returns'])->toBe(0.05);
    });
});

it('puts the identity check of an agent in its audit report', function (): void {
    $agentId = (string) Str::uuid();
    Agent::factory()->create(['agent_id' => $agentId]);
    app(AgentProtocolEventRepository::class)->persist(
        new AgentKycVerified($agentId, KycVerificationLevel::BASIC, [], 10, now()->addYear(), [], now()),
        $agentId
    );

    $service = app(RegulatoryReportingService::class);
    $result = $service->generateKycAuditReport($agentId);
    $timeline = RegulatoryReport::query()->whereKey($result['report_id'])->firstOrFail()->report_data['kyc_timeline'];
    $statistics = (new ReflectionMethod($service, 'getKycStatistics'))->invoke($service, now()->subDay(), now()->addDay());

    expect(array_column($timeline, 'event'))->toBe(['AgentKycVerified'])
        ->and($statistics['total_verifications'])->toBe(1);
});
