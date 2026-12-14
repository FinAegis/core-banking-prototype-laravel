<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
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
    $payment = SepaPayment::query()->where('message_id', 'FNVX9601')->firstOrFail();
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
