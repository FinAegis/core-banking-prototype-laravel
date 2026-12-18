<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Operations;

use App\Domain\CardIssuance\Models\CardTopUp;
use App\Domain\CardIssuance\Models\CardWithdrawal;
use App\Domain\Wallet\Models\WalletSendRecord;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

/**
 * The operations checks shown on the admin Operations page and returned by
 * GET /api/v1/ops/health. Every check reads our own database and cache
 * only. A check that throws becomes a failure, never an error page.
 */
final class OperationsStatus
{
    /** The scheduler records a run every five minutes. */
    private const int SCHEDULER_WARN_MINUTES = 10;

    private const int SCHEDULER_FAIL_MINUTES = 20;

    /** Nightly jobs must have succeeded within this many hours. */
    private const int DAILY_JOB_HOURS = 26;

    private const int FAILED_JOBS_FAIL = 25;

    private const int SEND_WAIT_MINUTES = 30;

    /** The fee payer balance is read hourly. */
    private const int SPONSOR_READING_HOURS = 3;

    public function __construct(private readonly OperationsMarks $marks)
    {
    }

    /**
     * @return list<OperationsCheck>
     */
    public function checks(): array
    {
        $checks = [
            $this->guard('database', 'Database', fn () => $this->database()),
            $this->guard('cache', 'Cache', fn () => $this->cache()),
            $this->guard('scheduler', 'Scheduler', fn () => $this->scheduler()),
            $this->guard('queues', 'Job queues', fn () => $this->queues()),
            $this->guard('failed_jobs', 'Failed jobs', fn () => $this->failedJobs()),
        ];

        // backup:run is scheduled in production only (routes/console.php).
        if (app()->environment('production')) {
            $checks[] = $this->guard('backup', 'Nightly backup', fn () => $this->dailyJob('backup'));
        }

        $checks[] = $this->guard('ledger', 'Balance check', fn () => $this->dailyJob('ledger'));

        if ((string) config('wallet.solana.sponsor.secret_key', '') !== '') {
            $checks[] = $this->guard('solana_sponsor', 'Solana fee payer', fn () => $this->solanaSponsor());
        }

        $checks[] = $this->guard('wallet_sends', 'Wallet sends', fn () => $this->walletSends());
        $checks[] = $this->guard('cards', 'Card top-ups and withdrawals', fn () => $this->cards());

        return $checks;
    }

    /**
     * @param  list<OperationsCheck>  $checks
     */
    public static function overall(array $checks): CheckStatus
    {
        $worst = CheckStatus::Ok;

        foreach ($checks as $check) {
            if ($check->status->weight() > $worst->weight()) {
                $worst = $check->status;
            }
        }

        return $worst;
    }

    /**
     * @param  Closure(): array{0: CheckStatus, 1: string}  $check
     */
    private function guard(string $key, string $label, Closure $check): OperationsCheck
    {
        try {
            [$status, $detail] = $check();
        } catch (Throwable $e) {
            $status = CheckStatus::Fail;
            $detail = 'This check could not run (' . class_basename($e) . ').';
        }

        return new OperationsCheck($key, $label, $status, $detail);
    }

    /** @return array{0: CheckStatus, 1: string} */
    private function database(): array
    {
        DB::select('select 1');

        return [CheckStatus::Ok, 'The database answers.'];
    }

    /** @return array{0: CheckStatus, 1: string} */
    private function cache(): array
    {
        $key = 'operations:cache-probe';
        $value = Str::random(16);
        Cache::put($key, $value, 60);

        return Cache::get($key) === $value
            ? [CheckStatus::Ok, 'The cache stores and reads values.']
            : [CheckStatus::Fail, 'The cache did not return the value it was given.'];
    }

    /** @return array{0: CheckStatus, 1: string} */
    private function scheduler(): array
    {
        $last = $this->marks->read('scheduler')['success_at'] ?? null;

        if ($last === null) {
            return [CheckStatus::Warn, 'No scheduler run is recorded yet.'];
        }

        $minutes = (int) floor(abs(now()->diffInMinutes(CarbonImmutable::parse($last))));

        $ago = match (true) {
            $minutes < 1   => 'less than a minute ago',
            $minutes === 1 => '1 minute ago',
            default        => "{$minutes} minutes ago",
        };

        if ($minutes > self::SCHEDULER_FAIL_MINUTES) {
            return [CheckStatus::Fail, "The scheduler last ran {$ago}, so scheduled jobs are not running."];
        }

        if ($minutes > self::SCHEDULER_WARN_MINUTES) {
            return [CheckStatus::Warn, "The scheduler last ran {$ago}."];
        }

        return [CheckStatus::Ok, "The scheduler last ran {$ago}."];
    }

    /** @return array{0: CheckStatus, 1: string} */
    private function queues(): array
    {
        $warn = max(1, (int) config('operations.queue_warn', 200));
        $fail = max($warn, (int) config('operations.queue_fail', 2000));
        /** @var list<string> $names */
        $names = (array) config('operations.queues', ['default']);

        // Waiting jobs only: size() also counts delayed jobs (reminders due in
        // days) and the ones being worked on.
        $connection = Queue::connection();
        $total = 0;
        $longest = '';
        $longestSize = 0;
        foreach ($names as $name) {
            $size = method_exists($connection, 'pendingSize')
                ? (int) $connection->pendingSize($name)
                : (int) $connection->size($name);
            $total += $size;
            if ($size > $longestSize) {
                $longest = $name;
                $longestSize = $size;
            }
        }

        $detail = match (true) {
            $total === 0            => 'No job is waiting.',
            $total === $longestSize => ($total === 1 ? '1 job is' : "{$total} jobs are") . " waiting, in the {$longest} queue.",
            default                 => "{$total} jobs are waiting. The longest queue is {$longest} with {$longestSize}.",
        };

        return match (true) {
            $longestSize >= $fail => [CheckStatus::Fail, $detail],
            $longestSize >= $warn => [CheckStatus::Warn, $detail],
            default               => [CheckStatus::Ok, $detail],
        };
    }

