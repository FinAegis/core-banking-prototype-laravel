<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SimulatorMessage;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Domain\Sepa\Services\SepaOperatorActions;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
});

function sepaOpPayment(Account $account, SepaPaymentStatus $status, SepaScheme $scheme = SepaScheme::Sct): SepaPayment
{
    $payment = SepaPayment::open([
        'uuid'          => (string) Str::uuid(),
        'direction'     => SepaDirection::Outgoing,
        'scheme'        => $scheme,
        'status'        => $status,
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

function sepaOpBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

/**
 * The simulator, except that our status answers (pacs.002) fail: not sent,
 * or with an unknown outcome.
 */
function sepaOpAnswersFail(bool $notSent): void
{
    $simulator = app(SimulatorTransport::class);
    app()->instance(SepaTransport::class, new class ($simulator, $notSent) implements SepaTransport {
        public function __construct(private SimulatorTransport $simulator, private bool $notSent)
        {
        }

        public function submit(string $xml, SepaScheme $scheme): void
        {
            if (str_contains($xml, 'xsd:pacs.002.')) {
                throw $this->notSent ? TransportException::notSentBecause('line down') : TransportException::outcomeUnknown('timeout');
            }
            $this->simulator->submit($xml, $scheme);
        }
    });
    app()->forgetInstance(SepaOperatorActions::class);
}

function sepaOpRestoreTransport(): void
{
    app()->forgetInstance(SepaTransport::class);
    app()->forgetInstance(SepaOperatorActions::class);
}

function sepaOpIncoming(Account $account, SepaScheme $scheme): SepaPayment
{
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming(
        'Petras Petraitis',
        Iban::fromString('DE89370400440532013000'),
        app(IbanAllocator::class)->forAccount($account),
        '40.00',
        'Rent',
        $scheme,
    );
    if ($scheme === SepaScheme::Sct) {
        app(SimulatorTransport::class)->runCycle();
    }

    return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('end_to_end_id', $endToEndId)->firstOrFail();
}

it('rejects a stuck pending payment with one refund and closes its case', function (): void {
    $payment = sepaOpPayment($this->account, SepaPaymentStatus::Pending);
    $case = app(SepaExceptionQueue::class)->open('stuck_pending', $payment, []);
    expect(sepaOpBalance($this->account))->toBe(7500);

    expect(app(SepaOperatorActions::class)->decide($payment, 'rejected', $this->admin, 'The system never received it.'))->toBeTrue();

    $payment->refresh();
    expect($payment->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('OPER')
        ->and(sepaOpBalance($this->account))->toBe(10000)
        ->and(LedgerPosting::query()->where('reference', "sepa:out:{$payment->uuid}:refund")->count())->toBe(1)
        ->and($case->refresh()->status)->toBe('resolved')
        ->and($case->note)->toBe('The system never received it.')
        ->and(AuditLog::query()->where('action', 'sepa.payment_decided')->where('auditable_id', (string) $payment->id)->count())->toBe(1);

    expect(fn () => app(SepaOperatorActions::class)->decide($payment, 'rejected', $this->admin, 'Again.'))
        ->toThrow(SepaOperatorRefused::class, 'This payment cannot be decided in its current state.');
    expect(sepaOpBalance($this->account))->toBe(10000);
});

it('settles an unknown instant payment without a refund', function (): void {
    $payment = sepaOpPayment($this->account, SepaPaymentStatus::Unknown, SepaScheme::SctInst);

    expect(app(SepaOperatorActions::class)->decide($payment, 'settled', $this->admin, 'The system shows it settled.'))->toBeTrue();

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Settled)
        ->and(sepaOpBalance($this->account))->toBe(7500);
});

it('settles a pending payment through submitted', function (): void {
    $payment = sepaOpPayment($this->account, SepaPaymentStatus::Pending);
    $this->travel(16)->minutes();

    expect(app(SepaOperatorActions::class)->decide($payment, 'settled', $this->admin, 'The system settled it.'))->toBeTrue();

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Settled)
        ->and($payment->submitted_at)->not->toBeNull()
        ->and(sepaOpBalance($this->account))->toBe(7500);
});

it('credits an uncredited incoming instant payment once', function (): void {
    sepaOpAnswersFail(notSent: false);
    $payment = sepaOpIncoming($this->account, SepaScheme::SctInst);
    sepaOpRestoreTransport();

    expect($payment->status)->toBe(SepaPaymentStatus::Received)
        ->and(sepaOpBalance($this->account))->toBe(10000);
    $case = SepaException::query()->where('type', 'answer_not_sent')->where('sepa_payment_id', $payment->id)->sole();

    expect(app(SepaOperatorActions::class)->decide($payment, 'credited', $this->admin, 'The system settled it to us.'))->toBeTrue();

    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Credited)
        ->and(sepaOpBalance($this->account))->toBe(14000)
        ->and($case->refresh()->status)->toBe('resolved');

    expect(fn () => app(SepaOperatorActions::class)->decide($payment, 'credited', $this->admin, 'Again.'))->toThrow(SepaOperatorRefused::class);
    expect(sepaOpBalance($this->account))->toBe(14000);
});

it('refuses a non-admin and an empty note', function (): void {
    $payment = sepaOpPayment($this->account, SepaPaymentStatus::Pending);

    expect(fn () => app(SepaOperatorActions::class)->decide($payment, 'rejected', $this->user, 'note'))->toThrow(SepaOperatorRefused::class);
    expect(fn () => app(SepaOperatorActions::class)->decide($payment, 'rejected', $this->admin, '   '))->toThrow(SepaOperatorRefused::class);
    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Pending);
});

