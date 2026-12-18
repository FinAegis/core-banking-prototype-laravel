<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Payee;

use App\Domain\Compliance\Models\ComplianceAlert;
use App\Domain\Sepa\Contracts\PayeeVerifier;
use App\Domain\Sepa\Exceptions\PayeeCheckLimitReached;
use App\Domain\Sepa\Models\SepaPayeeCheck;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Asks the payee name check. An error is "not possible", which the payer
 * may still confirm: the name check never blocks a payment by itself.
 *
 * The law requires the holder's name on a close match, so the protection
 * against reading names in bulk comes from here (legal review of
 * 2026-12-18). Every check counts against the same limits per customer,
 * whichever way it came: the name check API, the wallet page, a payment
 * through the SEPA API, payment rails or GraphQL.
 *
 * - 10 checks a minute and 100 a calendar day (demo: 5 and 30). Past them
 *   the check is not made: a check of its own answers 429
 *   (PayeeCheckLimitReached), and a payment gets "not possible", which the
 *   payer may still confirm, because the check must never stop a payment.
 * - The same IBAN and name again within 15 minutes (the check, then the
 *   payment) gets the answer it already had, without asking or counting.
 * - 5 checks of one IBAN in 24 hours. Further checks of it answer "not
 *   possible" without asking anyone.
 * - 20 different IBANs a day that did not match. Further checks that day
 *   answer "not possible", and one review alert opens for compliance.
 * - One of our own IBANs that got more than 20 answers other than a match
 *   in 24 hours, from everyone together, opens one fraud alert. The
 *   answers themselves do not change.
 *
 * Our own IBANs are answered by our own directory, whatever the provider.
 * Each check is logged without names (SepaPayeeCheck).
 */
final class PayeeCheckGate
{
    public const int CHECKS_PER_MINUTE = 10;

    public const int CHECKS_PER_DAY = 100;

    public const int DEMO_CHECKS_PER_MINUTE = 5;

    public const int DEMO_CHECKS_PER_DAY = 30;

    public const int CHECKS_PER_IBAN = 5;

    public const int MISMATCHED_IBANS_PER_DAY = 20;

    public const int IBAN_ALERT_ANSWERS = 20;

    private const int WINDOW_SECONDS = 60;

    /** The same IBAN and name again within this time gets the same answer. */
    private const int REPEAT_SECONDS = 900;

    private const int LOCK_SECONDS = 20;

    private const int LOCK_WAIT_SECONDS = 10;

    public function __construct(
        private readonly Container $container,
        private readonly PayeeDirectory $directory,
    ) {
    }

    public function check(User $user, Iban $iban, string $name, bool $forPayment = false): PayeeCheck
    {
        $hash = SepaPayeeCheck::ibanHash($iban);
        $answerKey = self::answerKey($user, $hash, $name);
        $remembered = self::remembered($answerKey);
        if ($remembered !== null) {
            return $remembered;
        }

        $overLimit = $this->countAgainstLimits($user, $forPayment);

        // One check at a time per customer, so that parallel requests cannot
        // all pass the per-IBAN and mismatch counts read below.
        try {
            return Cache::lock('sepa-payee-check:lock:' . $user->getKey(), self::LOCK_SECONDS)
                ->block(self::LOCK_WAIT_SECONDS, fn (): PayeeCheck => $this->checkLocked($user, $iban, $name, $hash, $answerKey, $overLimit));
        } catch (LockTimeoutException) {
            return new PayeeCheck(PayeeMatch::NotPossible);
        }
    }

    private function checkLocked(User $user, Iban $iban, string $name, string $hash, string $answerKey, ?string $overLimit): PayeeCheck
    {
        $own = self::isOurs($iban);
        $path = $own ? 'own' : (string) config('sepa.vop.provider', 'simulated');

        $reason = $overLimit ?? $this->refusal($user, $hash);
        if ($reason !== null) {
            $check = new PayeeCheck(PayeeMatch::NotPossible);
        } else {
            [$check, $reason] = $this->ask($user, $iban, $name, $own);
        }

        if ($reason === null) {
            Cache::put($answerKey, ['result' => $check->result->value, 'suggested_name' => $check->suggestedName], self::REPEAT_SECONDS);
        }

        SepaPayeeCheck::query()->create([
            'user_id'   => $user->id,
            'iban_hash' => $hash,
            'country'   => $iban->country(),
            'path'      => mb_substr($path, 0, 16),
            'result'    => $check->result->value,
            'reason'    => $reason,
            'limited'   => in_array($reason, ['iban_limit', 'mismatch_limit', 'rate_limit'], true),
        ]);

        if ($reason === null && $check->result !== PayeeMatch::Match) {
            $this->watchMismatches($user);
            if ($own) {
                $this->watchOurIban($hash);
            }
        }

        return $check;
    }

    public static function limitKey(User $user): string
    {
        return 'sepa-payee-check:user:' . $user->getKey();
    }

