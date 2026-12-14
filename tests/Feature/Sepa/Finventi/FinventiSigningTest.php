<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Finventi\FinventiSigning;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Support\SepaPaymentPresenter;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;
use Tests\Support\LedgerBalances;

/*
 * Payments that Finventi holds for a second signature (status TO_SIGN). A
 * separate signing client, configured apart from the payment client, signs
 * them when an admin approves each one in our admin or from the command
 * line. Until then the payment is never shown as sent.
 */

beforeEach(function (): void {
    FinventiTestKit::enable();
    config([
        'sepa.finventi.signing_client_id'     => 'api-signing-client',
        'sepa.finventi.signing_client_secret' => 'sign-secret',
    ]);
    Http::preventStrayRequests();
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $this->admin = User::factory()->create(['email' => 'checker@example.test']);
    $this->admin->assignRole('admin');

    // Each client gets its own token, so the test can tell which one signed.
    Http::fake([
        FinventiTestKit::TOKEN_URL                 => fn (Request $request) => FinventiTestKit::token(($request->data()['client_id'] ?? '') === 'api-signing-client' ? 'tok-sign' : 'tok-pay'),
        FinventiTestKit::API . '/v3/payments/sepa' => Http::response(FinventiTestKit::payment(['id' => 555, 'status' => 'TO_SIGN']), 201),
        FinventiTestKit::API . '/v3/payments?*'    => Http::response(['data' => [], 'meta' => ['nextPageToken' => null]]),
    ]);
});

function signingSend(User $user, Account $account): SepaPayment
{
    return app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: 'Hans Muster',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '25.00',
        remittanceInfo: null,
        idempotencyKey: 'sign-1',
    ))->refresh();
}

it('keeps a payment that waits for a signature from being shown as sent', function (): void {
    $payment = signingSend($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Submitted)
        ->and($payment->metadata['awaiting_signature'] ?? null)->toBeTrue()
        ->and(SepaPaymentPresenter::toArray($payment)['status'])->toBe('pending')
        ->and(SepaPaymentPresenter::publicStatus($payment))->toBe('pending')
        ->and(SepaException::query()->where('type', 'finventi_awaiting_signature')->where('sepa_payment_id', $payment->id)->count())->toBe(1)
        ->and(app(FinventiSigning::class)->waiting()->pluck('id')->all())->toBe([$payment->id]);
});

it('signs the payment with the separate signing client when an admin approves it', function (): void {
    $payment = signingSend($this->user, $this->account);
    // The payment itself was created with the payment client, never the signing one.
    Http::assertSent(fn (Request $request): bool => $request->url() === FinventiTestKit::API . '/v3/payments/sepa' && $request->hasHeader('Authorization', 'Bearer tok-pay'));
    Http::fake([FinventiTestKit::API . '/v1/transactions/signatures' => Http::response(['count' => 1, 'failedToSignTransactionIds' => []])]);

    app(FinventiSigning::class)->sign($payment, $this->admin);

    Http::assertSent(fn (Request $request): bool => $request->url() === FinventiTestKit::API . '/v1/transactions/signatures'
        && $request->hasHeader('Authorization', 'Bearer tok-sign')
        && $request->data() === ['transactionIds' => [555]]);

    $payment->refresh();
    expect($payment->metadata['awaiting_signature'] ?? null)->toBeNull()
        ->and($payment->metadata['signed_by'] ?? null)->toBe($this->admin->id)
        ->and(SepaPaymentPresenter::publicStatus($payment))->toBe('submitted')
        ->and(SepaException::query()->where('type', 'finventi_awaiting_signature')->value('status'))->not->toBe(SepaException::OPEN);

    FinventiTestKit::webhook($this, FinventiTestKit::notification(['trx_id' => 555, 'status' => 'Completed', 'end_to_end_id' => $payment->end_to_end_id]))->assertOk();
    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Settled);
});

it('refuses a signature by the customer who made the payment or by someone who is not an admin', function (): void {
    $payment = signingSend($this->user, $this->account);
    $this->user->assignRole('admin');
    $stranger = User::factory()->create();

    expect(fn () => app(FinventiSigning::class)->sign($payment, $this->user))->toThrow(SepaOperatorRefused::class)
        ->and(fn () => app(FinventiSigning::class)->sign($payment, $stranger))->toThrow(SepaOperatorRefused::class);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/v1/transactions/signatures'));
});

it('keeps the payment waiting when Finventi could not sign it', function (): void {
    $payment = signingSend($this->user, $this->account);
    Http::fake([FinventiTestKit::API . '/v1/transactions/signatures' => Http::response(['count' => 0, 'failedToSignTransactionIds' => [555]])]);

    expect(fn () => app(FinventiSigning::class)->sign($payment, $this->admin))->toThrow(SepaOperatorRefused::class);

    expect($payment->refresh()->metadata['awaiting_signature'] ?? null)->toBeTrue();
});

it('lists and signs waiting payments from the command line', function (): void {
    $payment = signingSend($this->user, $this->account);
    Http::fake([FinventiTestKit::API . '/v1/transactions/signatures' => Http::response(['count' => 1, 'failedToSignTransactionIds' => []])]);

    $this->artisan('sepa:finventi-sign')->expectsOutputToContain($payment->uuid)->assertSuccessful();
    $this->artisan('sepa:finventi-sign', ['--payment' => $payment->uuid])->assertFailed();
    $this->artisan('sepa:finventi-sign', ['--payment' => $payment->uuid, '--operator-email' => 'checker@example.test'])->assertSuccessful();

    expect($payment->refresh()->metadata['signed_by'] ?? null)->toBe($this->admin->id);
});

it('points the operator to the Finventi dashboard while our signing is not configured', function (): void {
    config(['sepa.finventi.signing_client_id' => '', 'sepa.finventi.signing_client_secret' => '']);
    $payment = signingSend($this->user, $this->account);

    $case = SepaException::query()->where('type', 'finventi_awaiting_signature')->firstOrFail();
    expect((string) ($case->details['note'] ?? ''))->toContain('Finventi dashboard')
        ->and(SepaPaymentPresenter::publicStatus($payment))->toBe('pending')
        ->and(fn () => app(FinventiSigning::class)->sign($payment, $this->admin))->toThrow(SepaOperatorRefused::class);
});
