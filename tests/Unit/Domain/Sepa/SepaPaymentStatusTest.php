<?php

declare(strict_types=1);

use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus as S;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaPayment;
use Illuminate\Support\Str;

uses(Tests\TestCase::class);

it('allows only the documented moves', function (S $from, S $to, bool $allowed): void {
    expect($from->canMoveTo($to))->toBe($allowed);
})->with([
    [S::Pending, S::Submitted, true],
    [S::Pending, S::Rejected, true],
    [S::Submitted, S::Settled, true],
    [S::Submitted, S::Rejected, true],
    [S::Received, S::Credited, true],
    [S::Received, S::Rejected, true],
    [S::Settled, S::Rejected, false],
    [S::Credited, S::Rejected, false],
    [S::Rejected, S::Settled, false],
    [S::Pending, S::Settled, false],
    [S::Submitted, S::Unknown, true],
    [S::Unknown, S::Settled, true],
    [S::Unknown, S::Rejected, true],
    [S::Settled, S::Returned, true],
    [S::Credited, S::Returned, true],
    [S::Unknown, S::Submitted, false],
    [S::Returned, S::Settled, false],
    [S::Pending, S::Unknown, false],
]);

it('knows the final states', function (): void {
    expect(S::Rejected->isFinal())->toBeTrue()
        ->and(S::Returned->isFinal())->toBeTrue()
        ->and(S::Settled->isFinal())->toBeFalse()
        ->and(S::Credited->isFinal())->toBeFalse()
        ->and(S::Unknown->isFinal())->toBeFalse()
        ->and(S::Submitted->isFinal())->toBeFalse();
});

function sepaTestPayment(S $status): SepaPayment
{
    return SepaPayment::query()->create([
        'uuid'          => (string) Str::uuid(),
        'direction'     => SepaDirection::Outgoing,
        'scheme'        => SepaScheme::Sct,
        'status'        => $status,
        'amount_cents'  => 1000,
        'currency'      => 'EUR',
        'debtor_name'   => 'A',
        'debtor_iban'   => 'LT121000011101001000',
        'creditor_name' => 'B',
        'creditor_iban' => 'DE89370400440532013000',
        'end_to_end_id' => 'E2E-' . Str::random(8),
        'message_id'    => 'FAE' . Str::random(8),
        'uetr'          => (string) Str::uuid(),
        'metadata'      => [],
    ]);
}

it('moves only from the state it was read in', function (): void {
    $payment = sepaTestPayment(S::Submitted);
    $stale = SepaPayment::query()->findOrFail($payment->id);

    expect($payment->moveTo(S::Settled, ['settled_at' => now()]))->toBeTrue()
        ->and($stale->moveTo(S::Rejected))->toBeFalse()
        ->and($payment->fresh()?->status)->toBe(S::Settled);
});

it('refuses a move that is not allowed', function (): void {
    sepaTestPayment(S::Settled)->moveTo(S::Rejected);
})->throws(LogicException::class);
