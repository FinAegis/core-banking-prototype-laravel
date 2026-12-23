<?php

declare(strict_types=1);

namespace App\Domain\Account\Ledger;

use App\Domain\Account\Models\TransactionProjection;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Reads the money movements the ledger booked. LedgerPostingService writes one
 * history row per leg: a deposit or a withdrawal has one, a transfer has one
 * for each party, and both carry the posting's uuid in transaction_group_uuid.
 */
final class MoneyHistory
{
    public const array INCOMING = ['deposit', 'transfer_in'];

    public const array OUTGOING = ['withdrawal', 'transfer_out'];

    /**
     * What happened on one account, newest first.
     *
     * @return Builder<TransactionProjection>
     */
    public function ofAccount(string $accountUuid): Builder
    {
        return $this->completed()
            ->where('account_uuid', $accountUuid)
            ->whereIn('type', [...self::INCOMING, ...self::OUTGOING])
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * Transfers between one account and other accounts, newest first. A
     * conversion inside one account has no other party and is not a transfer.
     *
     * @return Builder<TransactionProjection>
     */
    public function transfersOf(string $accountUuid): Builder
    {
        return $this->ofAccount($accountUuid)
            ->whereIn('type', ['transfer_in', 'transfer_out'])
            ->whereNotNull('related_account_uuid');
    }

    /**
     * The payer's side of one transfer, found by the uuid of its posting.
     */
    public function transfer(string $postingUuid): ?TransactionProjection
    {
        if (! Str::isUuid($postingUuid)) {
            return null;
        }

        return $this->completed()
            ->where('transaction_group_uuid', $postingUuid)
            ->where('type', 'transfer_out')
            ->whereNotNull('related_account_uuid')
            ->first();
    }

    /**
     * Every movement of money once: a transfer counts on the payer's side
     * only, and a conversion inside one account moves no money anywhere.
     *
     * @return Builder<TransactionProjection>
     */
    public function movements(): Builder
    {
        return $this->completed()->where(function (Builder $query): void {
            $query->whereIn('type', ['deposit', 'withdrawal'])
                ->orWhere(fn (Builder $transfer) => $transfer->where('type', 'transfer_out')->whereNotNull('related_account_uuid'));
        });
    }

    public static function payerUuid(TransactionProjection $row): ?string
    {
        return $row->type === 'transfer_out' ? $row->account_uuid : $row->related_account_uuid;
    }

    public static function payeeUuid(TransactionProjection $row): ?string
    {
        return $row->type === 'transfer_out' ? $row->related_account_uuid : $row->account_uuid;
    }

    /**
     * Limit a query to a period. A last day given without a time counts whole.
     *
     * @param  Builder<TransactionProjection>  $query
     * @return Builder<TransactionProjection>
     */
    public static function between(Builder $query, ?string $from, ?string $to): Builder
    {
        if ($from !== null) {
            $query->where('created_at', '>=', self::moment($from));
        }

        if ($to !== null) {
            $until = self::moment($to);
            $query->where('created_at', '<=', date_parse($to)['hour'] === false ? $until->endOfDay() : $until);
        }

        return $query;
    }

    private static function moment(string $given): Carbon
    {
        return Carbon::parse($given)->setTimezone((string) config('app.timezone'));
    }

    /**
     * @return Builder<TransactionProjection>
     */
    private function completed(): Builder
    {
        return TransactionProjection::query()->where('status', 'completed');
    }
}
