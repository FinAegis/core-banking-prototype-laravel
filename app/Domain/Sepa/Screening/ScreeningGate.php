<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Contracts\SepaScreening;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks the bound screening and fails closed: an error, or an answer slower
 * than sepa.screening.budget_ms, counts as "unavailable". An instant payment
 * has ten seconds end to end, so screening gets a small part of it.
 *
 * A payment with a bank in a country under a measure
 * (sepa.screening.blocked_countries) is a hit whatever the names, on every
 * rail, before any list is asked (legal review of 2026-12-18, point M9).
 */
final class ScreeningGate
{
    public function __construct(private readonly Container $container)
    {
    }

    public function check(ScreeningSubject $subject): ScreeningResult
    {
        if ($subject->direction !== 'customer') {
            $blocked = CounterpartyCountry::blocked(CounterpartyCountry::of($subject->iban, $subject->bic, $subject->country));
            if ($blocked !== null) {
                return ScreeningResult::hit(CounterpartyCountry::MEASURE_LIST, $blocked, null, 'country');
            }
        }

        $budgetMs = max(1, (int) config('sepa.screening.budget_ms', 2000));
        $started = hrtime(true);

        try {
            $result = $this->container->make(SepaScreening::class)->screen($subject);
        } catch (Throwable $e) {
            Log::error('SEPA: screening failed, so the payment is treated as not checked.', [
                'direction' => $subject->direction,
                'error'     => mb_substr($e->getMessage(), 0, 300),
            ]);

            return ScreeningResult::unavailable();
        }

        $elapsedMs = (hrtime(true) - $started) / 1_000_000;
        if ($elapsedMs > $budgetMs) {
            Log::error('SEPA: screening answered too late, so the payment is treated as not checked.', [
                'direction'  => $subject->direction,
                'elapsed_ms' => (int) $elapsedMs,
                'budget_ms'  => $budgetMs,
            ]);

            return ScreeningResult::unavailable();
        }

        return $result;
    }
}
