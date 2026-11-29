<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Account\Aggregates\AssetTransactionAggregate;
use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\AccountBalance;
use Illuminate\Support\Str;

/**
 * Seeds a spendable balance in tests. The account's event stream is the truth
 * for a balance, so a test that only writes account_balances has no money to
 * spend. seed() writes the row and aligns the stream to it, the way
 * ledger:align-balances does for old rows; no history row is written.
 */
final class LedgerBalances
{
    public static function seed(string $accountUuid, string $assetCode, int $balance): void
    {
        AccountBalance::query()->updateOrCreate(
            ['account_uuid' => $accountUuid, 'asset_code' => $assetCode],
            ['balance' => $balance]
        );

        self::align($accountUuid, $assetCode);
    }

    /**
     * Align every account's stream to the account_balances rows a test wrote
     * directly, so those balances become spendable.
     */
    public static function alignAll(): void
    {
        AccountBalance::query()->get(['account_uuid', 'asset_code'])->each(
            fn (AccountBalance $row) => self::align((string) $row->account_uuid, (string) $row->asset_code)
        );
    }

    /**
     * Align the stream of one account and asset to its account_balances row.
     */
    public static function align(string $accountUuid, string $assetCode): void
    {
        $row = (int) AccountBalance::query()
            ->where('account_uuid', $accountUuid)
            ->where('asset_code', $assetCode)
            ->value('balance');

        $delta = $row - AssetTransactionAggregate::retrieve($accountUuid)->getBalance($assetCode);
        if ($delta === 0) {
            return;
        }

        app(LedgerPostingService::class)->post(new PostingRequest(
            reference: 'test_align:' . Str::uuid(),
            kind: 'align',
            legs: [new PostingLeg($accountUuid, $assetCode, $delta, 'align', 'Test balance')],
        ));
    }
}
