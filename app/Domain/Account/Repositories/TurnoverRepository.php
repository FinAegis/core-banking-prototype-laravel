<?php

namespace App\Domain\Account\Repositories;

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\Turnover;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

final class TurnoverRepository
{
    public function __construct(
        protected Turnover $turnover
    ) {
    }

    /**
     * @param  string  $accountUuid
     */
    public function findByAccountAndDate(
        Account $account,
        DateTimeInterface $date
    ): ?Turnover {
        return Turnover::where('account_uuid', $account->uuid)
            ->where('date', $date->toDateString())
            ->first();
    }

    public function incrementForDateById(
        DateTimeInterface $date,
        string $accountUuid,
        int $amount
    ): Turnover {
        $dateString = $date->toDateString();

        $debit = $amount < 0 ? abs($amount) : 0;
        $credit = $amount > 0 ? $amount : 0;

        // One statement, so that two bookings at the same moment both count.
        Turnover::query()->upsert(
            [
                'account_uuid' => $accountUuid,
                'date'         => $dateString,
                'count'        => 1,
                'amount'       => $amount,
                'debit'        => $debit,
                'credit'       => $credit,
            ],
            ['account_uuid', 'date'],
            [
                'count'  => DB::raw('turnovers.count + 1'),
                'amount' => DB::raw("turnovers.amount + ({$amount})"),
                'debit'  => DB::raw("turnovers.debit + {$debit}"),
                'credit' => DB::raw("turnovers.credit + {$credit}"),
            ]
        );

        // Fetch and return the updated record
        return Turnover::where('account_uuid', $accountUuid)
            ->where('date', $dateString)
            ->firstOrFail();
    }

    protected function updateTurnover(Turnover $turnover, int $amount): Turnover
    {
        $turnover->count += 1;
        $turnover->amount += $amount;

        // Update debit/credit fields for proper accounting
        if ($amount > 0) {
            $turnover->credit += $amount;
        } else {
            $turnover->debit += abs($amount);
        }

        // Save the changes in a single query
        $turnover->save();

        return $turnover;
    }
}