    /**
     * Counted first, with atomic increments, so that checks at the same
     * moment cannot all pass the limit together. Past a limit a check of its
     * own throws; a payment gets the reason, and so "not possible".
     */
    private function countAgainstLimits(User $user, bool $forPayment): ?string
    {
        $demo = (bool) config('demo.mode', false);
        $perMinute = $demo ? self::DEMO_CHECKS_PER_MINUTE : self::CHECKS_PER_MINUTE;
        $perDay = $demo ? self::DEMO_CHECKS_PER_DAY : self::CHECKS_PER_DAY;

        $key = self::limitKey($user);
        if (RateLimiter::hit($key, self::WINDOW_SECONDS) > $perMinute) {
            if ($forPayment) {
                return 'rate_limit';
            }
            throw new PayeeCheckLimitReached(max(1, RateLimiter::availableIn($key)), $perMinute);
        }

        $dayKey = self::dayKey($user);
        Cache::add($dayKey, 0, now()->addDays(2));
        if ((int) Cache::increment($dayKey) > $perDay) {
            if ($forPayment) {
                return 'rate_limit';
            }
            throw new PayeeCheckLimitReached(max(1, (int) now()->diffInSeconds(now()->addDay()->startOfDay())), $perDay);
        }

        return null;
    }

    private static function answerKey(User $user, string $ibanHash, string $name): string
    {
        $plainName = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));

        return 'sepa-payee-check:answer:' . $user->getKey() . ':' . hash('sha256', $ibanHash . '|' . $plainName);
    }

    private static function remembered(string $answerKey): ?PayeeCheck
    {
        $answer = Cache::get($answerKey);
        if (! is_array($answer)) {
            return null;
        }

        $result = PayeeMatch::tryFrom((string) ($answer['result'] ?? ''));
        $name = $answer['suggested_name'] ?? null;

        return $result === null ? null : new PayeeCheck($result, is_string($name) ? $name : null);
    }

    private function refusal(User $user, string $hash): ?string
    {
        if ($this->mismatchedIbansToday($user) >= self::MISMATCHED_IBANS_PER_DAY) {
            return 'mismatch_limit';
        }

        // Answered checks only: a refused one does not extend the wait.
        $sameIban = SepaPayeeCheck::query()
            ->where('user_id', $user->id)
            ->where('iban_hash', $hash)
            ->whereNull('reason')
            ->where('created_at', '>=', now()->subDay())
            ->count();

        return $sameIban >= self::CHECKS_PER_IBAN ? 'iban_limit' : null;
    }

    /**
     * @return array{0: PayeeCheck, 1: string|null}
     */
    private function ask(User $user, Iban $iban, string $name, bool $own): array
    {
        try {
            $check = $own
                ? $this->directory->answer($iban, $name, $user)
                : $this->container->make(PayeeVerifier::class)->verify($iban, $name);

            return [$check, null];
        } catch (Throwable $e) {
            Log::warning('SEPA: the payee name check failed.', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return [new PayeeCheck(PayeeMatch::NotPossible), 'error'];
        }
    }

    private function mismatchedIbansToday(User $user): int
    {
        return SepaPayeeCheck::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->startOfDay())
            ->whereNull('reason')
            ->where('result', '!=', PayeeMatch::Match->value)
            ->distinct()
            ->count('iban_hash');
    }

    private function watchMismatches(User $user): void
    {
        if ($this->mismatchedIbansToday($user) < self::MISMATCHED_IBANS_PER_DAY) {
            return;
        }

        if (! Cache::add('sepa-payee-check:review:' . $user->getKey() . ':' . now()->format('Ymd'), true, now()->addDays(2))) {
            return;
        }

        $this->openAlert(
            type: 'sepa_payee_check_review',
            title: 'Many payee name checks did not match',
            description: 'A customer checked ' . self::MISMATCHED_IBANS_PER_DAY . ' different IBANs today whose names did not match. Further checks today answer "not possible". Check whether the customer is collecting names behind IBANs.',
            entityType: 'user',
            entityId: (string) $user->uuid,
            userId: (int) $user->id,
        );
    }

    private function watchOurIban(string $hash): void
    {
        $answers = SepaPayeeCheck::query()
            ->where('iban_hash', $hash)
            ->where('path', 'own')
            ->whereNull('reason')
            ->where('result', '!=', PayeeMatch::Match->value)
            ->where('created_at', '>=', now()->subDay())
            ->count();

        if ($answers <= self::IBAN_ALERT_ANSWERS) {
            return;
        }

        if (! Cache::add('sepa-payee-check:iban-alert:' . $hash, true, now()->addDay())) {
            return;
        }

        $this->openAlert(
            type: 'sepa_payee_check_iban',
            title: 'One of our IBANs gets many failed payee name checks',
            description: 'One of our IBANs got more than ' . self::IBAN_ALERT_ANSWERS . ' payee name check answers other than a match in 24 hours. Someone may be trying to learn the holder\'s name. The IBAN is identified by its hash in the payee check log.',
            entityType: 'sepa_iban',
            entityId: $hash,
            userId: null,
        );
    }

    private function openAlert(string $type, string $title, string $description, string $entityType, string $entityId, ?int $userId): void
    {
        try {
            ComplianceAlert::query()->create([
                'alert_id'    => (string) Str::uuid(),
                'type'        => $type,
                'severity'    => 'medium',
                'status'      => 'open',
                'title'       => $title,
                'description' => $description,
                'source'      => 'sepa_payee_check',
                'entity_type' => $entityType,
                'entity_id'   => $entityId,
                'user_id'     => $userId,
                'detected_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('SEPA: a payee name check alert could not be opened.', ['type' => $type, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        Log::warning('SEPA: ' . $title . '.', ['type' => $type]);
    }

    private static function isOurs(Iban $iban): bool
    {
        $bankCode = (string) config('sepa.bank_code', '');

        return $bankCode !== '' && $iban->country() === 'LT' && substr($iban->value(), 4, 5) === $bankCode;
    }

    private static function dayKey(User $user): string
    {
        return 'sepa-payee-check:day:' . $user->getKey() . ':' . now()->format('Ymd');
    }
}
