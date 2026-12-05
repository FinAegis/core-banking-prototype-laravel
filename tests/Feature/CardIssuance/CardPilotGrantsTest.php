<?php

/**
 * Card pilot membership kept in the database: an operator grants or revokes
 * it, every change leaves an audit row, and the card pilot check honours it
 * next to the older CARD_PROVIDER_LEPO_PILOT_USERS setting.
 */

declare(strict_types=1);

use App\Domain\AccountProvisioning\Enums\GrantedFeature;
use App\Domain\AccountProvisioning\Models\FeatureGrant;
use App\Domain\AccountProvisioning\Services\FeatureGrants;
use App\Domain\CardIssuance\Providers\CardProviderSelector;
use App\Domain\Compliance\Models\AuditLog;
use App\Models\User;

beforeEach(function (): void {
    config([
        'cardissuance.providers.enabled'          => 'lepo',
        'cardissuance.providers.lepo_pilot_only'  => true,
        'cardissuance.providers.lepo_pilot_users' => '',
    ]);
});

it('lets a user through the card pilot once an operator grants cards', function (): void {
    $user = User::factory()->create();
    $operator = User::factory()->create();

    expect(CardProviderSelector::passesLepoPilot($user))->toBeFalse();

    $granted = app(FeatureGrants::class)->grant($user, GrantedFeature::Cards, $operator, 'Friend of the team', 'admin');

    expect($granted)->toBeTrue()
        ->and(CardProviderSelector::passesLepoPilot($user))->toBeTrue()
        ->and((new CardProviderSelector())->providerFor($user))->toBe('lepo');

    $row = FeatureGrant::query()->where('user_id', $user->id)->sole();
    expect($row->feature)->toBe('cards')
        ->and($row->granted_by)->toBe($operator->id)
        ->and($row->note)->toBe('Friend of the team');

    $audit = AuditLog::query()->where('action', 'feature_grant.granted')->where('user_uuid', $user->uuid)->sole();
    expect($audit->new_values)->toBe(['feature' => 'cards'])
        ->and($audit->metadata)->toMatchArray(['operator_user_id' => $operator->id, 'via' => 'admin']);
});

it('takes the user out of the pilot again when the grant is revoked', function (): void {
    $user = User::factory()->create();
    $operator = User::factory()->create();
    $grants = app(FeatureGrants::class);
    $grants->grant($user, GrantedFeature::Cards, $operator, null, 'console');

    expect($grants->revoke($user, GrantedFeature::Cards, $operator, 'console'))->toBeTrue()
        ->and(CardProviderSelector::passesLepoPilot($user))->toBeFalse()
        ->and(FeatureGrant::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'feature_grant.revoked')->where('user_uuid', $user->uuid)->count())->toBe(1);
});

it('does nothing and writes no audit row for a repeated grant or a missing revoke', function (): void {
    $user = User::factory()->create();
    $operator = User::factory()->create();
    $grants = app(FeatureGrants::class);

    expect($grants->revoke($user, GrantedFeature::Cards, $operator, 'console'))->toBeFalse();
    $grants->grant($user, GrantedFeature::Cards, $operator, null, 'console');
    expect($grants->grant($user, GrantedFeature::Cards, $operator, null, 'console'))->toBeFalse()
        ->and(FeatureGrant::query()->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'like', 'feature_grant.%')->count())->toBe(1);
});

it('still honours the users listed in CARD_PROVIDER_LEPO_PILOT_USERS', function (): void {
    $byUuid = User::factory()->create();
    $byEmail = User::factory()->create(['email' => 'Pilot@Example.com']);
    config(['cardissuance.providers.lepo_pilot_users' => $byUuid->uuid . ', pilot@example.com']);

    expect(CardProviderSelector::passesLepoPilot($byUuid))->toBeTrue()
        ->and(CardProviderSelector::passesLepoPilot($byEmail))->toBeTrue()
        ->and(CardProviderSelector::passesLepoPilot(User::factory()->create()))->toBeFalse();
});

it('lets everyone through when the pilot is switched off, grant or not', function (): void {
    config(['cardissuance.providers.lepo_pilot_only' => false]);

    expect(CardProviderSelector::passesLepoPilot(User::factory()->create()))->toBeTrue();
});

it('tells whether a user is on the setting list, so a revoke can warn', function (): void {
    $user = User::factory()->create();
    config(['cardissuance.providers.lepo_pilot_users' => strtoupper((string) $user->uuid)]);

    expect(CardProviderSelector::onLepoPilotSetting($user))->toBeTrue()
        ->and(CardProviderSelector::onLepoPilotSetting(User::factory()->create()))->toBeFalse();
});
