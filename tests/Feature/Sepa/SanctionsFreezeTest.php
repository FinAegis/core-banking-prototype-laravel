<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\ValueObjects\Camt029;
use App\Domain\Sepa\Contracts\SepaScreening;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaReconciliation;
use App\Domain\Sepa\Models\SimulatorMessage;
use App\Domain\Sepa\Screening\ScreeningGate;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Domain\Sepa\Services\SepaInboundHandler;
use App\Domain\Sepa\Services\SepaOperatorActions;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Tests\Support\LedgerBalances;

/*
 * EU sanctions rules: money from a listed person is frozen, not sent back.
 * We accept the payment from the system (it reaches our position), keep it
 * off the customer's balance, and only a compliance decision releases it.
 */

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
});

function sepaFrozenIncoming(Account $account): SepaPayment
{
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming(
        'SANCTIONED PERSON',
        Iban::fromString('DE89370400440532013000'),
        app(IbanAllocator::class)->forAccount($account),
        '40.00',
        'Rent',
    );
    app(SimulatorTransport::class)->runCycle();

    return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('end_to_end_id', $endToEndId)->firstOrFail();
}

/**
 * An account of a customer on the simulated list. Instant payments are not
 * screened by sender (Regulation (EU) No 260/2012, Article 5d(2)), so an
 * instant hit comes from our own listed customer.
 */
function sepaListedAccount(): Account
{
    $user = User::factory()->create(['name' => 'Sanctioned Person']);
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    LedgerBalances::seed($account->uuid, 'EUR', 10000);

    return $account;
}

function sepaFrozenBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

it('offers only a release for a frozen payment, without waiting', function (): void {
    $payment = sepaFrozenIncoming($this->account);

    expect(SepaOperatorActions::outcomesFor($payment))->toBe(['credited']);
});

it('releases a frozen payment to the customer once, after a compliance decision', function (): void {
    $payment = sepaFrozenIncoming($this->account);

    expect(app(SepaOperatorActions::class)->decide($payment, 'credited', $this->admin, 'False positive: different person, checked the date of birth.'))->toBeTrue()
        ->and($payment->fresh()?->status)->toBe(SepaPaymentStatus::Credited)
        ->and(sepaFrozenBalance($this->account))->toBe(14000);
});

it('never sends frozen money back through the operator', function (): void {
    $payment = sepaFrozenIncoming($this->account);

    expect(fn () => app(SepaOperatorActions::class)->decide($payment, 'rejected', $this->admin, 'Send it back.'))
        ->toThrow(SepaOperatorRefused::class);
    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Frozen)
        ->and(sepaFrozenBalance($this->account))->toBe(10000);
});

it('refuses a recall of frozen money for legal reasons', function (): void {
    $payment = sepaFrozenIncoming($this->account);
    app(SimulatorTransport::class)->recallIncoming($payment);
    app(SimulatorTransport::class)->runCycle();

    $answers = SimulatorMessage::query()->where('direction', SimulatorMessage::TO_SYSTEM)->where('message_type', 'camt.029')->get()
        ->map(fn (SimulatorMessage $row) => app(MessageParser::class)->parseXml($row->xml));
    expect($answers)->toHaveCount(1);
    $answer = $answers->first();
    assert($answer instanceof Camt029);
    expect($answer->status)->toBe('RJCR')
        ->and($answer->reasonCode)->toBe('LEGL')
        ->and($payment->fresh()?->status)->toBe(SepaPaymentStatus::Frozen)
        ->and(sepaFrozenBalance($this->account))->toBe(10000)
        ->and(SepaException::query()->where('type', 'recall_received')->count())->toBe(0);
});

it('counts a frozen payment as money in on the statement day, and its release not again', function (): void {
    $payment = sepaFrozenIncoming($this->account);
    app(SepaOperatorActions::class)->decide($payment, 'credited', $this->admin, 'Released with the authority\'s permission.');

    app(SimulatorTransport::class)->produceStatement(new DateTimeImmutable('today'));

    $recon = SepaReconciliation::query()->sole();
    expect($recon->status)->toBe('matched')
        ->and($recon->booked_net_cents)->toBe(4000)
        ->and($recon->entries_net_cents)->toBe(4000);
});

it('closes the sanctions case when the frozen payment is released', function (): void {
    $payment = sepaFrozenIncoming($this->account);
    app(SepaOperatorActions::class)->decide($payment, 'credited', $this->admin, 'False positive, checked.');

    expect(SepaException::query()->where('type', 'screening_hit')->sole()->status)->toBe('resolved');
});