it('sends a stored answer again for an ordinary payment', function (): void {
    sepaOpAnswersFail(notSent: true);
    $payment = sepaOpIncoming($this->account, SepaScheme::Sct);
    $case = SepaException::query()->where('type', 'answer_not_sent')->where('sepa_payment_id', $payment->id)->sole();
    $sentBefore = SimulatorMessage::query()->where('direction', SimulatorMessage::TO_SYSTEM)->where('message_type', 'pacs.002')->count();

    expect(app(SepaOperatorActions::class)->resendAnswer($case, $this->admin))->toBeFalse();
    expect($case->refresh()->status)->toBe('open')
        ->and($case->note)->toContain('line down');

    sepaOpRestoreTransport();
    expect(app(SepaOperatorActions::class)->resendAnswer($case->refresh(), $this->admin))->toBeTrue();

    expect($case->refresh()->status)->toBe('resolved')
        ->and($case->note)->toBe('The answer was sent again.')
        ->and(SimulatorMessage::query()->where('direction', SimulatorMessage::TO_SYSTEM)->where('message_type', 'pacs.002')->count())->toBe($sentBefore + 1)
        ->and(SimulatorMessage::query()->where('direction', SimulatorMessage::TO_SYSTEM)->where('message_type', 'pacs.002')->latest('id')->value('xml'))->toBe($case->details['xml']);
});

it('refuses to send a late answer for an instant payment', function (): void {
    sepaOpAnswersFail(notSent: false);
    $payment = sepaOpIncoming($this->account, SepaScheme::SctInst);
    sepaOpRestoreTransport();
    $case = SepaException::query()->where('type', 'answer_not_sent')->where('sepa_payment_id', $payment->id)->sole();

    expect(fn () => app(SepaOperatorActions::class)->resendAnswer($case, $this->admin))
        ->toThrow(SepaOperatorRefused::class, 'An instant payment cannot be answered late. Decide the payment instead.');
});

it('decides a payment from the command line', function (): void {
    $payment = sepaOpPayment($this->account, SepaPaymentStatus::Pending);
    $this->travel(16)->minutes();
    $this->admin->update(['email' => 'ops-admin@example.test']);

    $this->artisan('sepa:decide', ['payment' => $payment->uuid, 'outcome' => 'rejected', '--operator-email' => 'ops-admin@example.test'])
        ->assertFailed();
    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Pending);

    $this->artisan('sepa:decide', ['payment' => $payment->uuid, 'outcome' => 'rejected', '--note' => 'Never reached the system.', '--operator-email' => 'ops-admin@example.test'])
        ->assertSuccessful();
    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Rejected);
});

it('will not settle a payment that was never debited', function (): void {
    $payment = sepaOpPayment($this->account, SepaPaymentStatus::Pending);
    $this->travel(16)->minutes();
    LedgerPosting::query()->where('reference', "sepa:out:{$payment->uuid}")->delete();

    expect(fn () => app(SepaOperatorActions::class)->decide($payment, 'settled', $this->admin, 'Checked.'))
        ->toThrow(SepaOperatorRefused::class, 'This payment was never debited, so it cannot be settled. Reject it instead.');
    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Pending);
});

it('offers no decision on a payment that is still being handled', function (): void {
    $payment = sepaOpPayment($this->account, SepaPaymentStatus::Pending);

    expect(SepaOperatorActions::outcomesFor($payment))->toBe([]);
    expect(fn () => app(SepaOperatorActions::class)->decide($payment, 'rejected', $this->admin, 'Too early.'))
        ->toThrow(SepaOperatorRefused::class, 'This payment may still be on its way. Decide it after 15 minutes, or once a case is open for it.');
    expect(sepaOpBalance($this->account))->toBe(7500);

    $this->travel(16)->minutes();
    expect(SepaOperatorActions::outcomesFor($payment->refresh()))->toBe(['settled', 'rejected']);
});

it('refuses to reject an incoming payment that was already credited', function (): void {
    $payment = sepaOpIncoming($this->account, SepaScheme::Sct);
    expect(sepaOpBalance($this->account))->toBe(14000);
    SepaPayment::query()->whereKey($payment->id)->update(['status' => SepaPaymentStatus::Received->value]);
    app(SepaExceptionQueue::class)->open('stuck_pending', $payment->refresh(), []);

    expect(fn () => app(SepaOperatorActions::class)->decide($payment, 'rejected', $this->admin, 'Looks stuck.'))
        ->toThrow(SepaOperatorRefused::class, 'This payment was already credited. Credit it instead.');
    expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Received)
        ->and(sepaOpBalance($this->account))->toBe(14000);
});

