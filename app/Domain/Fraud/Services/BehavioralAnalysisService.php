<?php

declare(strict_types=1);

namespace App\Domain\Fraud\Services;

use App\Domain\Account\Models\Transaction;
use App\Domain\Fraud\Models\BehavioralProfile;
use App\Domain\Fraud\Models\FraudScore;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BehavioralAnalysisService
{
    /**
     * Analyze user behavior for anomalies.
     */
    public function analyze(User $user, Transaction $transaction, array $context): array
    {
        $profile = $this->getOrCreateProfile($user);

        // If profile not established, return neutral score
        if (! $profile->isEstablished()) {
            return [
                'risk_score'     => 30, // Slightly elevated for new users
                'is_established' => false,
                'risk_factors'   => ['new_user_profile'],
            ];
        }

        $riskFactors = [];
        $riskScore = 0;

        // 1. Transaction timing analysis
        $timingAnalysis = $this->analyzeTransactionTiming($profile, $transaction);
        if ($timingAnalysis['is_unusual']) {
            $riskFactors[] = 'unusual_transaction_time';
            $riskScore += $timingAnalysis['risk_contribution'];
        }

        // 2. Transaction amount analysis
        $amountAnalysis = $this->analyzeTransactionAmount($profile, $transaction);
        if ($amountAnalysis['is_unusual']) {
            $riskFactors[] = 'unusual_transaction_amount';
            $riskScore += $amountAnalysis['risk_contribution'];
        }

        // 3. Location analysis
        $locationAnalysis = $this->analyzeLocation($profile, $context);
        if ($locationAnalysis['is_unusual']) {
            $riskFactors[] = 'unusual_location';
            $riskScore += $locationAnalysis['risk_contribution'];
        }

        // 4. Device analysis
        $deviceAnalysis = $this->analyzeDevice($profile, $context);
        if ($deviceAnalysis['is_unusual']) {
            $riskFactors[] = 'unusual_device';
            $riskScore += $deviceAnalysis['risk_contribution'];
        }

        // 5. Transaction pattern analysis
        $patternAnalysis = $this->analyzeTransactionPatterns($profile, $transaction, $context);
        if ($patternAnalysis['has_suspicious_patterns']) {
            $riskFactors = array_merge($riskFactors, $patternAnalysis['patterns']);
            $riskScore += $patternAnalysis['risk_contribution'];
        }

        // 6. Velocity analysis
        $velocityAnalysis = $this->analyzeVelocity($profile, $context);
        if ($velocityAnalysis['exceeds_normal']) {
            $riskFactors[] = 'high_velocity';
            $riskScore += $velocityAnalysis['risk_contribution'];
        }

        // 7. Merchant/recipient analysis
        $recipientAnalysis = $this->analyzeRecipient($profile, $transaction);
        if ($recipientAnalysis['is_unusual']) {
            $riskFactors[] = 'unusual_recipient';
            $riskScore += $recipientAnalysis['risk_contribution'];
        }

        // Calculate behavioral deviation score
        $deviationScore = $profile->calculateBehaviorScore(
            [
                'hour'        => $transaction->eventTime()->hour,
                'amount'      => abs($transaction->eventAmount() ?? 0),
                'country'     => $context['ip_country'] ?? null,
                'device_id'   => $context['device_data']['fingerprint_id'] ?? null,
                'daily_count' => $context['daily_transaction_count'] ?? 0,
            ]
        );

        // Remember the location only now: the checks above compare with the
        // habits as they were before this transaction.
        if (isset($context['ip_country'])) {
            $profile->updateLocationHistory($context['ip_country'], $context['ip_city'] ?? null, $context['ip_address'] ?? null);
        }

        // Combine scores
        $finalScore = min(100, ($riskScore + $deviationScore) / 2);

        return [
            'risk_score'         => $finalScore,
            'deviation_score'    => $deviationScore,
            'risk_factors'       => $riskFactors,
            'is_established'     => true,
            'profile_confidence' => $this->calculateProfileConfidence($profile),
            'analysis_details'   => [
                'timing'    => $timingAnalysis,
                'amount'    => $amountAnalysis,
                'location'  => $locationAnalysis,
                'device'    => $deviceAnalysis,
                'patterns'  => $patternAnalysis,
                'velocity'  => $velocityAnalysis,
                'recipient' => $recipientAnalysis,
            ],
        ];
    }

    /**
     * Get or create behavioral profile.
     */
    protected function getOrCreateProfile(User $user): BehavioralProfile
    {
        return BehavioralProfile::firstOrCreate(
            ['user_id' => $user->id],
            [
                'typical_transaction_times' => array_fill(0, 24, 0),
                'typical_transaction_days'  => array_fill(0, 7, 0),
                'common_locations'          => [],
                'location_history'          => [],
                'trusted_devices'           => [],
                'profile_established_at'    => now(),
            ]
        );
    }

    /**
     * Analyze transaction timing.
     */
    protected function analyzeTransactionTiming(BehavioralProfile $profile, Transaction $transaction): array
    {
        $hour = $transaction->eventTime()->hour;
        $dayOfWeek = $transaction->eventTime()->dayOfWeek;

        $isUnusualTime = $profile->isTransactionTimeUnusual($hour);
        $isUnusualDay = false;

        // Check day of week pattern
        if ($profile->typical_transaction_days) {
            $dayPercentage = $profile->typical_transaction_days[$dayOfWeek] ?? 0;
            $isUnusualDay = $dayPercentage < 5; // Less than 5% of transactions on this day
        }

        $riskContribution = 0;
        if ($isUnusualTime) {
            $riskContribution += 15;
        }
        if ($isUnusualDay) {
            $riskContribution += 10;
        }

        // Night transactions (midnight to 5am) are higher risk
        if ($hour >= 0 && $hour < 5) {
            $riskContribution += 10;
        }

        return [
            'is_unusual'        => $isUnusualTime || $isUnusualDay,
            'unusual_time'      => $isUnusualTime,
            'unusual_day'       => $isUnusualDay,
            'hour'              => $hour,
            'day_of_week'       => $dayOfWeek,
            'risk_contribution' => $riskContribution,
        ];
    }

    /**
     * Analyze transaction amount.
     */
    protected function analyzeTransactionAmount(BehavioralProfile $profile, Transaction $transaction): array
    {
        $amount = abs($transaction->eventAmount() ?? 0);
        $isUnusual = $profile->isTransactionAmountUnusual($amount);

        $riskContribution = 0;

        if ($isUnusual) {
            // Calculate how unusual
            if ($profile->avg_transaction_amount > 0) {
                $deviation = abs($amount - $profile->avg_transaction_amount) / $profile->avg_transaction_amount;

                if ($deviation > 10) {
                    $riskContribution = 40; // Very unusual
                } elseif ($deviation > 5) {
                    $riskContribution = 25; // Moderately unusual
                } else {
                    $riskContribution = 15; // Slightly unusual
                }
            } else {
                $riskContribution = 20;
            }
        }

        return [
            'is_unusual'     => $isUnusual,
            'amount'         => $amount,
            'average_amount' => $profile->avg_transaction_amount,
            'deviation'      => $profile->avg_transaction_amount > 0 ?
                round(($amount / $profile->avg_transaction_amount - 1) * 100, 2) : null,
            'risk_contribution' => $riskContribution,
        ];
    }

    /**
     * Analyze location.
     */
    protected function analyzeLocation(BehavioralProfile $profile, array $context): array
    {
        $country = $context['ip_country'] ?? null;
        $city = $context['ip_city'] ?? null;

        if (! $country) {
            return [
                'is_unusual'        => false,
                'risk_contribution' => 0,
            ];
        }

        $isUnusual = $profile->isLocationUnusual($country, $city);
        $riskContribution = 0;

        if ($isUnusual) {
            // New country is higher risk than new city
            if ($country !== $profile->primary_country) {
                $riskContribution = 30;

                // Even higher if it's a high-risk country
                $highRiskCountries = config('fraud.geolocation.high_risk_countries', []);
                if (! empty($highRiskCountries) && in_array($country, $highRiskCountries)) {
                    $riskContribution = 45;
                }
            } else {
                $riskContribution = 15; // New city in same country
            }
        }

        return [
            'is_unusual'        => $isUnusual,
            'country'           => $country,
            'city'              => $city,
            'primary_country'   => $profile->primary_country,
            'risk_contribution' => $riskContribution,
        ];
    }

    /**
     * Analyze device.
     */
    protected function analyzeDevice(BehavioralProfile $profile, array $context): array
    {
        $deviceId = $context['device_data']['fingerprint_id'] ?? null;

        if (! $deviceId) {
            return [
                'is_unusual'        => true,
                'reason'            => 'no_device_fingerprint',
                'risk_contribution' => 20,
            ];
        }

        $isUnusual = $profile->isDeviceUnusual($deviceId);
        $riskContribution = 0;

        if ($isUnusual) {
            $riskContribution = 25;

            // Check device risk factors
            $deviceRisk = $context['device_data']['risk_score'] ?? 0;
            if ($deviceRisk > 70) {
                $riskContribution += 20;
            }
        }

        return [
            'is_unusual'        => $isUnusual,
            'device_id'         => substr($deviceId, 0, 8) . '...',
            'is_trusted'        => in_array($deviceId, $profile->trusted_devices ?? []),
            'device_count'      => $profile->device_count,
            'risk_contribution' => $riskContribution,
        ];
    }

    /**
     * Analyze transaction patterns.
     */
    protected function analyzeTransactionPatterns(
        BehavioralProfile $profile,
        Transaction $transaction,
        array $context
    ): array {
        $patterns = [];
        $riskContribution = 0;

        // Check for account draining
        if ($this->detectAccountDraining($transaction, $context)) {
            $patterns[] = 'account_draining';
            $riskContribution += 35;
        }

        // Check for unusual sequencing
        if ($this->detectUnusualSequencing($context)) {
            $patterns[] = 'unusual_sequence';
            $riskContribution += 20;
        }

        // Check for dormant account suddenly active
        if ($this->detectDormantAccountActivity($profile, $context)) {
            $patterns[] = 'dormant_account_active';
            $riskContribution += 30;
        }

        // Check for sudden pattern change
        if ($this->detectPatternChange($profile, $context)) {
            $patterns[] = 'sudden_pattern_change';
            $riskContribution += 25;
        }

        return [
            'has_suspicious_patterns' => ! empty($patterns),
            'patterns'                => $patterns,
            'risk_contribution'       => $riskContribution,
        ];
    }

    /**
     * Analyze velocity.
     */
    protected function analyzeVelocity(BehavioralProfile $profile, array $context): array
    {
        $exceedsNormal = false;
        $riskContribution = 0;
        $reasons = [];

        // Daily transaction count
        $dailyCount = $context['daily_transaction_count'] ?? 0;
        if (
            $profile->avg_daily_transaction_count > 0
            && $dailyCount > ($profile->avg_daily_transaction_count * 3)
        ) {
            $exceedsNormal = true;
            $reasons[] = 'high_daily_count';
            $riskContribution += 20;
        }

        // Daily volume
        $dailyVolume = $context['daily_transaction_volume'] ?? 0;
        if ($profile->max_daily_volume > 0 && $dailyVolume > $profile->max_daily_volume) {
            $exceedsNormal = true;
            $reasons[] = 'exceeds_max_daily_volume';
            $riskContribution += 25;
        }

        // Hourly velocity
        $hourlyCount = $context['hourly_transaction_count'] ?? 0;
        if ($hourlyCount > 5) {
            $exceedsNormal = true;
            $reasons[] = 'high_hourly_velocity';
            $riskContribution += 15;
        }

        return [
            'exceeds_normal'    => $exceedsNormal,
            'reasons'           => $reasons,
            'daily_count'       => $dailyCount,
            'avg_daily_count'   => $profile->avg_daily_transaction_count,
            'risk_contribution' => $riskContribution,
        ];
    }

    /**
     * Analyze recipient.
     */
    protected function analyzeRecipient(BehavioralProfile $profile, Transaction $transaction): array
    {
        $recipientId = $transaction->event_properties['metadata']['recipient_account_id'] ?? null;
        $merchantId = $transaction->event_properties['metadata']['merchant_id'] ?? null;

        if (! $recipientId && ! $merchantId) {
            return [
                'is_unusual'        => false,
                'risk_contribution' => 0,
            ];
        }

        $isUnusual = false;
        $riskContribution = 0;

        // Check if recipient is in frequent list
        $frequentRecipients = $profile->frequent_recipients ?? [];
        $frequentMerchants = $profile->frequent_merchants ?? [];

        if ($recipientId && ! in_array($recipientId, $frequentRecipients)) {
            $isUnusual = true;
            $riskContribution = 15;
        }

        if ($merchantId && ! in_array($merchantId, $frequentMerchants)) {
            $isUnusual = true;
            $riskContribution = 10; // Lower risk for new merchants
        }

        return [
            'is_unusual'        => $isUnusual,
            'is_new_recipient'  => $recipientId && ! in_array($recipientId, $frequentRecipients),
            'is_new_merchant'   => $merchantId && ! in_array($merchantId, $frequentMerchants),
            'risk_contribution' => $riskContribution,
        ];
    }

    /**
     * Update user profile after transaction.
     */
    public function updateProfile(User $user, Transaction $transaction, FraudScore $fraudScore): void
    {
        $profile = $this->getOrCreateProfile($user);

        DB::transaction(
            function () use ($profile, $transaction, $fraudScore) {
                // Update transaction statistics
                $this->updateTransactionStats($profile, $transaction);

                // Update device trust if legitimate
                if ($fraudScore->decision === FraudScore::DECISION_ALLOW) {
                    $deviceId = $transaction->event_properties['metadata']['device_fingerprint_id'] ?? null;
                    if ($deviceId && ! in_array($deviceId, $profile->trusted_devices ?? [])) {
                        $profile->addTrustedDevice($deviceId);
                    }
                }

                // Mark suspicious activity if fraud detected
                if ($fraudScore->isHighRisk()) {
                    $profile->update(
                        [
                            'last_suspicious_activity' => now(),
                        ]
                    );
                }

                // Update profile maturity
                $this->updateProfileMaturity($profile);
            }
        );
    }

    /**
     * Update transaction statistics.
     */
    protected function updateTransactionStats(BehavioralProfile $profile, Transaction $transaction): void
    {
        // Accounts link to their owner by users.uuid (accounts.user_uuid);
        // the profile stores users.id.
        $ownerUuid = User::query()->whereKey($profile->user_id)->value('uuid');

        // Get recent transactions for statistics
        /** @var Collection<int, Transaction> $recentTransactions */
        $recentTransactions = Transaction::whereHas(
            'account',
            function ($query) use ($ownerUuid) {
                $query->where('user_uuid', $ownerUuid);
            }
        )
            ->where('created_at', '>=', now()->subDays(90))
            ->orderBy('created_at', 'desc')
            ->limit(100)
            ->get();

        $profile->updateTransactionStats(
            $recentTransactions
                ->filter(fn (Transaction $recent): bool => $recent->eventAmount() !== null)
                ->map(fn (Transaction $recent): array => [
                    'amount'     => abs((int) $recent->eventAmount()),
                    'created_at' => $recent->eventTime(),
                ])
                ->values()
                ->all()
        );

        // Update counts
        $profile->increment('total_transaction_count');
        $amount = abs($transaction->eventAmount() ?? 0);
        $profile->increment('total_transaction_volume', $amount);

        // Update maximums
        if ($amount > $profile->max_transaction_amount) {
            $profile->update(['max_transaction_amount' => $amount]);
        }

        // Update daily counts
        $todayCount = Transaction::whereHas(
            'account',
            function ($query) use ($ownerUuid) {
                $query->where('user_uuid', $ownerUuid);
            }
        )
            ->whereDate('created_at', today())
            ->count();

        if ($todayCount > $profile->max_daily_transactions) {
            $profile->update(['max_daily_transactions' => $todayCount]);
        }
    }

    /**
     * Update profile maturity.
     */
    protected function updateProfileMaturity(BehavioralProfile $profile): void
    {
        $daysSinceFirst = (int) $profile->created_at->diffInDays(now());

        $profile->update(
            [
                'days_since_first_transaction' => $daysSinceFirst,
                'is_established'               => $daysSinceFirst >= 30 && $profile->total_transaction_count >= 10,
            ]
        );

        // Generate ML features if established
        if ($profile->is_established) {
            $profile->generateMLFeatures();
        }
    }

    /**
     * Calculate profile confidence.
     */
    protected function calculateProfileConfidence(BehavioralProfile $profile): float
    {
        $confidence = 0;

        // Account age factor
        if ($profile->days_since_first_transaction >= 180) {
            $confidence += 30;
        } elseif ($profile->days_since_first_transaction >= 90) {
            $confidence += 20;
        } elseif ($profile->days_since_first_transaction >= 30) {
            $confidence += 10;
        }

        // Transaction count factor
        if ($profile->total_transaction_count >= 100) {
            $confidence += 30;
        } elseif ($profile->total_transaction_count >= 50) {
            $confidence += 20;
        } elseif ($profile->total_transaction_count >= 20) {
            $confidence += 10;
        }

        // Consistency factor
        if ($profile->profile_change_frequency < 5) {
            $confidence += 20;
        }

        // Security factor
        if ($profile->uses_2fa) {
            $confidence += 10;
        }

        // No suspicious activity bonus
        if (
            ! $profile->last_suspicious_activity
            || $profile->last_suspicious_activity->diffInDays(now()) > 90
        ) {
            $confidence += 10;
        }

        return min(100, $confidence);
    }

    /**
     * Detect account draining pattern.
     */
    protected function detectAccountDraining(Transaction $transaction, array $context): bool
    {
        if (($context['type'] ?? null) !== 'withdrawal') {
            return false;
        }

        // The event is already booked, so the balance is what is left after it.
        $amount = abs($transaction->eventAmount() ?? 0);
        $balanceBefore = ($context['account_balance'] ?? 0) + $amount;

        // Withdrawing more than 80% of balance
        return $balanceBefore > 0 && ($amount / $balanceBefore) > 0.8;
    }

    /**
     * Detect unusual sequencing.
     */
    protected function detectUnusualSequencing(array $context): bool
    {
        $lastTxnType = $context['last_transaction_type'] ?? null;
        $currentType = $context['type'] ?? null;
        $timeSinceLast = $context['time_since_last_transaction'] ?? null;

        // Quick deposit->withdrawal sequence
        if (
            $lastTxnType === 'deposit'
            && $currentType === 'withdrawal'
            && $timeSinceLast !== null
            && $timeSinceLast < 30
        ) {
            return true;
        }

        return false;
    }

    /**
     * Detect dormant account activity.
     */
    protected function detectDormantAccountActivity(BehavioralProfile $profile, array $context): bool
    {
        $lastActivity = $profile->updated_at;
        $daysSinceActivity = $lastActivity->diffInDays(now());

        // Account dormant for more than 90 days suddenly active
        return $daysSinceActivity > 90;
    }

    /**
     * Detect sudden pattern change.
     */
    protected function detectPatternChange(BehavioralProfile $profile, array $context): bool
    {
        // Multiple indicators of change
        $changes = 0;

        // New device
        if (
            isset($context['device_data']['fingerprint_id'])
            && ! in_array($context['device_data']['fingerprint_id'], $profile->trusted_devices ?? [])
        ) {
            $changes++;
        }

        // New location
        if (
            isset($context['ip_country'])
            && $context['ip_country'] !== $profile->primary_country
        ) {
            $changes++;
        }

        // Unusual time
        if (
            isset($context['hour_of_day'])
            && $profile->isTransactionTimeUnusual($context['hour_of_day'])
        ) {
            $changes++;
        }

        // Multiple changes indicate potential account compromise
        return $changes >= 2;
    }

    /**
     * Get historical behavior for user.
     */
    public function getHistoricalBehavior(User $user, DateTimeInterface $startDate, DateTimeInterface $endDate): array
    {
        /** @var Collection<int, Transaction> $transactions */
        $transactions = Transaction::whereHas('account', function ($query) use ($user) {
                $query->where('user_uuid', $user->uuid);
        })
            ->whereBetween('created_at', [$startDate, $endDate])
            ->get();

        $totalAmount = $transactions->sum(function ($transaction) {
            return $transaction->event_properties['amount'] ?? 0;
        });
        $transactionCount = $transactions->count();

        // Look for unusual patterns
        $unusualPatterns = [];

        // Check for rapid transactions
        $rapidTransactions = 0;
        $previous = null;
        foreach ($transactions as $transaction) {
            if ($previous instanceof Transaction && $previous->eventTime()->diffInMinutes($transaction->eventTime(), true) < 5) {
                $rapidTransactions++;
            }
            $previous = $transaction;
        }

        if ($rapidTransactions > 3) {
            $unusualPatterns[] = 'rapid_transactions';
        }

        return [
            'avg_transaction_amount' => $transactionCount > 0 ? $totalAmount / $transactionCount : 0,
            'transaction_count'      => $transactionCount,
            'unusual_patterns'       => $unusualPatterns,
        ];
    }

    // ── v2.9.0 Anomaly Detection Enhancements ──

    /**
     * Compute adaptive thresholds based on per-user variance.
     */
    public function computeAdaptiveThresholds(BehavioralProfile $profile): array
    {
        $sensitivity = (float) config('fraud.behavioral.adaptive_sensitivity', 1.5);

        $avgAmount = (float) ($profile->avg_transaction_amount ?? 0);
        $stdDev = (float) ($profile->transaction_amount_std_dev ?? 0);
        $avgDaily = (int) ($profile->avg_daily_transaction_count ?? 0);
        $maxDaily = (float) ($profile->max_daily_volume ?? 0);

        $thresholds = [
            'amount_upper'     => $avgAmount + ($sensitivity * $stdDev),
            'amount_lower'     => max(0, $avgAmount - ($sensitivity * $stdDev)),
            'daily_count_max'  => $avgDaily + (int) ceil($sensitivity * sqrt(max(1, $avgDaily))),
            'daily_volume_max' => $maxDaily * (1 + ($sensitivity * 0.5)),
        ];

        $profile->update([
            'adaptive_thresholds' => $thresholds,
        ]);

        return $thresholds;
    }

    /**
     * Detect behavioral drift using CUSUM-based comparison.
     */
    public function detectDrift(BehavioralProfile $profile, array $recentTransactions): array
    {
        $driftThreshold = (float) config('fraud.behavioral.drift_threshold', 0.3);
        $baselineDays = (int) config('fraud.behavioral.drift_baseline_days', 90);

        // Baseline stats from profile
        $baselineAmount = (float) ($profile->avg_transaction_amount ?? 0);
        $baselineStdDev = (float) ($profile->transaction_amount_std_dev ?? 0);

        if ($baselineAmount <= 0 || empty($recentTransactions)) {
            return ['drifted' => false, 'drift_score' => 0.0, 'details' => []];
        }

        // Recent window (e.g., 7 days) stats
        $recentAmounts = collect($recentTransactions)->pluck('amount')->map(fn ($v) => (float) $v);
        $recentMean = $recentAmounts->average();
        $recentCount = $recentAmounts->count();

        // CUSUM-based drift score
        $meanShift = abs($recentMean - $baselineAmount);
        $normalizedShift = $baselineStdDev > 0 ? $meanShift / $baselineStdDev : ($meanShift > 0 ? 1.0 : 0.0);

        // Frequency drift
        $windowDays = (int) config('fraud.behavioral.drift_window_days', 7);
        $expectedCount = ($profile->avg_daily_transaction_count ?? 0) * $windowDays;
        $countRatio = $expectedCount > 0 ? abs($recentCount - $expectedCount) / $expectedCount : 0;

        $driftScore = min(1.0, ($normalizedShift * 0.6) + ($countRatio * 0.4));
        $drifted = $driftScore > $driftThreshold;

        $profile->update([
            'drift_score'   => round($driftScore * 100, 2),
            'drift_metrics' => [
                'baseline_mean'    => $baselineAmount,
                'recent_mean'      => round($recentMean, 2),
                'normalized_shift' => round($normalizedShift, 4),
                'count_ratio'      => round($countRatio, 4),
            ],
            'last_drift_check_at' => now(),
        ]);

        return [
            'drifted'     => $drifted,
            'drift_score' => round($driftScore, 4),
            'details'     => [
                'baseline_mean'    => $baselineAmount,
                'recent_mean'      => round($recentMean, 2),
                'mean_shift'       => round($meanShift, 2),
                'normalized_shift' => round($normalizedShift, 4),
                'count_ratio'      => round($countRatio, 4),
            ],
        ];
    }

    /**
     * Classify user into a behavioral segment.
     */
    public function classifySegment(BehavioralProfile $profile): string
    {
        $avgAmount = (float) ($profile->avg_transaction_amount ?? 0);
        $totalCount = (int) ($profile->total_transaction_count ?? 0);
        $daysSinceFirst = (int) ($profile->days_since_first_transaction ?? 0);
        $avgMonthly = (int) ($profile->avg_monthly_transaction_count ?? 0);

        // Dormant reactivated: was established but no recent activity
        if ($profile->is_established && $daysSinceFirst > 90 && $avgMonthly < 1) {
            $segment = 'dormant_reactivated';
        } elseif ($daysSinceFirst < 30) {
            // New account: less than 30 days
            $segment = 'new_account';
        } elseif ($avgAmount > 10000 && $avgMonthly > 20) {
            // High value trader: high volume, frequent transactions
            $segment = 'high_value_trader';
        } elseif ($avgMonthly < 5) {
            // Occasional user: infrequent
            $segment = 'occasional_user';
        } else {
            // Default: retail consumer
            $segment = 'retail_consumer';
        }

        $profile->update([
            'user_segment' => $segment,
            'segment_tags' => array_unique(array_merge(
                $profile->segment_tags ?? [],
                [$segment]
            )),
        ]);

        return $segment;
    }
}