it('freezes, never credits, an instant sanctions hit whose answer may not have arrived', function (): void {
    $simulator = app(SimulatorTransport::class);
    app()->instance(SepaTransport::class, new class ($simulator) implements SepaTransport {
        public function __construct(private SimulatorTransport $simulator)
        {
        }

        public function submit(string $xml, SepaScheme $scheme): void
        {
            if (str_contains($xml, 'xsd:pacs.002.')) {
                throw TransportException::outcomeUnknown('timeout');
            }
            $this->simulator->submit($xml, $scheme);
        }
    });
    $listed = sepaListedAccount();
    $endToEndId = $simulator->deliverIncoming('Petras Petraitis', Iban::fromString('DE89370400440532013000'), app(IbanAllocator::class)->forAccount($listed), '40.00', 'Rent', SepaScheme::SctInst);
    app()->forgetInstance(SepaTransport::class);
    $payment = SepaPayment::query()->where('end_to_end_id', $endToEndId)->sole();

    expect($payment->status)->toBe(SepaPaymentStatus::Received)
        ->and(SepaOperatorActions::outcomesFor($payment))->toBe(['frozen', 'rejected']);
    expect(fn () => app(SepaOperatorActions::class)->decide($payment, 'credited', $this->admin, 'The system settled it.'))
        ->toThrow(SepaOperatorRefused::class);

    expect(app(SepaOperatorActions::class)->decide($payment, 'frozen', $this->admin, 'The system settled it to us.'))->toBeTrue()
        ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Frozen)
        ->and(sepaFrozenBalance($listed))->toBe(10000)
        ->and(SepaException::query()->where('type', 'screening_hit')->sole()->status)->toBe('open');
});

/**
 * An instant sanctions hit whose acceptance answer timed out: it stays received.
 */
function sepaFrozenUnclearInstant(Account $account): SepaPayment
{
    $simulator = app(SimulatorTransport::class);
    app()->instance(SepaTransport::class, new class ($simulator) implements SepaTransport {
        public function __construct(private SimulatorTransport $simulator)
        {
        }

        public function submit(string $xml, SepaScheme $scheme): void
        {
            if (str_contains($xml, 'xsd:pacs.002.')) {
                throw TransportException::outcomeUnknown('timeout');
            }
            $this->simulator->submit($xml, $scheme);
        }
    });
    $endToEndId = $simulator->deliverIncoming('Petras Petraitis', Iban::fromString('DE89370400440532013000'), app(IbanAllocator::class)->forAccount($account), '40.00', 'Rent', SepaScheme::SctInst);
    app()->forgetInstance(SepaTransport::class);

    return SepaPayment::query()->where('end_to_end_id', $endToEndId)->sole();
}

it('keeps an unclear instant hit from being credited even when its case is gone', function (): void {
    $payment = sepaFrozenUnclearInstant($listed = sepaListedAccount());
    $case = SepaException::query()->where('type', 'screening_hit')->sole();

    expect(fn () => app(SepaExceptionQueue::class)->resolve($case, $this->admin, 'Done.'))->toThrow(SepaOperatorRefused::class);

    SepaException::query()->whereKey($case->id)->delete();
    expect(SepaOperatorActions::outcomesFor($payment->refresh()))->toBe(['frozen', 'rejected']);
});

it('does not screen a held hit again when the same payment is delivered again', function (): void {
    $payment = sepaFrozenUnclearInstant($listed = sepaListedAccount());
    app()->instance(SepaScreening::class, new class () implements SepaScreening {
        public function screen(ScreeningSubject $subject): ScreeningResult
        {
            return ScreeningResult::clear();
        }
    });
    app()->forgetInstance(ScreeningGate::class);
    app()->forgetInstance(SepaInboundHandler::class);

    $row = SimulatorMessage::query()->where('direction', SimulatorMessage::FROM_SYSTEM)->where('message_type', 'pacs.008')->sole();
    app(SepaInboundHandler::class)->handle($row->xml);

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Frozen)
        ->and(sepaFrozenBalance($listed))->toBe(10000);
});

it('refuses a recall of an unclear instant hit for legal reasons', function (): void {
    $payment = sepaFrozenUnclearInstant($listed = sepaListedAccount());
    app(SimulatorTransport::class)->recallIncoming($payment);
    app(SimulatorTransport::class)->runCycle();

    $answer = app(MessageParser::class)->parseXml(SimulatorMessage::query()->where('direction', SimulatorMessage::TO_SYSTEM)->where('message_type', 'camt.029')->sole()->xml);
    assert($answer instanceof Camt029);
    expect($answer->reasonCode)->toBe('LEGL');
});

it('rejects a sanctions hit with no amount instead of accepting it', function (): void {
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming('SANCTIONED PERSON', Iban::fromString('DE89370400440532013000'), app(IbanAllocator::class)->forAccount($this->account), '0.00', null);
    app(SimulatorTransport::class)->runCycle();

    $payment = SepaPayment::query()->where('end_to_end_id', $endToEndId)->sole();
    expect($payment->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('AM12');
});

it('keeps a sanctions hit to an unknown account frozen with nothing to choose', function (): void {
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming('SANCTIONED PERSON', Iban::fromString('DE89370400440532013000'), Iban::lithuanian('12345', '99999999999'), '40.00', null);
    app(SimulatorTransport::class)->runCycle();

    $payment = SepaPayment::query()->where('end_to_end_id', $endToEndId)->sole();
    expect($payment->status)->toBe(SepaPaymentStatus::Frozen)
        ->and(SepaOperatorActions::outcomesFor($payment))->toBe([]);
});
