<?php

namespace App\Filament\Admin\Resources\AccountResource\Widgets;

use App\Domain\Account\Models\Transaction as TransactionEvent;
use App\Infrastructure\Database\Sql;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\DB;

class RecentTransactionsChart extends ChartWidget
{
    protected static ?string $heading = 'Transaction Volume';

    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $pollingInterval = '30s';

    public ?string $filter = '7d';

    protected function getData(): array
    {
        $activeFilter = $this->filter;

        $data = $this->getTransactionData($activeFilter);

        return [
            'datasets' => [
                [
                    'label'           => 'Deposits',
                    'data'            => $data->pluck('deposits'),
                    'backgroundColor' => '#10b981',
                    'borderColor'     => '#10b981',
                ],
                [
                    'label'           => 'Withdrawals',
                    'data'            => $data->pluck('withdrawals'),
                    'backgroundColor' => '#ef4444',
                    'borderColor'     => '#ef4444',
                ],
                [
                    'label'           => 'Transfers',
                    'data'            => $data->pluck('transfers'),
                    'backgroundColor' => '#3b82f6',
                    'borderColor'     => '#3b82f6',
                ],
            ],
            'labels' => $data->pluck('date'),
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getOptions(): array
    {
        return [
            'scales' => [
                'y' => [
                    'beginAtZero' => true,
                    'stacked'     => false,
                ],
                'x' => [
                    'stacked' => false,
                ],
            ],
        ];
    }

    protected function getFilters(): ?array
    {
        return [
            '24h' => 'Last 24 Hours',
            '7d'  => 'Last 7 Days',
            '30d' => 'Last 30 Days',
            '90d' => 'Last 90 Days',
        ];
    }

    private function getTransactionData(string $period)
    {
        $endDate = now();

        $startDate = match ($period) {
            '24h'   => $endDate->copy()->subDay(),
            '7d'    => $endDate->copy()->subDays(7),
            '30d'   => $endDate->copy()->subDays(30),
            '90d'   => $endDate->copy()->subDays(90),
            default => $endDate->copy()->subDays(7),
        };

        $groupBy = Sql::period('created_at', $period === '24h' ? 'hour' : 'day', (new TransactionEvent())->getConnection());

        // Query stored events for transaction data
        $transactions = TransactionEvent::select(
            DB::raw($groupBy . ' as date'),
            DB::raw("COUNT(CASE WHEN event_class LIKE '%MoneyAdded' THEN 1 END) as deposits"),
            DB::raw("COUNT(CASE WHEN event_class LIKE '%MoneySubtracted' THEN 1 END) as withdrawals"),
            DB::raw("COUNT(CASE WHEN event_class LIKE '%MoneyTransferred' THEN 1 END) as transfers")
        )
            ->whereIn(
                'event_class',
                [
                    'App\\Domain\\Account\\Events\\MoneyAdded',
                    'App\\Domain\\Account\\Events\\MoneySubtracted',
                    'App\\Domain\\Account\\Events\\MoneyTransferred',
                ]
            )
            ->where('created_at', '>=', $startDate)
            ->where('created_at', '<=', $endDate)
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        // Fill in missing dates with zeros
        $data = collect();
        $current = $period === '24h' ? $startDate->copy()->startOfHour() : $startDate->copy()->startOfDay();
        $format = $period === '24h' ? 'Y-m-d H:00' : 'Y-m-d';

        while ($current <= $endDate) {
            $transaction = $transactions->firstWhere('date', $current->format($format));

            $data->push(
                [
                    'date'        => $current->format($period === '24h' ? 'H:00' : 'M d'),
                    'deposits'    => $transaction?->deposits ?? 0,
                    'withdrawals' => $transaction?->withdrawals ?? 0,
                    'transfers'   => $transaction?->transfers ?? 0,
                ]
            );

            if ($period === '24h') {
                $current->addHour();
            } else {
                $current->addDay();
            }
        }

        return $data;
    }
}
