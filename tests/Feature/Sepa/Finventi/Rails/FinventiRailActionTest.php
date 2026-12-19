<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Finventi\FinventiIds;
use App\Domain\Sepa\Finventi\FinventiNotice;
use App\Domain\Sepa\Finventi\FinventiStatusSync;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    FinventiTestKit::enable();
    config(['sepa.finventi.swift.enabled' => true, 'sepa.finventi.swift.currencies' => 'EUR,USD']);
    Http::preventStrayRequests();
    $this->operator = User::factory()->create(['email' => 'ops@example.test']);
    $this->operator->assignRole('admin');
    $this->user = User::factory()->create();
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'USD', 0);
    $this->iban = app(IbanAllocator::class)->forAccount($this->account)->value();
});

it('releases a frozen received payment for an admin and credits it once', function (): void {
    $details = FinventiTestKit::payment(['id' => 9601, 'scheme' => 'SWIFT', 'direction' => 'INBOUND', 'status' => 'COMPLETED', 'settlementAmount' => 5000, 'settlementCurrency' => 'USD', 'settlementCurrencyFractionDigits' => 2,
        'debtor'                              => ['name' => 'Sanctioned Person', 'account' => ['iban' => 'DE89370400440532013000']], 'creditor' => ['name' => 'Ona', 'account' => ['iban' => $this->iban]]]);
    Http::fake([FinventiTestKit::TOKEN_URL => FinventiTestKit::token(), FinventiTestKit::API . '/v3/payments/9601' => Http::response($details)]);
    app(FinventiStatusSync::class)->apply(FinventiNotice::fromPayment($details));
    $payment = SepaPayment::query()->where('message_id', FinventiIds::railMessageId('FNVX', 9601))->firstOrFail();
    expect($payment->status)->toBe(SepaPaymentStatus::Frozen);

    $this->artisan('sepa:finventi-rail-action', ['action' => 'release', 'payment' => $payment->uuid, '--note' => 'Another person, cleared by compliance.', '--operator-email' => 'ops@example.test'])->assertSuccessful();
    $this->artisan('sepa:finventi-rail-action', ['action' => 'release', 'payment' => $payment->uuid, '--note' => 'Again.', '--operator-email' => 'ops@example.test'])->assertFailed();

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Credited)
        ->and(Account::query()->where('uuid', $this->account->uuid)->firstOrFail()->getBalance('USD'))->toBe(5000);
});

it('refuses an action from someone who is not an admin, or an unknown action', function (): void {
    $this->artisan('sepa:finventi-rail-action', ['action' => 'release', 'payment' => 'x', '--operator-email' => $this->user->email])->assertFailed();
    $this->artisan('sepa:finventi-rail-action', ['action' => 'explode', 'payment' => 'x', '--operator-email' => 'ops@example.test'])->assertFailed();
});

it('rejects a SWIFT transfer Finventi does not have and refunds it once, for an admin with a note', function (): void {
    config(['sepa.finventi.swift.settlement_iban' => 'LT111000011101001000']);
    LedgerBalances::seed($this->account->uuid, 'EUR', 50000);
    App\Domain\Compliance\Models\KycVerification::create(['user_id' => $this->user->id, 'type' => 'identity', 'status' => 'completed', 'provider' => 'ondato', 'verification_data' => [], 'city' => 'Vilnius', 'country' => 'LT']);
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => fn () => throw new Illuminate\Http\Client\ConnectionException('timed out'),
    ]);
    $payment = app(App\Domain\Sepa\Finventi\Rails\FinventiSwiftPayments::class)->send($this->user, new App\Domain\Sepa\Finventi\Rails\SwiftTransfer($this->account->uuid, 'EUR', '100.00', 'Recipient Ltd', 'GB82WEST12345698765432', null, 'GB', 'London', null, 'k-r'));
    expect($payment->status)->toBe(SepaPaymentStatus::Submitted);
    $balance = fn (): int => Account::query()->where('uuid', $this->account->uuid)->firstOrFail()->getBalance('EUR');
    expect($balance())->toBe(40000);

    $args = ['action' => 'reject', 'payment' => $payment->uuid, '--operator-email' => 'ops@example.test'];
    $this->artisan('sepa:finventi-rail-action', $args)->assertFailed();
    $this->artisan('sepa:finventi-rail-action', $args + ['--note' => 'Not in the Finventi dashboard on 2026-12-14.'])->assertSuccessful();
    $this->artisan('sepa:finventi-rail-action', $args + ['--note' => 'Again.'])->assertFailed();

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($balance())->toBe(50000)
        ->and(App\Domain\Account\Ledger\Models\LedgerPosting::query()->where('reference', "finventi:swift:{$payment->uuid}:refund")->count())->toBe(1);
});

