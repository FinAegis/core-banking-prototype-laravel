<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\LedgerPostingService;
use App\Domain\Account\Ledger\PostingLeg;
use App\Domain\Account\Ledger\PostingRequest;
use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\AuditLog;
use App\Domain\ISO20022\ValueObjects\Pacs008;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Domain\Sepa\Services\SepaInboundHandler;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create();
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
    $this->freezeTime();
});

function sepaQueuePayment(Account $account, SepaPaymentStatus $status, SepaScheme $scheme = SepaScheme::Sct, bool $debited = true): SepaPayment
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
        'reason_code'   => $status === SepaPaymentStatus::Rejected ? 'AC04' : null,
    ]);

    if ($debited) {
        app(LedgerPostingService::class)->post(new PostingRequest(
            reference: "sepa:out:{$payment->uuid}",
            kind: 'withdrawal',
            legs: [new PostingLeg($account->uuid, 'EUR', -2500, 'withdrawal', 'SEPA transfer')],
        ));
    }

    return $payment;
}

function sepaQueueBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

it('opens one case for a pending payment whose money already left', function (): void {
    $payment = sepaQueuePayment($this->account, SepaPaymentStatus::Pending);
    $this->travel(16)->minutes();

    $this->artisan('sepa:scan-exceptions')->assertSuccessful();
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();

    $cases = SepaException::query()->where('type', 'stuck_pending')->get();
    expect($cases)->toHaveCount(1)
        ->and($cases[0]->sepa_payment_id)->toBe($payment->id)
        ->and($payment->fresh()?->status)->toBe(SepaPaymentStatus::Pending);
});

it('leaves a young pending payment and one without a debit alone', function (): void {
    sepaQueuePayment($this->account, SepaPaymentStatus::Pending);
    $this->travel(14)->minutes();
    sepaQueuePayment($this->account, SepaPaymentStatus::Pending, debited: false);
    $this->travel(20)->minutes();
    // The first is now 34 minutes old and has a debit: one case only.

    $this->artisan('sepa:scan-exceptions')->assertSuccessful();

    expect(SepaException::query()->where('type', 'stuck_pending')->count())->toBe(1);
});

it('opens no case for a pending payment 14 minutes old', function (): void {
    sepaQueuePayment($this->account, SepaPaymentStatus::Pending);
    $this->travel(14)->minutes();

    $this->artisan('sepa:scan-exceptions')->assertSuccessful();

    expect(SepaException::query()->count())->toBe(0);
});

it('books a missing refund of a rejected payment without opening a case', function (): void {
    sepaQueuePayment($this->account, SepaPaymentStatus::Rejected);
    expect(sepaQueueBalance($this->account))->toBe(7500);

    $this->artisan('sepa:scan-exceptions')->assertSuccessful();
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();

    expect(sepaQueueBalance($this->account))->toBe(10000)
        ->and(SepaException::query()->count())->toBe(0);
});

it('never refunds a rejected payment whose money never left', function (): void {
    sepaQueuePayment($this->account, SepaPaymentStatus::Rejected, debited: false);

    $this->artisan('sepa:scan-exceptions')->assertSuccessful();

    expect(sepaQueueBalance($this->account))->toBe(10000);
});

it('opens a case for an instant payment unknown for more than an hour', function (): void {
    $payment = sepaQueuePayment($this->account, SepaPaymentStatus::Submitted, SepaScheme::SctInst);
    $payment->moveTo(SepaPaymentStatus::Unknown);
    $payment->mergeMetadata(['unknown_since' => now()->toIso8601String(), 'last_inquiry_at' => now()->toIso8601String()]);

    $this->travel(59)->minutes();
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();
    expect(SepaException::query()->where('type', 'unknown_overdue')->count())->toBe(0);

    $this->travel(2)->minutes();
    $this->artisan('sepa:scan-exceptions')->assertSuccessful();
    expect(SepaException::query()->where('type', 'unknown_overdue')->count())->toBe(1);
});

it('opens a case with the answer when the answer to an incoming payment could not be sent', function (): void {
    $iban = app(IbanAllocator::class)->forAccount($this->account);
    app()->instance(SepaTransport::class, new class () implements SepaTransport {
        public function submit(string $xml, SepaScheme $scheme): void
        {
            throw TransportException::notSentBecause('line down');
        }
    });

    app(SepaInboundHandler::class)->handle((new Pacs008(
        messageId: 'IN-1',
        creationDateTime: new DateTimeImmutable(),
        numberOfTransactions: 1,
        settlementMethod: 'CLRG',
        instructingAgentBic: 'SIMULTXXXXX',
        instructedAgentBic: 'FINALT21XXX',
        endToEndId: 'E2E-IN-1',
        uetr: (string) Str::uuid(),
        amount: '10.00',
        currency: 'EUR',
        debtorName: 'Petras Petraitis',
        debtorIban: 'DE89370400440532013000',
        creditorName: '',
        creditorIban: $iban->value(),
    ))->toXml());

    $case = SepaException::query()->where('type', 'answer_not_sent')->firstOrFail();
    expect($case->details['xml'] ?? '')->toContain('pacs.002')
        ->and($case->details['xml'] ?? '')->toContain('E2E-IN-1');
});

it('resolves a case once, and only by an admin', function (): void {
    $payment = sepaQueuePayment($this->account, SepaPaymentStatus::Pending);
    $case = app(SepaExceptionQueue::class)->open('stuck_pending', $payment, []);

    expect(fn () => app(SepaExceptionQueue::class)->resolve($case, $this->user, 'checked'))->toThrow(SepaOperatorRefused::class);
    expect(app(SepaExceptionQueue::class)->resolve($case, $this->admin, 'Checked with the system: not sent.'))->toBeTrue()
        ->and(app(SepaExceptionQueue::class)->resolve($case->refresh(), $this->admin, 'again'))->toBeFalse()
        ->and($case->refresh()->note)->toBe('Checked with the system: not sent.')
        ->and(AuditLog::query()->where('action', 'sepa.exception_resolved')->count())->toBe(1);

    $again = app(SepaExceptionQueue::class)->open('stuck_pending', $payment, []);
    expect($again->id)->not->toBe($case->id)->and($again->status)->toBe('open');
});

it('lists open cases without names or IBANs, and resolves from the command line', function (): void {
    $payment = sepaQueuePayment($this->account, SepaPaymentStatus::Pending);
    $case = app(SepaExceptionQueue::class)->open('stuck_pending', $payment, ['debtor_iban' => 'LT121000011101001000']);

    Artisan::call('sepa:exceptions');
    $listing = Artisan::output();
    expect($listing)->toContain($case->uuid)
        ->and($listing)->toContain('stuck_pending')
        ->and($listing)->toContain($payment->uuid)
        ->and($listing)->not->toContain('LT121000011101001000')
        ->and($listing)->not->toContain('Hans Muster');

    $this->artisan('sepa:resolve-exception', ['exception' => $case->uuid, '--note' => 'Not sent; refunded by hand.', '--operator-email' => $this->user->email])->assertFailed();
    $this->artisan('sepa:resolve-exception', ['exception' => $case->uuid, '--operator-email' => $this->admin->email])->assertFailed();
    $this->artisan('sepa:resolve-exception', ['exception' => $case->uuid, '--note' => 'Not sent; refunded by hand.', '--operator-email' => $this->admin->email])->assertSuccessful();

    expect($case->refresh()->status)->toBe('resolved');
    Artisan::call('sepa:exceptions');
    expect(Artisan::output())->not->toContain($case->uuid);
});
