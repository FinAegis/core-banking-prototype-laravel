<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Console;

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\AccountBalance;
use App\Domain\Asset\Models\Asset;
use App\Domain\Asset\Projectors\AssetTransactionProjector;
use App\Domain\Asset\Services\AssetTransactionBooking;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

// event:replay used to wrap the whole replay in a transaction on the default
// connection, around projectors that write on the tenant connection in their
// own transactions. With real separate sessions the replay must open no
// default-connection transaction and leave the balances alone (the deposit's
// money moved through the account stream when it was booked).
it('replays without a transaction on the default connection', function (): void {
    Asset::factory()->create(['code' => 'USD', 'name' => 'US Dollar', 'type' => 'fiat', 'precision' => 2, 'is_active' => true]);
    $account = Account::factory()->create(['uuid' => (string) Str::uuid()]);
    app(AssetTransactionBooking::class)->deposit((string) Str::uuid(), $account->uuid, 'USD', 1_000, 'Test deposit');

    $defaultConnection = (string) config('database.default');
    $defaultTransactions = 0;
    Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) use ($defaultConnection, &$defaultTransactions): void {
        if ($event->connectionName === $defaultConnection) {
            $defaultTransactions++;
        }
    });

    $this->artisan('event:replay', ['--projector' => AssetTransactionProjector::class])
        ->expectsConfirmation('This will replay events through projectors. Continue?', 'yes')
        ->assertSuccessful();

    expect($defaultTransactions)->toBe(0)
        ->and((int) AccountBalance::query()->where('account_uuid', $account->uuid)->where('asset_code', 'USD')->value('balance'))->toBe(1_000);
});
