<?php

declare(strict_types=1);

use App\Domain\Monitoring\Operations\OperationsMarks;
use App\Filament\Admin\Pages\Operations;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/*
 * Admin → System → Operations shows the same checks as the external
 * monitor, so an operator sees what is wrong without reading logs.
 */

beforeEach(function (): void {
    config(['cache.default' => 'array', 'operations.heartbeats' => [], 'wallet.solana.sponsor.secret_key' => '']);
    Http::fake();
    Queue::fake();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus(true);
});

it('shows each check with its state and explanation', function (): void {
    $this->actingAs(User::factory()->withAdminRole()->create());
    app(OperationsMarks::class)->success('scheduler');
    app(OperationsMarks::class)->failure('ledger', 'ledger:verify-balances exited with an error.');

    Livewire::test(Operations::class)
        ->assertOk()
        ->assertSee('Scheduler')
        ->assertSee('Balance check')
        ->assertSee('Needs action')
        ->assertSee('The last run failed');
});

it('is not open to a customer', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get('/admin/operations')->assertRedirect();
});
