<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create();
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    $this->actingAs($this->user);
});

/**
 * @param array<string, mixed> $overrides
 */
function walletSepaPayment(User $user, Account $account, array $overrides = []): SepaPayment
{
    return SepaPayment::open(array_merge([
        'uuid'            => (string) Str::uuid(),
        'direction'       => SepaDirection::Outgoing,
        'scheme'          => SepaScheme::Sct,
        'status'          => SepaPaymentStatus::Pending,
        'account_uuid'    => $account->uuid,
        'user_id'         => $user->id,
        'amount_cents'    => 1250,
        'currency'        => 'EUR',
        'debtor_name'     => 'Payer',
        'debtor_iban'     => 'LT601234500000000001',
        'creditor_name'   => 'Hans Muster',
        'creditor_iban'   => 'DE89370400440532013000',
        'end_to_end_id'   => 'E2E' . strtoupper(bin2hex(random_bytes(8))),
        'message_id'      => 'FAE' . bin2hex(random_bytes(8)),
        'uetr'            => (string) Str::uuid(),
        'idempotency_key' => (string) Str::uuid(),
    ], $overrides));
}

it('answers 404 on the overview while SEPA is off', function (): void {
    config(['sepa.enabled' => false]);

    $this->get('/wallet/sepa')->assertNotFound();
});

it('shows the account IBAN, the BIC and the euro balance', function (): void {
    $iban = app(IbanAllocator::class)->forAccount($this->account)->value();

    $this->get('/wallet/sepa')
        ->assertOk()
        ->assertSee($iban)
        ->assertSee('FINALT21XXX')
        ->assertSee('0.00 EUR')
        ->assertSee('The first payment has to come in from another bank.');
});

it('lists the user\'s payments and not another user\'s', function (): void {
    walletSepaPayment($this->user, $this->account, ['creditor_name' => 'Mine Receiver']);
    $other = User::factory()->create();
    $otherAccount = Account::factory()->create(['user_uuid' => $other->uuid]);
    walletSepaPayment($other, $otherAccount, ['creditor_name' => 'Someone Else']);

    $this->get('/wallet/sepa')
        ->assertOk()
        ->assertSee('Mine Receiver')
        ->assertSee('Waiting to be sent')
        ->assertDontSee('Someone Else');
});

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function walletSendForm(array $overrides = []): array
{
    return array_merge([
        'creditor_name'   => 'Hans Muster',
        'creditor_iban'   => 'DE89370400440532013000',
        'creditor_bic'    => '',
        'amount'          => '12.50',
        'remittance_info' => 'Invoice 7',
        'scheme'          => 'sct',
        'idempotency_key' => (string) Str::uuid(),
    ], $overrides);
}

it('gives the send form a fresh idempotency key each time', function (): void {
    $first = $this->get('/wallet/sepa/send')->assertOk()->getContent();
    $second = $this->get('/wallet/sepa/send')->assertOk()->getContent();

    preg_match('/name="idempotency_key" value="([0-9a-f-]{36})"/', (string) $first, $a);
    preg_match('/name="idempotency_key" value="([0-9a-f-]{36})"/', (string) $second, $b);
    $firstKey = $a[1] ?? null;
    expect($firstKey)->not->toBeNull()
        ->and($firstKey)->not->toBe($b[1] ?? null);
});

it('shows the result of the payee name check', function (string $name, string $text): void {
    $this->post('/wallet/sepa/check', walletSendForm(['creditor_name' => $name]))
        ->assertRedirect('/wallet/sepa/send');

    $this->get('/wallet/sepa/send')->assertOk()->assertSee($text, false);
})->with([
    'match'        => ['Hans Muster', 'The name matches the account holder.'],
    'close match'  => ['VOP CLOSE Hans', "The name is close to the account holder's name, Hans Muster."],
    'no match'     => ['VOP NO MATCH', 'The name does not match the account holder.'],
    'not possible' => ['VOP UNAVAILABLE', 'The name could not be checked.'],
]);

