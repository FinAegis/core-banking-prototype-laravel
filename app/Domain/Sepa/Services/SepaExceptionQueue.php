<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The operator exception queue. There is at most one open case per type and
 * payment: opening it again returns the open case.
 */
final class SepaExceptionQueue
{
    /**
     * @param array<string, mixed> $details
     */
    public function open(string $type, ?SepaPayment $payment, array $details): SepaException
    {
        $existing = $this->openCase($type, $payment);
        if ($existing instanceof SepaException) {
            return $existing;
        }

        try {
            $case = SepaException::query()->create([
                'uuid'            => (string) Str::uuid(),
                'type'            => $type,
                'sepa_payment_id' => $payment?->id,
                'status'          => SepaException::OPEN,
                'open_marker'     => true,
                'details'         => $details,
            ]);
        } catch (UniqueConstraintViolationException) {
            $raced = $this->openCase($type, $payment);
            if ($raced instanceof SepaException) {
                return $raced;
            }

            throw new RuntimeException("A SEPA exception case of type {$type} could not be opened.");
        }

        Log::warning('SEPA: a case was opened in the exception queue.', [
            'case'         => $case->uuid,
            'type'         => $type,
            'sepa_payment' => $payment?->uuid,
        ]);

        return $case;
    }

    private function openCase(string $type, ?SepaPayment $payment): ?SepaException
    {
        if (! $payment instanceof SepaPayment) {
            return null;
        }

        return SepaException::query()
            ->where('type', $type)
            ->where('sepa_payment_id', $payment->id)
            ->where('status', SepaException::OPEN)
            ->first();
    }
}