    /** @return array{0: CheckStatus, 1: string} */
    private function failedJobs(): array
    {
        // The newest rows only: failed_jobs keeps every stack trace and has no
        // index on failed_at.
        $since = now()->subHour();
        $count = DB::table('failed_jobs')->orderByDesc('id')->limit(self::FAILED_JOBS_FAIL)->pluck('failed_at')
            ->filter(fn ($at): bool => $at !== null && CarbonImmutable::parse((string) $at)->greaterThanOrEqualTo($since))
            ->count();

        if ($count === 0) {
            return [CheckStatus::Ok, 'No job failed in the last hour.'];
        }

        $detail = $count === 1 ? '1 job failed in the last hour.' : "{$count} jobs failed in the last hour.";

        return [$count >= self::FAILED_JOBS_FAIL ? CheckStatus::Fail : CheckStatus::Warn, $detail];
    }

    /** @return array{0: CheckStatus, 1: string} */
    private function dailyJob(string $job): array
    {
        $mark = $this->marks->read($job);
        $success = $mark['success_at'] ?? null;
        $failure = $mark['failure_at'] ?? null;

        if ($success === null && $failure === null) {
            return [CheckStatus::Warn, 'No run is recorded yet.'];
        }

        if ($failure !== null && ($success === null || CarbonImmutable::parse($failure)->greaterThan(CarbonImmutable::parse($success)))) {
            $why = $mark['detail'] ?? null;

            return [CheckStatus::Fail, 'The last run failed at ' . self::time($failure) . '.' . ($why ? " {$why}" : '')];
        }

        if (CarbonImmutable::parse($success)->lessThan(now()->subHours(self::DAILY_JOB_HOURS))) {
            return [CheckStatus::Fail, 'The last success was at ' . self::time($success) . ', more than ' . self::DAILY_JOB_HOURS . ' hours ago.'];
        }

        return [CheckStatus::Ok, 'The last run succeeded at ' . self::time($success) . '.'];
    }

    /** @return array{0: CheckStatus, 1: string} */
    private function solanaSponsor(): array
    {
        $mark = $this->marks->read('solana_sponsor');
        $at = $mark['success_at'] ?? null;
        $lamports = $mark['data']['lamports'] ?? null;
        $threshold = $mark['data']['threshold'] ?? null;

        if ($at === null || ! is_int($lamports) || ! is_int($threshold)) {
            return [CheckStatus::Warn, 'No balance reading is recorded yet.'];
        }

        $sol = self::sol($lamports);

        if ($lamports < $threshold) {
            return [CheckStatus::Fail, "The fee payer holds {$sol} SOL, below the alert level of " . self::sol($threshold) . ' SOL. Top it up.'];
        }

        if (CarbonImmutable::parse($at)->lessThan(now()->subHours(self::SPONSOR_READING_HOURS))) {
            return [CheckStatus::Warn, "The fee payer held {$sol} SOL at " . self::time($at) . ', and no newer reading is recorded.'];
        }

        return [CheckStatus::Ok, "The fee payer holds {$sol} SOL."];
    }

    /** @return array{0: CheckStatus, 1: string} */
    private function walletSends(): array
    {
        $cutoff = now()->subMinutes(self::SEND_WAIT_MINUTES);
        $count = WalletSendRecord::query()
            ->where('status', WalletSendRecord::STATUS_SUBMITTED)
            ->where(fn ($q) => $q->where('submitted_at', '<=', $cutoff)
                ->orWhere(fn ($q) => $q->whereNull('submitted_at')->where('created_at', '<=', $cutoff)))
            ->count();

        if ($count === 0) {
            return [CheckStatus::Ok, 'No submitted send has waited more than ' . self::SEND_WAIT_MINUTES . ' minutes.'];
        }

        $sends = $count === 1 ? '1 send has' : "{$count} sends have";

        return [CheckStatus::Warn, "{$sends} waited more than " . self::SEND_WAIT_MINUTES . ' minutes for confirmation.'];
    }

    /** @return array{0: CheckStatus, 1: string} */
    private function cards(): array
    {
        $topUps = CardTopUp::query()->where('status', CardTopUp::STATUS_NEEDS_ATTENTION)->count();
        $withdrawals = CardWithdrawal::query()->where('status', CardWithdrawal::STATUS_NEEDS_ATTENTION)->count();

        if ($topUps === 0 && $withdrawals === 0) {
            return [CheckStatus::Ok, 'No card top-up or withdrawal needs an operator.'];
        }

        $parts = [];
        if ($topUps > 0) {
            $parts[] = $topUps === 1 ? '1 card top-up' : "{$topUps} card top-ups";
        }
        if ($withdrawals > 0) {
            $parts[] = $withdrawals === 1 ? '1 card withdrawal' : "{$withdrawals} card withdrawals";
        }

        return [CheckStatus::Warn, implode(' and ', $parts) . ' need an operator.'];
    }

    private static function time(string $iso): string
    {
        return CarbonImmutable::parse($iso)->utc()->format('Y-m-d H:i') . ' UTC';
    }

    private static function sol(int $lamports): string
    {
        $sol = rtrim(rtrim(bcdiv((string) $lamports, '1000000000', 9), '0'), '.');

        return $sol === '' ? '0' : $sol;
    }
}