it('sends a payment whose name matches and opens its page', function (): void {
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);

    $response = $this->post('/wallet/sepa/send', walletSendForm());

    $payment = SepaPayment::query()->where('user_id', $this->user->id)->sole();
    $response->assertRedirect("/wallet/sepa/payments/{$payment->uuid}");
    expect($payment->amount_cents)->toBe(1250)
        ->and($payment->scheme)->toBe(SepaScheme::Sct)
        ->and(Account::query()->where('uuid', $this->account->uuid)->firstOrFail()->getBalance('EUR'))->toBe(8750);
});

it('needs confirmation when the name does not match', function (): void {
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);

    $this->post('/wallet/sepa/send', walletSendForm(['creditor_name' => 'VOP NO MATCH']))
        ->assertRedirect('/wallet/sepa/send')
        ->assertSessionHas('sepa_error', config('error_codes.ERR_SEPA_009.description'));
    expect(SepaPayment::query()->count())->toBe(0);

    $this->post('/wallet/sepa/send', walletSendForm(['creditor_name' => 'VOP NO MATCH', 'payee_check_accepted' => '1']))
        ->assertRedirect();
    expect(SepaPayment::query()->count())->toBe(1);
});

it('makes one payment from a double submit', function (): void {
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $form = walletSendForm();

    $this->post('/wallet/sepa/send', $form);
    $this->post('/wallet/sepa/send', $form);

    expect(SepaPayment::query()->count())->toBe(1)
        ->and(Account::query()->where('uuid', $this->account->uuid)->firstOrFail()->getBalance('EUR'))->toBe(8750);
});

it('shows why a payment was refused', function (array $form, string $code, bool $seed): void {
    if ($seed) {
        LedgerBalances::seed($this->account->uuid, 'EUR', 1000);
    }

    $this->post('/wallet/sepa/send', walletSendForm($form))
        ->assertRedirect('/wallet/sepa/send')
        ->assertSessionHas('sepa_error', config("error_codes.{$code}.description"));
})->with([
    'bad IBAN'    => [['creditor_iban' => 'DE00370400440532013000'], 'ERR_SEPA_001', true],
    'too much'    => [['amount' => '50.00'], 'ERR_SEPA_003', true],
    'no euro yet' => [[], 'ERR_SEPA_004', false],
]);

it('sends an instant payment', function (): void {
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);

    $this->post('/wallet/sepa/send', walletSendForm(['scheme' => 'sct_inst']))->assertRedirect();

    expect(SepaPayment::query()->sole()->scheme)->toBe(SepaScheme::SctInst);
});

it('answers 404 for another user\'s payment', function (): void {
    $other = User::factory()->create();
    $otherAccount = Account::factory()->create(['user_uuid' => $other->uuid]);
    $payment = walletSepaPayment($other, $otherAccount);

    $this->get("/wallet/sepa/payments/{$payment->uuid}")->assertNotFound();
});

it('shows a payment with its history in order', function (): void {
    $payment = walletSepaPayment($this->user, $this->account);
    $payment->moveTo(SepaPaymentStatus::Submitted);
    $payment->moveTo(SepaPaymentStatus::Settled, ['settled_at' => now()]);

    $this->get("/wallet/sepa/payments/{$payment->uuid}")
        ->assertOk()
        ->assertSee('Hans Muster')
        ->assertSee('12.50 EUR')
        ->assertSeeInOrder(['Waiting to be sent', 'Sent, waiting for the answer', 'Done'])
        ->assertDontSee('http-equiv="refresh"', false);
});

it('shows an unknown instant payment as waiting, never as failed', function (): void {
    $payment = walletSepaPayment($this->user, $this->account, ['scheme' => SepaScheme::SctInst]);
    $payment->moveTo(SepaPaymentStatus::Submitted);
    $payment->moveTo(SepaPaymentStatus::Unknown);

    $this->get("/wallet/sepa/payments/{$payment->uuid}")
        ->assertOk()
        ->assertSee('Waiting for the answer')
        ->assertDontSee('failed')
        ->assertDontSee('Failed')
        ->assertSee('http-equiv="refresh"', false);
});

