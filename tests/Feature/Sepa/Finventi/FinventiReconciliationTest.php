<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;
use Tests\Support\LedgerBalances;

/*
 * The daily reconciliation compares Finventi's own list of the day's
 * payments with our SEPA payments and the ledger. Every difference opens one
 * operator case.
 */

beforeEach(function (): void {
    FinventiTestKit::enable();
    Http::preventStrayRequests();
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $this->travelTo(now()->setDate(2026, 12, 13)->setTime(10, 0));
    $this->freezeTime();
    $this->listed = [];
    // The ids Finventi gives the next payments we create, in order.
    $this->ids = new ArrayObject();
    Http::fake([
        FinventiTestKit::API . '/v3/payments/sepa'                => fn () => Http::response(FinventiTestKit::payment(['id' => $this->ids->offsetGet($this->ids->count() - 1), 'status' => 'COMPLETED']), 201),
        FinventiTestKit::TOKEN_URL                                => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments?*direction=INBOUND*' => Http::response(['data' => [], 'meta' => ['nextPageToken' => null]]),
        FinventiTestKit::API . '/v3/payments?datetimeFrom=*'      => fn () => Http::response(['data' => $this->listed, 'meta' => ['nextPageToken' => null]]),
    ]);
});

/**
 * An outgoing payment that Finventi created as $id and reported completed.
 *
 * @param ArrayObject<int, int> $ids
 */
function reconSettled(ArrayObject $ids, User $user, Account $account, int $id, string $key): SepaPayment
{
    $ids->append($id);

    $payment = app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: 'Hans Muster',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '25.00',
        remittanceInfo: null,
        idempotencyKey: $key,
    ));

    $payment->refresh();
    expect($payment->status)->toBe(SepaPaymentStatus::Settled);

    return $payment;
}

/**
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function reconItem(array $overrides = []): array
{
    return array_replace(['id' => 555, 'type' => 'PAYMENT', 'direction' => 'OUTBOUND', 'scheme' => 'SEPA_CT', 'status' => 'COMPLETED', 'amount' => 2500, 'currency' => 'EUR', 'endToEndId' => 'X', 'createdAt' => '2026-12-13T10:00:00Z'], $overrides);
}

/** @return array<string, int> */
function reconCases(): array
{
    return SepaException::query()->get()->countBy('type')->all();
}

it('finds nothing to report when both sides agree', function (): void {
    $payment = reconSettled($this->ids, $this->user, $this->account, 555, 'r-1');
    $this->listed = [reconItem(['endToEndId' => $payment->end_to_end_id])];

    $this->travelTo(now()->setDate(2026, 12, 14)->setTime(1, 30));
    $this->artisan('sepa:finventi-reconcile')->assertSuccessful();

    expect(reconCases())->toBe([]);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'datetimeFrom=2026-12-12T23%3A00%3A00Z')
        && str_contains($request->url(), 'datetimeTo=2026-12-14T01%3A00%3A00Z')
        && str_contains($request->url(), 'types=PAYMENT&types=PAYMENT_RETURN'));
});

