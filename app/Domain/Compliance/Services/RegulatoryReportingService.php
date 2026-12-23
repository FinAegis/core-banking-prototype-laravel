<?php

declare(strict_types=1);

namespace App\Domain\Compliance\Services;

use App\Domain\Account\Ledger\MoneyHistory;
use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\TransactionProjection;
use App\Domain\Asset\Models\Asset;
use App\Domain\Asset\Services\ExchangeRateService;
use App\Domain\Compliance\Models\AuditLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class RegulatoryReportingService
{
    /** @var array<string, numeric-string> */
    private array $usdRates = [];

    /** @var array<string, int> */
    private array $precisions = [];

    /**
     * Generate Currency Transaction Report (CTR) for large transactions.
     */
    public function generateCTR(Carbon $date): string
    {
        $threshold = 1000000; // $10,000 in cents

        $movements = $this->history()->movements()
            ->whereDate('created_at', $date)
            ->orderBy('id')
            ->get();

        $largeTransactions = $movements->filter(fn (TransactionProjection $row): bool => ($this->usdCents($row) ?? 0) >= $threshold);

        $report = [
            'report_type'        => 'Currency Transaction Report (CTR)',
            'report_date'        => $date->toDateString(),
            'generated_at'       => now()->toISOString(),
            'threshold'          => $threshold,
            'total_transactions' => $largeTransactions->count(),
            'transactions'       => [],
            // Nobody can say whether these reach the threshold, so the report names them.
            'unvalued_transactions' => $movements
                ->filter(fn (TransactionProjection $row): bool => $this->usdCents($row) === null)
                ->countBy('asset_code')
                ->map(fn (int $count, string $asset): array => ['currency' => $asset, 'transaction_count' => $count])
                ->values()
                ->all(),
        ];

        foreach ($largeTransactions as $row) {
            /** @var Account|null $account */
            $account = Account::query()->withoutGlobalScope('team')->where('uuid', $row->account_uuid)->first();
            $user = $account ? User::where('uuid', $account->user_uuid)->first() : null;

            $report['transactions'][] = [
                'transaction_id' => $row->uuid,
                'timestamp'      => $row->created_at?->toISOString(),
                'type'           => $row->type,
                'amount'         => $row->amount,
                'currency'       => $row->asset_code,
                'amount_usd'     => $this->usdCents($row),
                'account_uuid'   => $row->account_uuid,
                'user_name'      => $user?->name ?? 'Unknown',
                'user_email'     => $user?->email ?? 'Unknown',
                'kyc_status'     => $user?->kyc_status ?? 'unknown',
                'risk_rating'    => $user?->risk_rating ?? 'unknown',
            ];
        }

        // Save report
        $filename = "regulatory/ctr/ctr_{$date->format('Y_m_d')}.json";
        Storage::put($filename, json_encode($report, JSON_PRETTY_PRINT));

        // Log report generation
        AuditLog::log(
            'regulatory.ctr_generated',
            null,
            null,
            ['transaction_count' => $largeTransactions->count()],
            ['date' => $date->toDateString(), 'filename' => $filename],
            'regulatory,compliance,ctr'
        );

        return $filename;
    }

    /**
     * Generate Suspicious Activity Report (SAR) candidates.
     */
    public function generateSARCandidates(Carbon $startDate, Carbon $endDate): string
    {
        $suspiciousPatterns = $this->detectSuspiciousPatterns($startDate, $endDate->copy()->endOfDay());

        $report = [
            'report_type'      => 'Suspicious Activity Report (SAR) Candidates',
            'period_start'     => $startDate->toDateString(),
            'period_end'       => $endDate->toDateString(),
            'generated_at'     => now()->toISOString(),
            'total_candidates' => $suspiciousPatterns->count(),
            'patterns'         => $suspiciousPatterns,
        ];

        // Save report
        $filename = "regulatory/sar/sar_candidates_{$startDate->format('Y_m_d')}_{$endDate->format('Y_m_d')}.json";
        Storage::put($filename, json_encode($report, JSON_PRETTY_PRINT));

        // Log report generation
        AuditLog::log(
            'regulatory.sar_candidates_generated',
            null,
            null,
            ['candidate_count' => $suspiciousPatterns->count()],
            ['start_date' => $startDate->toDateString(), 'end_date' => $endDate->toDateString(), 'filename' => $filename],
            'regulatory,compliance,sar'
        );

        return $filename;
    }

    /**
     * Generate comprehensive compliance summary report.
     */
    public function generateComplianceSummary(Carbon $month): string
    {
        $startDate = $month->copy()->startOfMonth();
        $endDate = $month->copy()->endOfMonth();

        $report = [
            'report_type'  => 'Monthly Compliance Summary',
            'month'        => $month->format('F Y'),
            'generated_at' => now()->toISOString(),
            'metrics'      => [
                'kyc'          => $this->getKycMetrics($startDate, $endDate),
                'transactions' => $this->getTransactionMetrics($startDate, $endDate),
                'users'        => $this->getUserMetrics($startDate, $endDate),
                'risk'         => $this->getRiskMetrics(),
                'gdpr'         => $this->getGdprMetrics($startDate, $endDate),
            ],
        ];

        // Save report
        $filename = "regulatory/compliance/summary_{$month->format('Y_m')}.json";
        Storage::put($filename, json_encode($report, JSON_PRETTY_PRINT));

        // Log report generation
        AuditLog::log(
            'regulatory.compliance_summary_generated',
            null,
            null,
            ['month' => $month->format('Y-m')],
            ['filename' => $filename],
            'regulatory,compliance,summary'
        );

        return $filename;
    }

    /**
     * Generate KYC compliance report.
     */
    public function generateKycReport(): string
    {
        $report = [
            'report_type'  => 'KYC Compliance Report',
            'generated_at' => now()->toISOString(),
            'statistics'   => [
                'total_users'          => User::count(),
                'kyc_status_breakdown' => User::select('kyc_status', DB::raw('count(*) as count'))
                    ->groupBy('kyc_status')
                    ->pluck('count', 'kyc_status'),
                'kyc_level_breakdown' => User::select('kyc_level', DB::raw('count(*) as count'))
                    ->groupBy('kyc_level')
                    ->pluck('count', 'kyc_level'),
                'pep_users'       => User::where('pep_status', true)->count(),
                'high_risk_users' => User::where('risk_rating', 'high')->count(),
                'expired_kyc'     => User::where('kyc_status', 'expired')->count(),
                'expiring_soon'   => User::where('kyc_status', 'approved')
                    ->where('kyc_expires_at', '<=', now()->addDays(30))
                    ->count(),
            ],
            'pending_verifications' => User::where('kyc_status', 'pending')->get()->map(
                function ($user) {
                    return [
                        'user_uuid'    => $user->uuid,
                        'name'         => $user->name,
                        'email'        => $user->email,
                        'submitted_at' => $user->kyc_submitted_at,
                        'days_pending' => $user->kyc_submitted_at ? now()->diffInDays($user->kyc_submitted_at) : null,
                    ];
                }
            ),
        ];

        // Save report
        $filename = 'regulatory/kyc/report_' . now()->format('Y_m_d') . '.json';
        Storage::put($filename, json_encode($report, JSON_PRETTY_PRINT));

        // Log report generation
        AuditLog::log(
            'regulatory.kyc_report_generated',
            null,
            null,
            $report['statistics'],
            ['filename' => $filename],
            'regulatory,compliance,kyc'
        );

        return $filename;
    }

    /**
     * Detect suspicious patterns in transactions.
     */
    protected function detectSuspiciousPatterns(Carbon $startDate, Carbon $endDate): Collection
    {
        $patterns = collect();

        // Pattern 1: Rapid succession of transactions (potential structuring)
        $rapidTransactions = $this->paymentsInAndOut($startDate, $endDate)
            ->toBase()
            ->select('account_uuid', DB::raw('count(*) as transaction_count'), DB::raw('min(created_at) as first_transaction'), DB::raw('max(created_at) as last_transaction'))
            ->groupBy('account_uuid')
            ->havingRaw('count(*) > ?', [10])
            ->get()
            ->filter(
                function ($item) {
                    $duration = Carbon::parse($item->first_transaction)->diffInHours(Carbon::parse($item->last_transaction));

                    return $duration <= 24; // More than 10 transactions in 24 hours
                }
            );

        foreach ($rapidTransactions as $item) {
            $patterns->push(
                [
                    'pattern_type'      => 'rapid_transactions',
                    'account_uuid'      => $item->account_uuid,
                    'transaction_count' => $item->transaction_count,
                    'time_span_hours'   => Carbon::parse($item->first_transaction)->diffInHours(Carbon::parse($item->last_transaction)),
                    'first_transaction' => $item->first_transaction,
                    'last_transaction'  => $item->last_transaction,
                ]
            );
        }

        // Pattern 2: Just-below-threshold transactions
        $thresholdAmount = 999000; // Just below $10,000
        $payments = $this->paymentsInAndOut($startDate, $endDate)->orderBy('id')->get();

        $justBelowThreshold = $payments
            ->filter(function (TransactionProjection $row) use ($thresholdAmount): bool {
                $amount = $this->usdCents($row) ?? 0;

                return $amount >= $thresholdAmount * 0.9 && $amount < $thresholdAmount;
            })
            ->groupBy('account_uuid')
            ->filter(fn (Collection $group): bool => $group->count() >= 3); // 3 or more just-below-threshold transactions

        foreach ($justBelowThreshold as $accountUuid => $transactions) {
            $patterns->push(
                [
                    'pattern_type'      => 'threshold_avoidance',
                    'account_uuid'      => $accountUuid,
                    'transaction_count' => $transactions->count(),
                    'transactions'      => $transactions->map(fn (TransactionProjection $row): array => [
                        'id'         => $row->uuid,
                        'amount'     => $row->amount,
                        'currency'   => $row->asset_code,
                        'amount_usd' => $this->usdCents($row),
                        'timestamp'  => $row->created_at?->toISOString(),
                    ])->values(),
                ]
            );
        }

        // Pattern 3: Round number transactions
        $roundNumberTransactions = $payments
            ->filter(fn (TransactionProjection $row): bool => $this->isRoundThousand($row))
            ->groupBy('account_uuid')
            ->filter(fn (Collection $group): bool => $group->count() >= 5); // 5 or more round number transactions

        foreach ($roundNumberTransactions as $accountUuid => $transactions) {
            $patterns->push(
                [
                    'pattern_type'      => 'round_numbers',
                    'account_uuid'      => $accountUuid,
                    'transaction_count' => $transactions->count(),
                    'total_amount'      => $transactions->sum(fn (TransactionProjection $row): int => $this->usdCents($row) ?? 0),
                ]
            );
        }

        return $patterns;
    }

    /**
     * Get KYC metrics for the period.
     */
    protected function getKycMetrics(Carbon $startDate, Carbon $endDate): array
    {
        return [
            'new_submissions' => User::whereBetween('kyc_submitted_at', [$startDate, $endDate])->count(),
            'approved'        => User::whereBetween('kyc_approved_at', [$startDate, $endDate])->count(),
            'rejected'        => User::where('kyc_status', 'rejected')
                ->whereBetween('updated_at', [$startDate, $endDate])
                ->count(),
            'average_processing_time_hours' => User::whereBetween('kyc_approved_at', [$startDate, $endDate])
                ->whereNotNull('kyc_submitted_at')
                ->get()
                ->map(fn ($user) => $user->kyc_submitted_at->diffInHours($user->kyc_approved_at))
                ->average() ?? 0,
        ];
    }

    /**
     * Get transaction metrics for the period.
     */
    protected function getTransactionMetrics(Carbon $startDate, Carbon $endDate): array
    {
        $amounts = $this->history()->movements()
            ->whereBetween('created_at', [$startDate, $endDate])
            ->get()
            ->map(fn (TransactionProjection $row): ?int => $this->usdCents($row));

        $valued = $amounts->whereNotNull();
        $totalVolume = (int) $valued->sum();

        return [
            'total_count'              => $amounts->count(),
            'unvalued_count'           => $amounts->count() - $valued->count(),
            'total_volume'             => $totalVolume,
            'average_transaction_size' => $valued->isEmpty() ? 0 : $totalVolume / $valued->count(),
            'large_transactions'       => $valued->filter(fn (int $cents): bool => $cents >= 1000000)->count(), // $10,000
        ];
    }

    private function history(): MoneyHistory
    {
        return app(MoneyHistory::class);
    }

    /**
     * Deposits and withdrawals. A transfer between accounts is not cash in or out.
     *
     * @return Builder<TransactionProjection>
     */
    private function paymentsInAndOut(Carbon $startDate, Carbon $endDate): Builder
    {
        return $this->history()->movements()
            ->whereIn('type', ['deposit', 'withdrawal'])
            ->whereBetween('created_at', [$startDate, $endDate]);
    }

    /**
     * The value of a movement in US cents at the current rate, because the
     * limits in these reports are in dollars. Null when there is no rate.
     */
    private function usdCents(TransactionProjection $row): ?int
    {
        if ($row->asset_code === 'USD') {
            return $row->amount;
        }

        $rate = $this->usdRates[$row->asset_code] ??= $this->usdRate($row->asset_code);
        if ($rate === '0') {
            return null;
        }

        $major = bcdiv((string) $row->amount, bcpow('10', (string) $this->precisionOf($row->asset_code)), 18);

        return (int) bcmul(bcmul($major, $rate, 18), '100', 0);
    }

    /**
     * @return numeric-string
     */
    private function usdRate(string $assetCode): string
    {
        $rate = app(ExchangeRateService::class)->getRate($assetCode, 'USD')?->rate;

        return is_numeric($rate) && (float) $rate > 0 ? sprintf('%.10F', $rate) : '0';
    }

    /**
     * A whole number of thousands in the currency of the movement.
     */
    private function isRoundThousand(TransactionProjection $row): bool
    {
        $thousand = bcpow('10', (string) ($this->precisionOf($row->asset_code) + 3));

        return $row->amount > 0 && bcmod((string) $row->amount, $thousand) === '0';
    }

    private function precisionOf(string $assetCode): int
    {
        return $this->precisions[$assetCode] ??= (int) (Asset::query()->where('code', $assetCode)->value('precision') ?? 2);
    }

    /**
     * Get user metrics for the period.
     */
    protected function getUserMetrics(Carbon $startDate, Carbon $endDate): array
    {
        return [
            'new_users'    => User::whereBetween('created_at', [$startDate, $endDate])->count(),
            'active_users' => Account::whereBetween('updated_at', [$startDate, $endDate])
                ->distinct('user_uuid')
                ->count('user_uuid'),
            'users_with_completed_kyc' => User::where('kyc_status', 'approved')->count(),
        ];
    }

    /**
     * Get risk metrics.
     */
    protected function getRiskMetrics(): array
    {
        return [
            'high_risk_users'   => User::where('risk_rating', 'high')->count(),
            'medium_risk_users' => User::where('risk_rating', 'medium')->count(),
            'low_risk_users'    => User::where('risk_rating', 'low')->count(),
            'pep_users'         => User::where('pep_status', true)->count(),
        ];
    }

    /**
     * Get GDPR metrics for the period.
     */
    protected function getGdprMetrics(Carbon $startDate, Carbon $endDate): array
    {
        $auditLogs = AuditLog::whereBetween('created_at', [$startDate, $endDate]);

        return [
            'data_export_requests'              => $auditLogs->clone()->where('action', 'gdpr.data_exported')->count(),
            'deletion_requests'                 => $auditLogs->clone()->where('action', 'gdpr.deletion_requested')->count(),
            'consent_updates'                   => $auditLogs->clone()->where('action', 'gdpr.consent_updated')->count(),
            'users_with_marketing_consent'      => User::whereNotNull('marketing_consent_at')->count(),
            'users_with_data_retention_consent' => User::where('data_retention_consent', true)->count(),
        ];
    }
}