it('pays the visitor from the simulated other bank at once for an instant payment', function (): void {
    $this->post('/wallet/sepa/other-bank', [
        'debtor_name'     => 'Petras Petraitis',
        'amount'          => '40.00',
        'remittance_info' => 'Gift',
        'scheme'          => 'sct_inst',
        'creditor_iban'   => 'LT000000000000000000',
    ])->assertRedirect('/wallet/sepa');

    $payment = SepaPayment::query()->sole();
    expect($payment->account_uuid)->toBe($this->account->uuid)
        ->and($payment->status)->toBe(SepaPaymentStatus::Credited)
        ->and(Account::query()->where('uuid', $this->account->uuid)->firstOrFail()->getBalance('EUR'))->toBe(4000);
});

it('pays an ordinary transfer in after a simulator cycle', function (): void {
    $this->post('/wallet/sepa/other-bank', ['debtor_name' => 'Petras Petraitis', 'amount' => '15.00', 'scheme' => 'sct'])
        ->assertRedirect('/wallet/sepa');
    expect(SepaPayment::query()->count())->toBe(0);

    app(App\Domain\Sepa\Transport\SimulatorTransport::class)->runCycle();

    expect(SepaPayment::query()->sole()->status)->toBe(SepaPaymentStatus::Credited);
});

it('freezes a pay-in from a name on the simulated sanctions list', function (): void {
    $this->post('/wallet/sepa/other-bank', ['debtor_name' => 'SANCTIONED PERSON', 'amount' => '15.00', 'scheme' => 'sct'])
        ->assertRedirect('/wallet/sepa');
    app(App\Domain\Sepa\Transport\SimulatorTransport::class)->runCycle();

    expect(SepaPayment::query()->sole()->status)->toBe(SepaPaymentStatus::Frozen)
        ->and(Account::query()->where('uuid', $this->account->uuid)->firstOrFail()->getBalance('EUR'))->toBe(0);
    $this->get('/wallet/sepa')->assertSee('Held for a compliance check');
    $this->get('/wallet/sepa/payments/' . SepaPayment::query()->sole()->uuid)
        ->assertSee('We received this payment and are holding it for a compliance check.')
        ->assertSee('It is not on your balance yet.')
        ->assertDontSee('http-equiv="refresh"', false);
});

it('refuses a pay-in above the demo limit', function (): void {
    $this->post('/wallet/sepa/other-bank', ['debtor_name' => 'Petras Petraitis', 'amount' => '1000.01', 'scheme' => 'sct_inst'])
        ->assertSessionHasErrors('amount');

    expect(SepaPayment::query()->count())->toBe(0);
});

it('limits pay-ins per minute and per day', function (): void {
    config(['cache.default' => 'array']);
    $body = ['debtor_name' => 'Petras Petraitis', 'amount' => '1.00', 'scheme' => 'sct'];

    for ($i = 0; $i < 5; $i++) {
        $this->post('/wallet/sepa/other-bank', $body)->assertSessionHasNoErrors();
    }
    $this->post('/wallet/sepa/other-bank', $body)->assertSessionHas('sepa_error');

    $this->travel(2)->minutes();
    for ($i = 0; $i < 15; $i++) {
        $this->post('/wallet/sepa/other-bank', $body)->assertSessionHasNoErrors();
        if ($i % 4 === 3) {
            $this->travel(2)->minutes();
        }
    }
    $this->travel(2)->minutes();
    $this->post('/wallet/sepa/other-bank', $body)->assertSessionHas('sepa_error');
});

it('has no other bank unless the transport is the simulator', function (): void {
    config(['sepa.transport' => 'centrolink']);

    $this->get('/wallet/sepa/other-bank')->assertNotFound();
    $this->post('/wallet/sepa/other-bank', ['debtor_name' => 'X', 'amount' => '1.00', 'scheme' => 'sct'])->assertNotFound();
});

it('shows the IBAN on the bank deposit page while SEPA is on, and not while off', function (): void {
    $iban = app(IbanAllocator::class)->forAccount($this->account)->value();

    $this->get('/wallet/deposit/bank')->assertOk()->assertSee($iban)->assertSee(route('wallet.sepa.index'));

    config(['sepa.enabled' => false]);
    $this->get('/wallet/deposit/bank')->assertOk()->assertDontSee($iban)->assertDontSee('/wallet/sepa');
});

