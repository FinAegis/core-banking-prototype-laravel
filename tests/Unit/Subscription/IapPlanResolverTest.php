<?php

declare(strict_types=1);

use App\Domain\Subscription\Iap\IapPlanResolver;

uses(Tests\TestCase::class);

it('maps the three Apple products to the three plans', function (): void {
    $resolver = new IapPlanResolver();

    expect($resolver->forApple('zelta_pro_monthly'))->toBe('pro_monthly')
        ->and($resolver->forApple('zelta_pro_semiannual'))->toBe('pro_semiannual')
        ->and($resolver->forApple('zelta_pro_annual'))->toBe('pro_annual');
});

it('maps the Google subscription by its base plan', function (): void {
    $resolver = new IapPlanResolver();

    expect($resolver->forGoogle('zelta_pro', 'monthly'))->toBe('pro_monthly')
        ->and($resolver->forGoogle('zelta_pro', 'semiannual'))->toBe('pro_semiannual')
        ->and($resolver->forGoogle('zelta_pro', 'annual'))->toBe('pro_annual');
});

it('still maps the legacy Google product ids', function (): void {
    $resolver = new IapPlanResolver();

    expect($resolver->forGoogle('zelta_pro_monthly', null))->toBe('pro_monthly')
        ->and($resolver->forGoogle('zelta_pro_annual', null))->toBe('pro_annual');
});

it('answers null for anything it does not know', function (): void {
    $resolver = new IapPlanResolver();

    expect($resolver->forApple('zelta_pro_quarterly'))->toBeNull()
        ->and($resolver->forApple(''))->toBeNull()
        ->and($resolver->forGoogle('zelta_pro', null))->toBeNull()
        ->and($resolver->forGoogle('zelta_pro', 'weekly'))->toBeNull()
        ->and($resolver->forGoogle('other_sub', 'monthly'))->toBeNull();
});

it('follows renamed store products from the configuration', function (): void {
    config([
        'subscription.iap.apple.product_ids.semiannual_pro' => 'pro_six_months',
        'subscription.iap.google.subscription_id'           => 'pro_sub',
        'subscription.iap.google.base_plans.semiannual'     => 'six-months',
    ]);
    $resolver = new IapPlanResolver();

    expect($resolver->forApple('pro_six_months'))->toBe('pro_semiannual')
        ->and($resolver->forGoogle('pro_sub', 'six-months'))->toBe('pro_semiannual')
        ->and($resolver->forGoogle('zelta_pro', 'semiannual'))->toBeNull();
});

it('names the period of each plan', function (): void {
    expect(IapPlanResolver::period('pro_monthly'))->toBe('monthly')
        ->and(IapPlanResolver::period('pro_semiannual'))->toBe('semiannual')
        ->and(IapPlanResolver::period('pro_annual'))->toBe('annual')
        ->and(IapPlanResolver::period(null))->toBeNull()
        ->and(IapPlanResolver::period('monthly_pro'))->toBeNull();
});