it('opens one case for each kind of difference', function (): void {
    $settled = reconSettled($this->ids, $this->user, $this->account, 555, 'r-1');
    $missingThere = reconSettled($this->ids, $this->user, $this->account, 556, 'r-2');
    $wrongAmount = reconSettled($this->ids, $this->user, $this->account, 557, 'r-3');
    $wrongStatus = reconSettled($this->ids, $this->user, $this->account, 558, 'r-4');

    $this->listed = [
        reconItem(['id' => 555, 'endToEndId' => $settled->end_to_end_id]),
        reconItem(['id' => 557, 'endToEndId' => $wrongAmount->end_to_end_id, 'amount' => 2600]),
        reconItem(['id' => 558, 'endToEndId' => $wrongStatus->end_to_end_id, 'status' => 'REJECTED']),
        // A received payment that never reached us.
        reconItem(['id' => 970, 'direction' => 'INBOUND', 'amount' => 900]),
        // Another day: not this reconciliation's business.
        reconItem(['id' => 971, 'direction' => 'INBOUND', 'createdAt' => '2026-12-12T23:30:00Z']),
        // Not SEPA: handled as its own case elsewhere.
        reconItem(['id' => 972, 'direction' => 'INBOUND', 'scheme' => 'SWIFT']),
    ];
    // Before reporting 556 as missing, Finventi is asked for it.
    Http::fake([FinventiTestKit::API . '/v3/payments/556' => Http::response(['code' => 'NOT_FOUND', 'message' => 'not found'], 404)]);

    $this->travelTo(now()->setDate(2026, 12, 14)->setTime(1, 30));
    $this->artisan('sepa:finventi-reconcile')->assertSuccessful();
    $this->artisan('sepa:finventi-reconcile')->assertSuccessful();

    expect(reconCases())->toEqual([
        'finventi_recon_missing_there'   => 1,
        'finventi_recon_amount_mismatch' => 1,
        'finventi_recon_status_mismatch' => 1,
        'finventi_recon_missing_here'    => 1,
    ]);
    expect(SepaException::query()->where('type', 'finventi_recon_missing_there')->value('sepa_payment_id'))->toBe($missingThere->id)
        ->and(SepaException::query()->where('type', 'finventi_recon_amount_mismatch')->value('sepa_payment_id'))->toBe($wrongAmount->id)
        ->and(SepaException::query()->where('type', 'finventi_recon_status_mismatch')->value('sepa_payment_id'))->toBe($wrongStatus->id)
        ->and(SepaException::query()->where('type', 'finventi_recon_missing_here')->first()?->details['finventi_id'] ?? null)->toBe(970);
});

it('reports a settled payment whose ledger booking is missing', function (): void {
    $payment = reconSettled($this->ids, $this->user, $this->account, 555, 'r-1');
    $this->listed = [reconItem(['endToEndId' => $payment->end_to_end_id])];
    // The debit is gone from the ledger: here it is pointed at another reference.
    App\Domain\Account\Ledger\Models\LedgerPosting::query()->where('reference', "sepa:out:{$payment->uuid}")->update(['reference' => 'moved-away']);

    $this->travelTo(now()->setDate(2026, 12, 14)->setTime(1, 30));
    $this->artisan('sepa:finventi-reconcile', ['--date' => '2026-12-13'])->assertSuccessful();

    expect(reconCases())->toBe(['finventi_recon_ledger_mismatch' => 1]);
});

it('does nothing unless SEPA runs on Finventi', function (): void {
    config(['sepa.transport' => 'simulator']);

    $this->artisan('sepa:finventi-reconcile', ['--date' => '2026-12-13'])->assertSuccessful();

    Http::assertNothingSent();
});

it('refuses a date that is not a past day', function (): void {
    $this->artisan('sepa:finventi-reconcile', ['--date' => 'yesterday-ish'])->assertFailed();
    $this->artisan('sepa:finventi-reconcile', ['--date' => '2026-12-13'])->assertFailed();
});

/**
 * A received payment that Finventi created as $id at $finventiCreatedAt, in
 * $status, and that we stored as received from Finventi.
 */
function reconReceived(Account $account, int $id, string $status = 'credited'): SepaPayment
{
    return SepaPayment::query()->create([
        'uuid'          => (string) Illuminate\Support\Str::uuid(),
        'direction'     => App\Domain\Sepa\Enums\SepaDirection::Incoming->value,
        'scheme'        => App\Domain\Sepa\Enums\SepaScheme::Sct->value,
        'status'        => $status,
        'account_uuid'  => $account->uuid,
        'amount_cents'  => 900,
        'currency'      => 'EUR',
        'debtor_name'   => 'Jonas Jonaitis',
        'debtor_iban'   => 'DE89370400440532013000',
        'creditor_name' => 'Ona Onaite',
        'creditor_iban' => 'LT601010012345678901',
        'end_to_end_id' => "IN-{$id}",
        'message_id'    => App\Domain\Sepa\Finventi\FinventiIds::incomingMessageId($id),
        'uetr'          => (string) Illuminate\Support\Str::uuid(),
    ]);
}