it('closes every case of a decided payment, even when another operator closed one of them meanwhile', function (): void {
    $payment = sepaOpPayment($this->account, SepaPaymentStatus::Pending);
    $first = app(SepaExceptionQueue::class)->open('stuck_pending', $payment, []);
    $second = app(SepaExceptionQueue::class)->open('statement_missing', $payment, []);

    // Another operator closes the first case right after it was read.
    $closed = false;
    SepaException::retrieved(function (SepaException $case) use ($first, &$closed): void {
        if (! $closed && $case->id === $first->id) {
            $closed = true;
            SepaException::query()->whereKey($first->id)->update(['status' => SepaException::RESOLVED, 'open_marker' => null]);
        }
    });

    expect(app(SepaOperatorActions::class)->decide($payment, 'rejected', $this->admin, 'The system never received it.'))->toBeTrue();

    expect($closed)->toBeTrue()
        ->and($second->refresh()->status)->toBe(SepaException::RESOLVED)
        ->and($second->note)->toBe('The system never received it.');
});

it('keeps the case open with a clear note when sending the answer again fails unexpectedly', function (): void {
    sepaOpAnswersFail(notSent: true);
    $payment = sepaOpIncoming($this->account, SepaScheme::Sct);
    $case = SepaException::query()->where('type', 'answer_not_sent')->where('sepa_payment_id', $payment->id)->sole();
    app()->instance(SepaTransport::class, new class () implements SepaTransport {
        public function submit(string $xml, SepaScheme $scheme): void
        {
            throw new RuntimeException('disk full');
        }
    });
    app()->forgetInstance(SepaOperatorActions::class);

    expect(app(SepaOperatorActions::class)->resendAnswer($case, $this->admin))->toBeFalse();

    expect($case->refresh()->status)->toBe('open')
        ->and($case->note)->toContain('Sending the answer again failed with an unexpected error. It is not known whether it was sent.');
});

it('sends an answer again only once when the operator clicks twice', function (): void {
    sepaOpAnswersFail(notSent: true);
    $payment = sepaOpIncoming($this->account, SepaScheme::Sct);
    sepaOpRestoreTransport();
    $case = SepaException::query()->where('type', 'answer_not_sent')->where('sepa_payment_id', $payment->id)->sole();
    $sent = fn (): int => SimulatorMessage::query()->where('direction', SimulatorMessage::TO_SYSTEM)->where('message_type', 'pacs.002')->count();
    $before = $sent();

    // The first click is still sending.
    $lock = Cache::lock(SepaOperatorActions::resendLockKey($case), 60);
    expect($lock->get())->toBeTrue();
    expect(fn () => app(SepaOperatorActions::class)->resendAnswer($case, $this->admin))
        ->toThrow(SepaOperatorRefused::class, 'This answer is being sent right now. Look at the case again in a moment.');
    expect($sent())->toBe($before);
    $lock->release();

    expect(app(SepaOperatorActions::class)->resendAnswer($case, $this->admin))->toBeTrue();
    expect(fn () => app(SepaOperatorActions::class)->resendAnswer($case, $this->admin))->toThrow(SepaOperatorRefused::class);
    expect($sent())->toBe($before + 1);
});

it('keeps a resend locked for as long as a slow send to the payment system can take', function (): void {
    // travel() moves the lock clock only in the array store.
    config(['cache.default' => 'array']);
    sepaOpAnswersFail(notSent: true);
    $payment = sepaOpIncoming($this->account, SepaScheme::Sct);
    $case = SepaException::query()->where('type', 'answer_not_sent')->where('sepa_payment_id', $payment->id)->sole();

    $transport = new class () implements SepaTransport {
        public ?Closure $during = null;

        public int $sent = 0;

        public function submit(string $xml, SepaScheme $scheme): void
        {
            $this->sent++;
            $during = $this->during;
            $this->during = null;
            if ($during !== null) {
                $during();
            }
        }
    };
    $transport->during = function () use ($case): void {
        // The first send still waits for the payment system two and a half
        // minutes later, and the operator clicks again.
        $this->travel(150)->seconds();
        expect(fn () => app(SepaOperatorActions::class)->resendAnswer($case, $this->admin))
            ->toThrow(SepaOperatorRefused::class, 'This answer is being sent right now.');
    };
    app()->instance(SepaTransport::class, $transport);
    app()->forgetInstance(SepaOperatorActions::class);

    expect(app(SepaOperatorActions::class)->resendAnswer($case, $this->admin))->toBeTrue()
        ->and($transport->sent)->toBe(1);
});

it('holds the resend lock at least three minutes, and longer when Finventi may take longer', function (): void {
    expect(SepaOperatorActions::resendLockSeconds())->toBe(180);

    config(['sepa.finventi.timeout_seconds' => 30]);
    expect(SepaOperatorActions::resendLockSeconds())->toBe(240);
});
