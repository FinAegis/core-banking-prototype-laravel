<?php

declare(strict_types=1);

namespace Tests\MultiConnection\Sepa;

use App\Domain\Sepa\Models\SepaPayment;
use Illuminate\Support\Str;

// The shared idempotency middleware accepts keys of up to 255 characters, so
// the SEPA payment row must store one that long. SQLite never enforces the
// column length; MySQL in strict mode refuses a longer value.
it('stores an idempotency key of 255 characters', function (): void {
    $key = str_repeat('k', 255);

    SepaPayment::query()->create([
        'uuid'            => (string) Str::uuid(),
        'direction'       => 'outgoing',
        'scheme'          => 'sct',
        'status'          => 'pending',
        'amount_cents'    => 100,
        'currency'        => 'EUR',
        'debtor_name'     => 'A',
        'debtor_iban'     => 'LT121000011101001000',
        'creditor_name'   => 'B',
        'creditor_iban'   => 'DE89370400440532013000',
        'end_to_end_id'   => 'E2E' . Str::random(8),
        'message_id'      => 'FAE' . Str::random(8),
        'uetr'            => (string) Str::uuid(),
        'idempotency_key' => $key,
        'user_id'         => 1,
        'metadata'        => [],
    ]);

    expect(SepaPayment::query()->where('idempotency_key', $key)->count())->toBe(1);
});
