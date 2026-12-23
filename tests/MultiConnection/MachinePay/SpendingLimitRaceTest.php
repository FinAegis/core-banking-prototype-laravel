<?php

declare(strict_types=1);

namespace Tests\MultiConnection\MachinePay;

use App\Domain\MachinePay\Models\MppSpendingLimit;
use App\Domain\MachinePay\Services\MppClientService;
use App\Domain\VirtualsAgent\DataObjects\AgentOnboardingRequest;
use App\Domain\VirtualsAgent\Models\VirtualsAgentProfile;
use App\Domain\VirtualsAgent\Services\AgentOnboardingService;
use App\Domain\VisaCli\Models\VisaCliSpendingLimit;
use App\Domain\VisaCli\Services\VisaCliSpendingLimitService;
use App\Models\User;
use ReflectionMethod;
use Tests\MultiConnection\MultiConnectionTestCase;

it('creates one limit and counts both payments when an agent pays twice at once', function (string $service): void {
    /** @var MultiConnectionTestCase $this */
    $owner = User::factory()->createOne();
    [$model, $pay, $spent] = match ($service) {
        'mpp for a user' => [
            MppSpendingLimit::class,
            fn () => (new ReflectionMethod(MppClientService::class, 'enforceSpendingLimit'))->invoke(app(MppClientService::class), 'agent-1', 40, $owner),
            'spent_today',
        ],
        'mpp without an owner' => [
            MppSpendingLimit::class,
            fn () => (new ReflectionMethod(MppClientService::class, 'enforceSpendingLimit'))->invoke(app(MppClientService::class), 'agent-1', 40, null),
            'spent_today',
        ],
        default => [
            VisaCliSpendingLimit::class,
            fn () => app(VisaCliSpendingLimitService::class)->recordSpending('agent-1', 40),
            'spent_today',
        ],
    };
    $waited = null;
    $armed = true;
    $model::creating(function () use (&$armed, &$waited, $pay): void {
        if ($armed) {
            $armed = false;
            $waited = $this->competeWith($pay);
        }
    });

    $pay();
    $pay();

    expect($waited?->getMessage())->toContain('Please try again')
        ->and($model::query()->pluck($spent)->all())->toBe([80]);
})->with(['mpp for a user', 'mpp without an owner', 'visa cli']);

it('keeps one limit when an agent pays before its sign-up is saved', function (): void {
    /** @var MultiConnectionTestCase $this */
    $owner = User::factory()->createOne();
    $armed = true;
    VirtualsAgentProfile::updating(function () use (&$armed): void {
        if ($armed) {
            $armed = false;
            $this->asAnotherRequest(fn () => app(VisaCliSpendingLimitService::class)->getOrCreateLimit('agent-new'));
        }
    });

    $profile = app(AgentOnboardingService::class)->onboardAgent(new AgentOnboardingRequest(
        virtualsAgentId: 'agent-new',
        employerUserId: $owner->id,
        agentName: 'Agent',
        dailyLimitCents: 700,
    ));

    expect($armed)->toBeFalse()
        ->and(VisaCliSpendingLimit::query()->pluck('daily_limit', 'id')->all())->toBe([$profile->x402_spending_limit_id => 700]);
});
