<?php

declare(strict_types=1);

namespace Tests\MultiConnection\MachinePay;

use App\Domain\MachinePay\Models\MppSpendingLimit;
use App\Domain\MachinePay\Services\MppClientService;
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

    expect($waited)->not->toBeNull()
        ->and($model::query()->pluck($spent)->all())->toBe([80]);
})->with(['mpp for a user', 'mpp without an owner', 'visa cli']);
