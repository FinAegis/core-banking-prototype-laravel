<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use Closure;

/**
 * The time budget for answering an incoming instant payment that waits for
 * our confirmation. Finventi needs the answer within five seconds of sending
 * the webhook, and everything on the way shares that time: reading the
 * payment, the decision, and the answer itself. The webhook starts the clock,
 * each call asks how many seconds it may wait, and a late answer is reported.
 *
 * One clock lives for one request (it is bound as a scoped instance).
 */
final class FinventiInstantClock
{
    /** A call always gets at least this long, so that it is tried at all. */
    private const float MINIMUM = 0.5;

    private ?float $startedAt = null;

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param (Closure(): float)|null $now the time source, for tests
     */
    public function __construct(?Closure $now = null)
    {
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    public function start(): void
    {
        $this->startedAt = ($this->now)();
    }

    public function isRunning(): bool
    {
        return $this->startedAt !== null;
    }

    /**
     * How long the next call may wait: what is left of the budget less the
     * time kept back for the steps after it, never more than the normal API
     * timeout and never less than half a second.
     */
    public function secondsLeft(float $reserve = 0.0): float
    {
        $timeout = (float) max(1, (int) config('sepa.finventi.timeout_seconds', 20));
        if ($this->startedAt === null) {
            return $timeout;
        }

        $left = $this->budget() - $this->elapsed() - $reserve;

        return round(max(self::MINIMUM, min($timeout, $left)), 3);
    }

    public function elapsed(): float
    {
        return $this->startedAt === null ? 0.0 : max(0.0, ($this->now)() - $this->startedAt);
    }

    /**
     * True when the answer took longer than Finventi allows.
     */
    public function isLate(): bool
    {
        return $this->startedAt !== null && $this->elapsed() > (float) config('sepa.finventi.instant_limit_seconds', 5);
    }

    private function budget(): float
    {
        return (float) config('sepa.finventi.instant_budget_seconds', 4.0);
    }
}
