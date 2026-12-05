<?php

/**
 * Admin → System → Users: "Enable cards" and "Disable cards" put a user in or
 * out of the card pilot, and the Cards column shows who is in.
 */

declare(strict_types=1);

use App\Domain\AccountProvisioning\Models\FeatureGrant;
use App\Domain\CardIssuance\Providers\CardProviderSelector;
use App\Domain\Compliance\Models\AuditLog;
use App\Filament\Admin\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    config([
        'cardissuance.providers.enabled'          => 'lepo',
        'cardissuance.providers.lepo_pilot_only'  => true,
        'cardissuance.providers.lepo_pilot_users' => '',
    ]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus(true);

    $this->admin = User::factory()->withAdminRole()->create();
    $this->actingAs($this->admin);
});

it('enables cards for a user from the users table', function (): void {
    $user = User::factory()->create();

    Livewire::test(ListUsers::class)
        ->assertTableActionVisible('enableCards', $user)
        ->assertTableActionHidden('disableCards', $user)
        ->callTableAction('enableCards', $user, ['note' => 'Asked by the owner'])
        ->assertHasNoTableActionErrors()
        ->assertNotified();

    expect(CardProviderSelector::passesLepoPilot($user))->toBeTrue()
        ->and(FeatureGrant::query()->sole()->granted_by)->toBe($this->admin->id)
        ->and(AuditLog::query()->where('action', 'feature_grant.granted')->sole()->metadata)->toMatchArray(['via' => 'admin']);
});

it('disables cards again', function (): void {
    $user = User::factory()->create();
    Livewire::test(ListUsers::class)->callTableAction('enableCards', $user);

    Livewire::test(ListUsers::class)
        ->assertTableActionVisible('disableCards', $user)
        ->callTableAction('disableCards', $user)
        ->assertNotified();

    expect(CardProviderSelector::passesLepoPilot($user))->toBeFalse()
        ->and(FeatureGrant::query()->count())->toBe(0);
});

it('shows who has cards in the Cards column and filter', function (): void {
    $with = User::factory()->create(['name' => 'Has Cards']);
    $without = User::factory()->create(['name' => 'No Cards']);
    Livewire::test(ListUsers::class)->callTableAction('enableCards', $with);

    Livewire::test(ListUsers::class)
        ->assertTableColumnExists('card_pilot')
        ->filterTable('card_pilot', true)
        ->assertCanSeeTableRecords([$with])
        ->assertCanNotSeeTableRecords([$without]);
});
