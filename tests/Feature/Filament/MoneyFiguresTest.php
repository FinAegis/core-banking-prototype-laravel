<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Account\Services\AccountQueryService;
use App\Domain\Asset\Models\ExchangeRate;
use App\Domain\Asset\Services\ExchangeRateService;
use App\Filament\Admin\Resources\AccountResource\Widgets\AccountStatsOverview;
use App\Filament\Admin\Resources\ExchangeRateResource;
use App\Filament\Admin\Resources\ExchangeRateResource\Pages\ListExchangeRates;
use App\Filament\Admin\Widgets\BankOperationsDashboard;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Livewire;

function signInAsPanelAdmin(): void
{
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus(true);
    Auth::login(User::factory()->withAdminRole()->createOne());
}

function historyRow(Account $account, string $type, string $assetCode, int $amount): TransactionProjection
{
    return TransactionProjection::factory()->create([
        'account_uuid' => $account->uuid,
        'type'         => $type,
        'asset_code'   => $assetCode,
        'amount'       => $amount,
    ]);
}

it('reads the history of an account from the transaction projection', function (): void {
    $account = Account::factory()->create();
    $row = historyRow($account, 'deposit', 'USD', 1500);
    historyRow(Account::factory()->create(), 'deposit', 'USD', 900);
    $queries = app(AccountQueryService::class);

    $history = $queries->getTransactionHistory((string) $account->uuid);

    expect($history['total'])->toBe(1)
        ->and($history['transactions'][0]['id'])->toBe((string) $row->uuid)
        ->and($history['transactions'][0]['amount'])->toBe('1500')
        ->and($queries->getTransaction((string) $row->uuid)['account_id'] ?? null)->toBe((string) $account->uuid)
        ->and($queries->getTransaction((string) Str::uuid()))->toBeNull()
        ->and($queries->getTransaction('42'))->toBeNull();
});

it('counts the transactions of the account on its admin page', function (): void {
    signInAsPanelAdmin();
    $account = Account::factory()->create();
    historyRow($account, 'deposit', 'USD', 1500);
    historyRow($account, 'deposit', 'USD', 1500);
    $widget = new AccountStatsOverview();
    $widget->record = $account;

    $stats = (new ReflectionMethod($widget, 'getStats'))->invoke($widget);

    $values = collect($stats)->mapWithKeys(fn (Stat $stat): array => [(string) $stat->getLabel() => (string) $stat->getValue()]);
    expect($values['Total Transactions'])->toBe('2');
});

it('adds up only the transfers in dollars on the bank dashboard', function (): void {
    signInAsPanelAdmin();
    $account = Account::factory()->create();
    historyRow($account, 'transfer_out', 'USD', 123456);
    historyRow($account, 'transfer_out', 'BTC', 900000000);
    historyRow($account, 'transfer_in', 'USD', 123456);
    TransactionProjection::query()->update(['related_account_uuid' => Account::factory()->create()->uuid]);
    // A conversion and a basket booking have no other account.
    historyRow($account, 'transfer_out', 'USD', 500)->update(['related_account_uuid' => null]);

    Livewire::test(BankOperationsDashboard::class)->assertOk()->assertSee('$1,234.56 moved in US dollars');
});

it('never deletes an exchange rate', function (): void {
    signInAsPanelAdmin();
    $rate = ExchangeRate::factory()->create();

    expect(ExchangeRateResource::canDelete($rate))->toBeFalse()
        ->and(ExchangeRateResource::canDeleteAny())->toBeFalse();
    Livewire::test(ListExchangeRates::class)->assertTableActionDoesNotExist('delete')->assertTableBulkActionDoesNotExist('delete');
});

it('does not mark an old rate as fresh when the provider gives none', function (): void {
    signInAsPanelAdmin();
    $rate = ExchangeRate::factory()->create(['source' => 'test-provider', 'valid_at' => now()->subDays(3)]);
    $service = Mockery::mock(ExchangeRateService::class);
    $service->shouldReceive('fetchAndStoreRate')->once()->andReturnNull();
    app()->instance(ExchangeRateService::class, $service);

    Livewire::test(ListExchangeRates::class)->callTableAction('refresh', $rate)->assertNotified('The provider gave no rate');

    expect($rate->refresh()->valid_at->isBefore(now()->subDays(2)))->toBeTrue();
});