it('accepts a received payment we refused when Finventi shows it settled and sent back', function (): void {
    reconReceived($this->account, 980, 'rejected');
    $this->listed = [
        reconItem(['id' => 980, 'direction' => 'INBOUND', 'amount' => 900, 'endToEndId' => 'IN-980']),
        // The return Finventi made for it.
        reconItem(['id' => 981, 'type' => 'PAYMENT_RETURN', 'direction' => 'OUTBOUND', 'amount' => 900, 'parentPaymentId' => 980]),
    ];

    $this->travelTo(now()->setDate(2026, 12, 14)->setTime(1, 30));
    $this->artisan('sepa:finventi-reconcile')->assertSuccessful();

    expect(reconCases())->toBe([]);
});

it('still reports a received payment we refused when Finventi settled it and nothing was sent back', function (): void {
    reconReceived($this->account, 980, 'rejected');
    $this->listed = [reconItem(['id' => 980, 'direction' => 'INBOUND', 'amount' => 900, 'endToEndId' => 'IN-980'])];

    $this->travelTo(now()->setDate(2026, 12, 14)->setTime(1, 30));
    $this->artisan('sepa:finventi-reconcile')->assertSuccessful();

    expect(reconCases())->toBe(['finventi_recon_status_mismatch' => 1]);
});

it('checks a transfer on the day it went to Finventi, not the day it was made', function (): void {
    // Made two days ago and held for screening; sent yesterday.
    $this->travelTo(now()->setDate(2026, 12, 11)->setTime(10, 0));
    $payment = reconSettled($this->ids, $this->user, $this->account, 555, 'r-1');
    $payment->forceFill(['submitted_at' => now()->setDate(2026, 12, 13)->setTime(9, 0)])->save();
    $this->listed = [];

    $this->travelTo(now()->setDate(2026, 12, 14)->setTime(1, 30));
    $this->artisan('sepa:finventi-reconcile', ['--date' => '2026-12-11'])->assertSuccessful();
    expect(reconCases())->toBe([]);

    $this->listed = [reconItem(['endToEndId' => $payment->end_to_end_id, 'createdAt' => '2026-12-13T09:00:00Z'])];
    $this->artisan('sepa:finventi-reconcile', ['--date' => '2026-12-13'])->assertSuccessful();
    expect(reconCases())->toBe([]);
});

it('does not report a received payment we stored a day late when Finventi has it on its own day', function (): void {
    // Finventi created it in the evening of the 12th; the poll stored it on the 13th.
    reconReceived($this->account, 982);
    Http::fake([FinventiTestKit::API . '/v3/payments/982' => Http::response(FinventiTestKit::payment(['id' => 982, 'direction' => 'INBOUND', 'status' => 'COMPLETED', 'createdAt' => '2026-12-12T20:00:00Z']))]);
    $this->listed = [];

    $this->travelTo(now()->setDate(2026, 12, 14)->setTime(1, 30));
    $this->artisan('sepa:finventi-reconcile')->assertSuccessful();

    expect(reconCases())->toBe([]);
});

it('reports a received payment Finventi does not know', function (): void {
    reconReceived($this->account, 983);
    Http::fake([FinventiTestKit::API . '/v3/payments/983' => Http::response(['code' => 'NOT_FOUND', 'message' => 'not found'], 404)]);
    $this->listed = [];

    $this->travelTo(now()->setDate(2026, 12, 14)->setTime(1, 30));
    $this->artisan('sepa:finventi-reconcile')->assertSuccessful();

    expect(reconCases())->toBe(['finventi_recon_missing_there' => 1]);
});

it('reports money Finventi returned to us that we did not book', function (): void {
    $payment = reconSettled($this->ids, $this->user, $this->account, 555, 'r-1');
    $this->listed = [
        reconItem(['endToEndId' => $payment->end_to_end_id]),
        reconItem(['id' => 600, 'type' => 'PAYMENT_RETURN', 'direction' => 'INBOUND', 'parentPaymentId' => 555]),
    ];

    $this->travelTo(now()->setDate(2026, 12, 14)->setTime(1, 30));
    $this->artisan('sepa:finventi-reconcile')->assertSuccessful();
    $this->artisan('sepa:finventi-reconcile')->assertSuccessful();

    expect(reconCases())->toBe(['finventi_recon_return_missing' => 1])
        ->and(SepaException::query()->where('type', 'finventi_recon_return_missing')->value('sepa_payment_id'))->toBe($payment->id);
});
