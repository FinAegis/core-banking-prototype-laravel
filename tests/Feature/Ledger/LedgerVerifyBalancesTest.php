<?php

declare(strict_types=1);

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\DataObjects\AccountUuid;
use App\Domain\Account\DataObjects\Money;
use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Asset\Aggregates\AssetTransferAggregate;
use App\Domain\Asset\Models\Asset;
use App\Domain\Asset\Services\AssetTransactionBooking;
use App\Domain\Asset\Services\AssetTransferBooking;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Support\LedgerBalances;

/*
 * ledger:align-balances brings each account's stream in line with the
 * balances written before the stream was the truth (once, at deploy).
 * ledger:verify-balances then checks every day that each account_balances row
 * equals its account stream, and lists old completed records that never
 * moved money.
 */

beforeEach(function (): void {
    Asset::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
    Asset::query()->firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
});

function lvAccount(): Account
{
    return Account::factory()->create(['uuid' => (string) Str::uuid(), 'frozen' => false]);
}

it('verify passes after align plus postings', function (): void {
    $from = lvAccount();
    $to = lvAccount();
    // A balance written before the stream was the truth.
    AccountBalance::query()->create(['account_uuid' => $from->uuid, 'asset_code' => 'USD', 'balance' => 9_000]);

    $this->artisan('ledger:align-balances', ['--apply' => true])->assertSuccessful();
    app(AssetTransferBooking::class)->book((string) Str::uuid(), $from->uuid, $to->uuid, 'USD', 'USD', 4_000, 4_000, 1.0);
    app(AssetTransactionBooking::class)->deposit((string) Str::uuid(), $to->uuid, 'EUR', 300, 'Deposit');

    $this->artisan('ledger:verify-balances')
        ->expectsOutputToContain('All account balances match their streams.')
        ->assertExitCode(0);
});

it('verify fails and names the row when a balance is changed outside the service', function (): void {
    $account = lvAccount();
    LedgerBalances::seed($account->uuid, 'USD', 1_000);
    AccountBalance::query()->where('account_uuid', $account->uuid)->update(['balance' => 1_500]);

    $this->artisan('ledger:verify-balances')
        ->expectsOutputToContain($account->uuid)
        ->assertExitCode(1);

    expect(Artisan::call('ledger:verify-balances', ['--json' => true]))->toBe(1);
    $json = json_decode(trim(Artisan::output()), true);
    expect($json['mismatches'][0])->toMatchArray([
        'account_uuid' => $account->uuid,
        'asset_code'   => 'USD',
        'stream'       => 1_000,
        'row'          => 1_500,
    ]);
});

it('verify reports a stream balance that has no row', function (): void {
    $account = lvAccount();
    AssetTransactionAggregate::retrieve($account->uuid)->align('EUR', 700)->persist();

    $this->artisan('ledger:verify-balances')
        ->expectsOutputToContain($account->uuid)
        ->assertExitCode(1);
});

it('verify lists an old completed transfer event that never moved money', function (): void {
    $from = lvAccount();
    $to = lvAccount();
    $transferId = (string) Str::uuid();
    // A record written straight on the aggregate, as before this change.
    AssetTransferAggregate::retrieve($transferId)
        ->initiate(new AccountUuid($from->uuid), new AccountUuid($to->uuid), 'USD', 'USD', new Money(500), new Money(500), 1.0)
        ->complete($transferId)
        ->persist();

    expect(Artisan::call('ledger:verify-balances', ['--json' => true]))->toBe(0);
    $json = json_decode(trim(Artisan::output()), true);

    expect($json['mismatches'])->toBe([])
        ->and(array_column($json['unapplied_records'], 'aggregate_uuid'))->toBe([$transferId]);
});

it('align is a dry run without --apply, and a second --apply run records nothing', function (): void {
    $account = lvAccount();
    AccountBalance::query()->create(['account_uuid' => $account->uuid, 'asset_code' => 'USD', 'balance' => 2_000]);

    $this->artisan('ledger:align-balances')
        ->expectsOutputToContain('Dry run')
        ->assertSuccessful();
    expect(AssetTransactionAggregate::retrieve($account->uuid)->getBalance('USD'))->toBe(0)
        ->and(LedgerPosting::query()->where('kind', 'align')->count())->toBe(0);

    $this->artisan('ledger:align-balances', ['--apply' => true])->assertSuccessful();
    $this->artisan('ledger:align-balances', ['--apply' => true])
        ->expectsOutputToContain('Nothing to align.')
        ->assertSuccessful();

    expect(AssetTransactionAggregate::retrieve($account->uuid)->getBalance('USD'))->toBe(2_000)
        ->and(AccountBalance::query()->where('account_uuid', $account->uuid)->value('balance'))->toBe(2_000)
        ->and(LedgerPosting::query()->where('kind', 'align')->count())->toBe(1)
        ->and(TransactionProjection::query()->where('account_uuid', $account->uuid)->count())->toBe(0);
});

it('event:replay of all balance projectors leaves balances and history unchanged', function (): void {
    $from = lvAccount();
    $to = lvAccount();
    LedgerBalances::seed($from->uuid, 'USD', 10_000);
    app(AssetTransferBooking::class)->book((string) Str::uuid(), $from->uuid, $to->uuid, 'USD', 'USD', 2_500, 2_500, 1.0);
    app(AssetTransactionBooking::class)->deposit((string) Str::uuid(), $to->uuid, 'USD', 100, 'Deposit');
    $history = TransactionProjection::query()->count();

    $this->artisan('event:replay')
        ->expectsConfirmation('This will replay events through projectors. Continue?', 'yes')
        ->assertSuccessful();

    expect(AccountBalance::query()->where('account_uuid', $from->uuid)->value('balance'))->toBe(7_500)
        ->and(AccountBalance::query()->where('account_uuid', $to->uuid)->value('balance'))->toBe(2_600)
        ->and(TransactionProjection::query()->count())->toBe($history);
    $this->artisan('ledger:verify-balances')->assertExitCode(0);
});
