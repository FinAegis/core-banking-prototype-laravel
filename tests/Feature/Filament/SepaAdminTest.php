<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SimulatorMessage;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Services\SepaRecallService;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Filament\Admin\Resources\SepaExceptionResource\Pages\ListSepaExceptions;
use App\Filament\Admin\Resources\SepaPaymentResource\Pages\ListSepaPayments;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus(true);

    $this->customer = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->customer->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);

    $this->admin = User::factory()->withAdminRole()->createOne();
    $this->actingAs($this->admin);
});

function sepaAdminBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

function sepaAdminSettled(User $user, Account $account): SepaPayment
{
    $payment = app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: 'Hans Muster',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '25.00',
        remittanceInfo: 'Invoice 7',
        idempotencyKey: 'admin-' . Str::random(8),
    ));
    app(SimulatorTransport::class)->runCycle();

    return $payment->refresh();
}

function sepaAdminPending(Account $account): SepaPayment
{
    $payment = SepaPayment::open([
        'uuid'          => (string) Str::uuid(),
        'direction'     => SepaDirection::Outgoing,
        'scheme'        => SepaScheme::Sct,
        'status'        => SepaPaymentStatus::Pending,
        'account_uuid'  => $account->uuid,
        'amount_cents'  => 2500,
        'currency'      => 'EUR',
        'debtor_name'   => 'Ona Onaite',
        'debtor_iban'   => 'LT121000011101001000',
        'creditor_name' => 'Hans Muster',
        'creditor_iban' => 'DE89370400440532013000',
        'end_to_end_id' => 'E2E' . Str::random(10),
        'message_id'    => 'FAE' . Str::random(10),
        'uetr'          => (string) Str::uuid(),
    ]);
    app(LedgerPostingService::class)->post(new PostingRequest(
        reference: "sepa:out:{$payment->uuid}",
        kind: 'withdrawal',
        legs: [new PostingLeg($account->uuid, 'EUR', -2500, 'withdrawal', 'SEPA transfer')],
    ));

    return $payment;
}

function sepaAdminRecalls(): int
{
    return SimulatorMessage::query()->where('direction', SimulatorMessage::TO_SYSTEM)->where('message_type', 'camt.056')->count();
}

it('lists payments and shows the event stream of one', function (): void {
    $payment = sepaAdminSettled($this->customer, $this->account);

    $this->get('/admin/sepa-payments')->assertOk()->assertSee('Hans Muster')->assertSee('DE89370400440532013000');

    $this->get("/admin/sepa-payments/{$payment->getKey()}")
        ->assertOk()
        ->assertSeeInOrder(['pending', 'submitted', 'settled'])
        ->assertDontSee('<Document', false);
});

it('recalls a settled payment', function (): void {
    $payment = sepaAdminSettled($this->customer, $this->account);

    Livewire::test(ListSepaPayments::class)
        ->callTableAction('recall', $payment, data: ['reason' => 'DUPL'])
        ->assertHasNoTableActionErrors();

    expect(sepaAdminRecalls())->toBe(1)
        ->and($payment->refresh()->metadata['recall']['reason'] ?? null)->toBe('DUPL');
});

it('shows a notification and changes nothing when the payment was already recalled', function (): void {
    $payment = sepaAdminSettled($this->customer, $this->account);
    Livewire::test(ListSepaPayments::class)->callTableAction('recall', $payment, data: ['reason' => 'DUPL']);

    Livewire::test(ListSepaPayments::class)
        ->callTableAction('recall', $payment, data: ['reason' => 'TECH'])
        ->assertNotified('This payment was already recalled.');

    expect(sepaAdminRecalls())->toBe(1)
        ->and($payment->refresh()->metadata['recall']['reason'] ?? null)->toBe('DUPL');
});

it('decides a stuck pending payment and refunds it', function (): void {
    $payment = sepaAdminPending($this->account);
    $this->travel(16)->minutes();
    expect(sepaAdminBalance($this->account))->toBe(7500);

    Livewire::test(ListSepaPayments::class)
        ->callTableAction('decide', $payment, data: ['outcome' => 'rejected', 'note' => 'The system never received it.'])
        ->assertHasNoTableActionErrors();

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Rejected)
        ->and(sepaAdminBalance($this->account))->toBe(10000)
        ->and(LedgerPosting::query()->where('reference', "sepa:out:{$payment->uuid}:refund")->count())->toBe(1);
});