it('links the bank withdrawal page to the SEPA send page while SEPA is on', function (): void {
    $this->get('/wallet/withdraw/bank')->assertOk()->assertSee(route('wallet.sepa.create'));

    config(['sepa.enabled' => false]);
    $this->get('/wallet/withdraw/bank')->assertOk()->assertDontSee('/wallet/sepa');
});

it('sends euro withdrawals to the SEPA page while SEPA is on', function (): void {
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $form = [
        'amount'              => '19.99',
        'currency'            => 'EUR',
        'bank_name'           => 'Example Bank',
        'account_number'      => '12345678',
        'account_holder_name' => 'Ada Lovelace',
    ];

    $this->post('/wallet/withdraw/bank', $form)
        ->assertRedirect(route('wallet.sepa.create'))
        ->assertSessionHas('sepa_error', 'To send euro, please use this SEPA payment form.');

    expect(Account::query()->where('uuid', $this->account->uuid)->firstOrFail()->getBalance('EUR'))->toBe(10000);
});

it('explains a rejection in words instead of a code', function (): void {
    $payment = walletSepaPayment($this->user, $this->account);
    $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => 'RR04', 'rejected_at' => now()]);

    $this->get("/wallet/sepa/payments/{$payment->uuid}")
        ->assertOk()
        ->assertSee('The payment was stopped by the sanctions check.')
        ->assertDontSee('RR04');
});

it('offers SEPA payments on the wallet page only while SEPA is on', function (): void {
    $this->get('/wallet')->assertOk()->assertSee(route('wallet.sepa.index'));

    config(['sepa.enabled' => false]);
    $this->get('/wallet')->assertOk()->assertDontSee('/wallet/sepa');
});

it('does not let a confirmation for one checked payee cover another IBAN', function (): void {
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);

    $this->post('/wallet/sepa/check', walletSendForm(['creditor_name' => 'VOP NO MATCH']))
        ->assertSessionHas('payee_check');

    $this->post('/wallet/sepa/send', walletSendForm([
        'creditor_name'        => 'VOP NO MATCH',
        'creditor_iban'        => 'FR1420041010050500013M02606',
        'payee_check_accepted' => '1',
    ]))->assertRedirect('/wallet/sepa/send')
        ->assertSessionHas('sepa_error', config('error_codes.ERR_SEPA_009.description'));

    expect(SepaPayment::query()->count())->toBe(0);
});

it('sends a visitor without an account to the wallet page', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get('/wallet/sepa')->assertRedirect('/wallet');
    $this->get('/wallet/sepa/send')->assertRedirect('/wallet');
});

it('refuses to reuse a used form for a different payment', function (): void {
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $form = walletSendForm();
    $this->post('/wallet/sepa/send', $form);

    $this->post('/wallet/sepa/send', array_merge($form, ['amount' => '20.00']))
        ->assertRedirect('/wallet/sepa/send')
        ->assertSessionHas('sepa_error', 'This form was already used for another payment. Please check the details and send again.');

    expect(SepaPayment::query()->count())->toBe(1);
});

it('keeps the send form out of the browser cache', function (): void {
    expect((string) $this->get('/wallet/sepa/send')->headers->get('Cache-Control'))->toContain('no-store');
});

it('keeps the send and name check limits of the wallet page apart from each other and from other limits', function (): void {
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    app(IbanAllocator::class)->forAccount($this->account);
    // A plain throttle elsewhere in the app counts each user under one key.
    for ($i = 0; $i < 30; $i++) {
        RateLimiter::hit(sha1((string) $this->user->getAuthIdentifier()), 60);
    }

    expect($this->post('/wallet/sepa/check', walletSendForm())->status())->not->toBe(429)
        ->and($this->post('/wallet/sepa/send', walletSendForm(['payee_check_accepted' => '1']))->status())->not->toBe(429);
});
