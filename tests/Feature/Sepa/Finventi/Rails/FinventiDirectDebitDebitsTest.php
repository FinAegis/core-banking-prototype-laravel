<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Finventi\FinventiIds;
use App\Domain\Sepa\Finventi\FinventiNotice;
use App\Domain\Sepa\Finventi\FinventiStatusSync;
use App\Domain\Sepa\Finventi\Rails\FinventiDirectDebitDebits;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    FinventiTestKit::enable();
    config(['sepa.finventi.sdd.debits_enabled' => true]);
    Http::preventStrayRequests();
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $this->iban = app(IbanAllocator::class)->forAccount($this->account)->value();
});

/**
 * A collection another bank makes against our customer's account. The money
 * leaves us, so Finventi calls it OUTBOUND.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function debitDetails(string $iban, array $overrides = []): array
{
    return FinventiTestKit::payment(array_replace([
        'id'               => 8001,
        'scheme'           => 'SEPA_DD',
        'direction'        => 'OUTBOUND',
        'status'           => 'ACCEPTED',
        'instructedAmount' => 2500,
        'settlementAmount' => 2500,
        'endToEndId'       => 'UTILITY-2026-12',
        'settlementDate'   => '2026-12-16',
        'debtor'           => ['name' => 'Ona Onaite', 'account' => ['iban' => $iban], 'agent' => ['bic' => 'FINALT21XXX']],
        'creditor'         => ['name' => 'Power Company', 'account' => ['iban' => 'DE89370400440532013000'], 'agent' => ['bic' => 'COBADEFFXXX']],
        'directDebit'      => ['mandateId' => 'POWER-77', 'sequenceType' => 'RCUR', 'signatureDate' => '2025-03-01'],
    ], $overrides));
}

function debitNotice(int $id, string $status, string $type = 'Payment', string $direction = 'OUTBOUND'): FinventiNotice
{
    return FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => $id, 'type' => $type, 'direction' => $direction, 'status' => $status, 'method' => 'SDD', 'end_to_end_id' => 'UTILITY-2026-12']));
}

function debitBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

function debitRow(): SepaPayment
{
    return SepaPayment::query()->where('message_id', FinventiIds::railMessageId('FNVD', 8001))->firstOrFail();
}

it('records a collection against our customer and debits it once when it settles', function (): void {
    $details = debitDetails($this->iban);
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/8001' => Http::sequence()->push($details)->push(array_replace($details, ['status' => 'COMPLETED']))->push(array_replace($details, ['status' => 'COMPLETED'])),
    ]);
    $sync = app(FinventiStatusSync::class);

    $sync->apply(debitNotice(8001, 'Accepted'));
    $row = debitRow();
    expect($row->scheme)->toBe(SepaScheme::SddCore)
        ->and($row->status)->toBe(SepaPaymentStatus::Submitted)
        ->and($row->account_uuid)->toBe($this->account->uuid)
        ->and($row->creditor_name)->toBe('Power Company')
        ->and($row->metadata['direct_debit']['role'])->toBe('debtor')
        ->and($row->metadata['direct_debit']['mandate_id'])->toBe('POWER-77')
        ->and(debitBalance($this->account))->toBe(10000);

    $sync->apply(debitNotice(8001, 'Completed'));
    $sync->apply(debitNotice(8001, 'Completed'));

    expect(debitRow()->status)->toBe(SepaPaymentStatus::Settled)
        ->and(debitBalance($this->account))->toBe(7500)
        ->and(LedgerPosting::query()->where('reference', "finventi:sdd:{$row->uuid}")->count())->toBe(1);
});

it('refuses a collection for an IBAN we do not have before it settles', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                          => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/8001'          => Http::response(debitDetails('LT601234500000099999')),
        FinventiTestKit::API . '/v3/payments/cancellations' => Http::response(['results' => [['paymentId' => 8001, 'status' => 'ACCEPTED']]]),
    ]);

    app(FinventiStatusSync::class)->apply(debitNotice(8001, 'Accepted'));

    expect(debitRow()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and(debitRow()->reason_code)->toBe('AC01');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v3/payments/cancellations')
        && $request['reason'] === 'AC01' && $request['paymentIds'] === [8001]);
});

it('refuses a collection from a creditor on the sanctions list and opens a case', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                          => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/8001'          => Http::response(debitDetails($this->iban, ['creditor' => ['name' => 'Blocked Company Ltd', 'account' => ['iban' => 'DE89370400440532013000']]])),
        FinventiTestKit::API . '/v3/payments/cancellations' => Http::response(['results' => [['paymentId' => 8001, 'status' => 'ACCEPTED']]]),
    ]);

    app(FinventiStatusSync::class)->apply(debitNotice(8001, 'Accepted'));

    expect(debitRow()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and(debitRow()->reason_code)->toBe('AG01')
        ->and(SepaException::query()->where('type', 'screening_hit')->count())->toBe(1);
});

it('sends a settled collection back with AM04 when the account has not enough money', function (): void {
    LedgerBalances::seed($this->account->uuid, 'EUR', 1000);
    $details = debitDetails($this->iban, ['status' => 'COMPLETED']);
    Http::fake([
        FinventiTestKit::TOKEN_URL                         => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/8001'         => Http::response($details),
        FinventiTestKit::API . '/v3/payments/8001/returns' => Http::response(debitDetails($this->iban, ['id' => 8002, 'type' => 'PAYMENT_RETURN', 'direction' => 'INBOUND', 'status' => 'CREATED', 'parentPaymentId' => 8001]), 201),
        FinventiTestKit::API . '/v3/payments/8002'         => Http::response(debitDetails($this->iban, ['id' => 8002, 'type' => 'PAYMENT_RETURN', 'direction' => 'INBOUND', 'status' => 'COMPLETED', 'parentPaymentId' => 8001, 'originReasonCode' => 'AM04'])),
    ]);
    $sync = app(FinventiStatusSync::class);

    $sync->apply(debitNotice(8001, 'Completed'));

    expect(debitRow()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and(debitRow()->reason_code)->toBe('AM04')
        ->and(debitBalance($this->account))->toBe(1000);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v3/payments/8001/returns')
        && $request['reason'] === 'AM04' && ($request->header('Idempotency-Key')[0] ?? '') !== '');

    // The return completing brings back money that was never taken from
    // the customer, so it books nothing.
    $sync->apply(debitNotice(8002, 'Completed', 'Payment return', 'INBOUND'));

    expect(debitBalance($this->account))->toBe(1000)
        ->and(LedgerPosting::query()->where('reference', 'like', 'finventi:sdd:%')->count())->toBe(0)
        ->and(debitRow()->status)->toBe(SepaPaymentStatus::Rejected);
});

it('keeps the collection open and opens a case when the return cannot be sent', function (): void {
    LedgerBalances::seed($this->account->uuid, 'EUR', 1000);
    Http::fake([
        FinventiTestKit::TOKEN_URL                         => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/8001'         => Http::response(debitDetails($this->iban, ['status' => 'COMPLETED'])),
        FinventiTestKit::API . '/v3/payments/8001/returns' => Http::response(['code' => 'INTERNAL'], 503),
    ]);

    app(FinventiStatusSync::class)->apply(debitNotice(8001, 'Completed'));

    expect(debitRow()->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(SepaException::query()->where('type', 'finventi_debit_unbooked')->count())->toBe(1);
});

it('refunds a settled collection at the customer\'s request and credits the money when it comes back', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole('admin');
    $details = debitDetails($this->iban, ['status' => 'COMPLETED']);
    Http::fake([
        FinventiTestKit::TOKEN_URL                         => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/8001'         => Http::response($details),
        FinventiTestKit::API . '/v3/payments/8001/returns' => Http::response(debitDetails($this->iban, ['id' => 8002, 'type' => 'PAYMENT_RETURN', 'direction' => 'INBOUND', 'status' => 'CREATED', 'parentPaymentId' => 8001]), 201),
        FinventiTestKit::API . '/v3/payments/8002'         => Http::response(debitDetails($this->iban, ['id' => 8002, 'type' => 'PAYMENT_RETURN', 'direction' => 'INBOUND', 'status' => 'COMPLETED', 'parentPaymentId' => 8001, 'originReasonCode' => 'MD06'])),
    ]);
    $sync = app(FinventiStatusSync::class);
    $sync->apply(debitNotice(8001, 'Completed'));
    expect(debitBalance($this->account))->toBe(7500);

    app(FinventiDirectDebitDebits::class)->refund(debitRow(), 'MD06', $operator);
    expect(debitRow()->metadata['refund']['state'])->toBe('sent')
        ->and(debitBalance($this->account))->toBe(7500);

    $return = debitNotice(8002, 'Completed', 'Payment return', 'INBOUND');
    $sync->apply($return);
    $sync->apply($return);

    expect(debitRow()->status)->toBe(SepaPaymentStatus::Returned)
        ->and(debitRow()->reason_code)->toBe('MD06')
        ->and(debitBalance($this->account))->toBe(10000);
});

it('refuses a refund with a reason the scheme does not allow', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole('admin');
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/8001' => Http::response(debitDetails($this->iban, ['status' => 'COMPLETED'])),
    ]);
    app(FinventiStatusSync::class)->apply(debitNotice(8001, 'Completed'));

    expect(fn () => app(FinventiDirectDebitDebits::class)->refund(debitRow(), 'AM04', $operator))->toThrow(SepaPaymentRefused::class);
});

it('records a collection against our customer while the switch is off, books nothing and opens a case', function (): void {
    config(['sepa.finventi.sdd.debits_enabled' => false]);
    $details = debitDetails($this->iban);
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/8001' => Http::sequence()->push($details)->push(array_replace($details, ['status' => 'COMPLETED'])),
    ]);
    $sync = app(FinventiStatusSync::class);

    $sync->apply(debitNotice(8001, 'Accepted'));
    $sync->apply(debitNotice(8001, 'Completed'));

    expect(debitRow()->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(debitBalance($this->account))->toBe(10000)
        ->and(SepaException::query()->where('type', 'finventi_debit_unhandled')->where('sepa_payment_id', debitRow()->id)->count())->toBe(1);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'cancellations') || str_contains($request->url(), '/returns'));
});

it('asks for a refund again with a new key after the clearing refused the first, and credits it once', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole('admin');
    $return = fn (int $id, string $status): array => debitDetails($this->iban, ['id' => $id, 'type' => 'PAYMENT_RETURN', 'direction' => 'INBOUND', 'status' => $status, 'parentPaymentId' => 8001, 'originReasonCode' => 'MD06']);
    Http::fake([
        FinventiTestKit::TOKEN_URL                         => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/8001/returns' => Http::sequence()->push($return(8002, 'CREATED'), 201)->push($return(8003, 'CREATED'), 201),
        FinventiTestKit::API . '/v3/payments/8001'         => Http::response(debitDetails($this->iban, ['status' => 'COMPLETED'])),
        FinventiTestKit::API . '/v3/payments/8002'         => Http::response($return(8002, 'REJECTED')),
        FinventiTestKit::API . '/v3/payments/8003'         => Http::response($return(8003, 'COMPLETED')),
    ]);
    $sync = app(FinventiStatusSync::class);
    $sync->apply(debitNotice(8001, 'Completed'));

    app(FinventiDirectDebitDebits::class)->refund(debitRow(), 'MD06', $operator);
    $sync->apply(debitNotice(8002, 'Rejected', 'Payment return', 'INBOUND'));
    expect(debitRow()->metadata['refund']['state'])->toBe('refused');

    app(FinventiDirectDebitDebits::class)->refund(debitRow(), 'MD06', $operator);
    $sync->apply(debitNotice(8003, 'Completed', 'Payment return', 'INBOUND'));
    $sync->apply(debitNotice(8003, 'Completed', 'Payment return', 'INBOUND'));

    $keys = collect(Http::recorded())
        ->filter(fn (array $pair): bool => str_ends_with($pair[0]->url(), '/v3/payments/8001/returns'))
        ->map(fn (array $pair): string => $pair[0]->header('Idempotency-Key')[0] ?? '')
        ->values();
    expect($keys)->toHaveCount(2)
        ->and($keys[0])->not->toBe($keys[1])
        ->and(debitRow()->metadata['refund']['attempt'])->toBe(2)
        ->and(debitRow()->status)->toBe(SepaPaymentStatus::Returned)
        ->and(debitBalance($this->account))->toBe(10000);
});