it('lists open cases and hides one after it is resolved', function (): void {
    $payment = sepaAdminPending($this->account);
    $case = app(SepaExceptionQueue::class)->open('stuck_pending', $payment, ['debited_at' => now()->toIso8601String()]);

    $this->get('/admin/sepa-exceptions')->assertOk()->assertSee('stuck_pending');

    Livewire::test(ListSepaExceptions::class)
        ->assertCanSeeTableRecords([$case])
        ->callTableAction('resolve', $case, data: ['note' => 'Checked with the system.'])
        ->assertHasNoTableActionErrors()
        ->assertCanNotSeeTableRecords([$case]);

    expect($case->refresh()->status)->toBe('resolved');
});

it('accepts a recall from another bank and sends the money back', function (): void {
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming(
        'Petras Petraitis',
        Iban::fromString('DE89370400440532013000'),
        app(IbanAllocator::class)->forAccount($this->account),
        '40.00',
        'Rent',
    );
    app(SimulatorTransport::class)->runCycle();
    $incoming = SepaPayment::query()->where('end_to_end_id', $endToEndId)->firstOrFail();
    app(SimulatorTransport::class)->recallIncoming($incoming);
    app(SimulatorTransport::class)->runCycle();
    $case = SepaException::query()->where('type', 'recall_received')->firstOrFail();
    expect(sepaAdminBalance($this->account))->toBe(14000);

    Livewire::test(ListSepaExceptions::class)
        ->callTableAction('answerRecall', $case, data: ['decision' => 'accept'])
        ->assertHasNoTableActionErrors();

    expect($case->refresh()->status)->toBe('resolved')
        ->and($incoming->refresh()->status)->toBe(SepaPaymentStatus::Returned)
        ->and(sepaAdminBalance($this->account))->toBe(10000);
});

it('answers 403 while SEPA is off', function (): void {
    config(['sepa.enabled' => false]);

    $this->get('/admin/sepa-payments')->assertForbidden();
    $this->get('/admin/sepa-exceptions')->assertForbidden();
});

it('sends a non-admin away from the admin panel', function (): void {
    $this->actingAs($this->customer);

    $this->get('/admin/sepa-payments')->assertRedirect('/dashboard');
});

it('shows the stored message of a case escaped in its own folded block', function (): void {
    $payment = sepaAdminSettled($this->customer, $this->account);
    $case = app(SepaExceptionQueue::class)->open('answer_not_sent', $payment, [
        'xml'  => '<Document><Nm>A & B <script>alert(1)</script></Nm></Document>',
        'note' => 'The answer was not sent.',
    ]);

    Livewire::test(ListSepaExceptions::class)
        ->mountTableAction('details', $case)
        ->assertSeeHtml('<details')
        ->assertSeeHtml('&lt;Document&gt;&lt;Nm&gt;A &amp; B &lt;script&gt;alert(1)&lt;/script&gt;&lt;/Nm&gt;&lt;/Document&gt;')
        ->assertSeeHtml('&quot;note&quot;: &quot;The answer was not sent.&quot;')
        ->assertDontSeeHtml('&quot;xml&quot;')
        ->assertDontSeeHtml('<script>alert(1)</script>');
});

it('offers the same recall refusal reasons as the command and the service, NOOR included', function (): void {
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming(
        'Petras Petraitis',
        Iban::fromString('DE89370400440532013000'),
        app(IbanAllocator::class)->forAccount($this->account),
        '40.00',
        'Rent',
    );
    app(SimulatorTransport::class)->runCycle();
    $incoming = SepaPayment::query()->where('end_to_end_id', $endToEndId)->firstOrFail();
    app(SimulatorTransport::class)->recallIncoming($incoming);
    app(SimulatorTransport::class)->runCycle();
    $case = SepaException::query()->where('type', 'recall_received')->firstOrFail();

    Livewire::test(ListSepaExceptions::class)
        ->mountTableAction('answerRecall', $case)
        ->assertFormFieldExists('reason', 'mountedTableActionForm', fn (Select $field): bool => array_keys($field->getOptions()) === SepaRecallService::refusalReasonCodes());

    Livewire::test(ListSepaExceptions::class)
        ->callTableAction('answerRecall', $case, data: ['decision' => 'refuse', 'reason' => 'NOOR'])
        ->assertHasNoTableActionErrors();

    expect($case->refresh()->status)->toBe('resolved')
        // Refused: the money stays with the customer.
        ->and($incoming->refresh()->status)->toBe(SepaPaymentStatus::Credited)
        ->and(sepaAdminBalance($this->account))->toBe(14000);
});