it('refuses to reject a transfer that Finventi has', function (): void {
    config(['sepa.finventi.swift.settlement_iban' => 'LT111000011101001000']);
    LedgerBalances::seed($this->account->uuid, 'EUR', 50000);
    App\Domain\Compliance\Models\KycVerification::create(['user_id' => $this->user->id, 'type' => 'identity', 'status' => 'completed', 'provider' => 'ondato', 'verification_data' => [], 'city' => 'Vilnius', 'country' => 'LT']);
    Http::fake([
        FinventiTestKit::TOKEN_URL                      => FinventiTestKit::token(),
        FinventiTestKit::API . '/v2/transactions/swift' => Http::response(['transactionId' => 9001, 'status' => 'Created']),
    ]);
    $payment = app(App\Domain\Sepa\Finventi\Rails\FinventiSwiftPayments::class)->send($this->user, new App\Domain\Sepa\Finventi\Rails\SwiftTransfer($this->account->uuid, 'EUR', '100.00', 'Recipient Ltd', 'GB82WEST12345698765432', null, 'GB', 'London', null, 'k-s'));

    $this->artisan('sepa:finventi-rail-action', ['action' => 'reject', 'payment' => $payment->uuid, '--note' => 'Checked.', '--operator-email' => 'ops@example.test'])->assertFailed();

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Submitted);
});

it('rejects a collection Finventi does not have', function (): void {
    config(['sepa.finventi.sdd.collections_enabled' => true]);
    $this->travelTo(now()->setDate(2026, 12, 14)->setTime(8, 0));
    LedgerBalances::seed($this->account->uuid, 'EUR', 0);
    Http::fake([
        FinventiTestKit::TOKEN_URL                       => FinventiTestKit::token(),
        FinventiTestKit::API . '/v1/createSepaDDPayment' => fn () => throw new Illuminate\Http\Client\ConnectionException('timed out'),
    ]);
    $payment = app(App\Domain\Sepa\Finventi\Rails\FinventiDirectDebitCollections::class)->collect($this->user, new App\Domain\Sepa\Finventi\Rails\DirectDebitCollection(
        $this->account->uuid,
        'LT30ZZZ123456789',
        'Hans Muster',
        'DE89370400440532013000',
        '10.00',
        'M-1',
        '2026-01-01',
        'RCUR',
        null,
        null,
        'k-c',
    ));

    $this->artisan('sepa:finventi-rail-action', ['action' => 'reject', 'payment' => $payment->uuid, '--note' => 'Not in the Finventi dashboard.', '--operator-email' => 'ops@example.test'])->assertSuccessful();

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and(Account::query()->where('uuid', $this->account->uuid)->firstOrFail()->getBalance('EUR'))->toBe(0);
});

it('only requests a release while four eyes are on, and the approval credits it once', function (): void {
    config(['sepa.four_eyes_required' => true]);
    $checker = User::factory()->create();
    $checker->assignRole('admin');
    $checker->assignRole('compliance_officer');
    $details = FinventiTestKit::payment(['id' => 9602, 'scheme' => 'SWIFT', 'direction' => 'INBOUND', 'status' => 'COMPLETED', 'settlementAmount' => 5000, 'settlementCurrency' => 'USD', 'settlementCurrencyFractionDigits' => 2,
        'debtor'                              => ['name' => 'Sanctioned Person', 'account' => ['iban' => 'DE89370400440532013000']], 'creditor' => ['name' => 'Ona', 'account' => ['iban' => $this->iban]]]);
    Http::fake([FinventiTestKit::TOKEN_URL => FinventiTestKit::token(), FinventiTestKit::API . '/v3/payments/9602' => Http::response($details)]);
    app(FinventiStatusSync::class)->apply(FinventiNotice::fromPayment($details));
    $payment = SepaPayment::query()->where('message_id', FinventiIds::railMessageId('FNVX', 9602))->firstOrFail();

    $this->artisan('sepa:finventi-rail-action', ['action' => 'release', 'payment' => $payment->uuid, '--note' => 'Another person, cleared by compliance.', '--operator-email' => 'ops@example.test'])
        ->expectsOutputToContain('Confirm the request yourself in the admin panel')
        ->assertSuccessful();
    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Frozen);
    expect(fn () => app(App\Domain\Sepa\Finventi\Rails\FinventiReceivedCredits::class)->release($payment, $checker, 'Directly.'))
        ->toThrow(App\Domain\Sepa\Exceptions\SepaOperatorRefused::class, 'second approval');

    app(App\Domain\Sepa\Services\SepaApprovals::class)->confirm(App\Domain\Sepa\Models\SepaApproval::query()->sole(), $this->operator);
    app(App\Domain\Sepa\Services\SepaApprovals::class)->approve(App\Domain\Sepa\Models\SepaApproval::query()->sole(), $checker, 'Agreed.');

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Credited)
        ->and(Account::query()->where('uuid', $this->account->uuid)->firstOrFail()->getBalance('USD'))->toBe(5000);
});
