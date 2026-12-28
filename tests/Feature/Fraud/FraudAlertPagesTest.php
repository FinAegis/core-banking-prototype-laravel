<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Fraud\Models\FraudCase;
use App\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function fraudPageUser(string $role): User
{
    Role::findOrCreate($role);
    $user = User::factory()->withPersonalTeam()->createOne();
    $user->assignRole($role);

    return $user;
}

function fraudPageCase(?string $accountUuid): FraudCase
{
    return FraudCase::factory()->create([
        'subject_account_uuid' => $accountUuid,
        'amount'               => '0.00125000',
        'currency'             => 'BTC',
        'related_transactions' => [4242],
        'detection_rules'      => ['velocity_burst'],
        'actions_taken'        => [['action' => 'note', 'note' => 'Called the bank', 'by' => 'Staff', 'timestamp' => now()->toIso8601String()]],
    ]);
}

it('shows a customer the own case without the work of the staff', function (): void {
    $customer = fraudPageUser('customer_private');
    $case = fraudPageCase(Account::factory()->create(['user_uuid' => $customer->uuid])->uuid);

    $this->actingAs($customer)->get(route('fraud.alerts.show', $case))
        ->assertOk()
        ->assertSee('0.00125 BTC')
        ->assertSee('4242')
        ->assertDontSee('velocity_burst')
        ->assertDontSee('Called the bank')
        ->assertDontSee('FRAUD-HELP');
});

it('refuses a customer the case of somebody else and a case without an account', function (): void {
    $customer = fraudPageUser('customer_private');

    $this->actingAs($customer)->get(route('fraud.alerts.show', fraudPageCase(Account::factory()->create()->uuid)))->assertForbidden();
    $this->actingAs($customer)->get(route('fraud.alerts.show', fraudPageCase(null)))->assertForbidden();
});

it('shows the staff the rules and the notes', function (): void {
    $staff = User::factory()->withPersonalTeam()->createOne();
    $staff->givePermissionTo(Permission::findOrCreate('view_fraud_alerts'));

    $this->actingAs($staff)->get(route('fraud.alerts.show', fraudPageCase(null)))
        ->assertOk()
        ->assertSee('velocity_burst')
        ->assertSee('Called the bank');
});

it('ignores a sort field that is not on the list', function (): void {
    $staff = User::factory()->withPersonalTeam()->createOne();
    $staff->givePermissionTo(Permission::findOrCreate('view_fraud_alerts'));

    $this->actingAs($staff)->get(route('fraud.alerts.index', ['sort' => 'no_such_column', 'direction' => 'sideways']))->assertOk();
});
