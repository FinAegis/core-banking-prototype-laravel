<?php

declare(strict_types=1);

use App\Domain\Account\Ledger\Models\LedgerPosting;
use App\Domain\Account\Models\Account;
use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\ValueObjects\Pacs008;
use App\Domain\Sepa\Contracts\InboundMessageSink;
use App\Domain\Sepa\Contracts\SepaTransport;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Exceptions\TransportException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SimulatorMessage;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaInboundHandler;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Models\User;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
});

function sepaSend(User $user, Account $account, string $amount = '25.00', string $name = 'Hans Muster', string $key = 'k-1'): SepaPayment
{
    return app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: $name,
        creditorIban: 'DE89 3704 0044 0532 0130 00',
        creditorBic: null,
        amount: $amount,
        remittanceInfo: 'Invoice 7',
        idempotencyKey: $key,
    ));
}

function sepaBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

it('sends a transfer, debits the account and settles after a cycle', function (): void {
    $payment = sepaSend($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(sepaBalance($this->account))->toBe(7500);

    $rows = SimulatorMessage::query()->where('direction', 'to_system')->get();
    expect($rows)->toHaveCount(1);
    $message = app(MessageParser::class)->parseXml($rows[0]->xml);
    assert($message instanceof Pacs008);
    expect($message->debtorIban)->toBe(app(IbanAllocator::class)->forAccount($this->account)->value())
        ->and($message->creditorIban)->toBe('DE89370400440532013000')
        ->and($message->amount)->toBe('25.00')
        ->and($message->messageId)->toMatch('/^FAE[0-9a-f]{32}$/')
        ->and(strlen($message->endToEndId))->toBeLessThanOrEqual(35);

    app(SimulatorTransport::class)->runCycle();

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Settled)
        ->and(sepaBalance($this->account))->toBe(7500);
});

it('gives the money back when the simulator rejects', function (): void {
    $payment = sepaSend($this->user, $this->account, name: 'REJECT AC04');
    app(SimulatorTransport::class)->runCycle();

    $payment->refresh();
    expect($payment->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('AC04')
        ->and(sepaBalance($this->account))->toBe(10000);
});

it('books one refund for a repeated rejection', function (): void {
    $payment = sepaSend($this->user, $this->account);
    $service = app(SepaPaymentService::class);

    $service->applyStatus($payment->message_id, $payment->end_to_end_id, 'RJCT', 'AC04');
    $service->applyStatus($payment->message_id, $payment->end_to_end_id, 'RJCT', 'AC04');

    expect(LedgerPosting::query()->where('reference', "sepa:out:{$payment->uuid}:refund")->count())->toBe(1)
        ->and(sepaBalance($this->account))->toBe(10000);
});

it('ignores a rejection after settlement', function (): void {
    $payment = sepaSend($this->user, $this->account);
    $service = app(SepaPaymentService::class);
    $service->applyStatus($payment->message_id, $payment->end_to_end_id, 'ACSC', null);
    $service->applyStatus($payment->message_id, $payment->end_to_end_id, 'RJCT', 'AC04');

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Settled)
        ->and(sepaBalance($this->account))->toBe(7500);
});

it('returns the same payment for the same idempotency key', function (): void {
    $first = sepaSend($this->user, $this->account);
    $second = sepaSend($this->user, $this->account);

    expect($second->uuid)->toBe($first->uuid)
        ->and(sepaBalance($this->account))->toBe(7500)
        ->and(SimulatorMessage::query()->where('direction', 'to_system')->count())->toBe(1);
});

it('refuses when the balance is too low', function (): void {
    try {
        sepaSend($this->user, $this->account, amount: '250.00');
        $this->fail('Expected SepaPaymentRefused.');
    } catch (SepaPaymentRefused $e) {
        expect($e->errorCode)->toBe('ERR_SEPA_003');
    }

    expect(SepaPayment::query()->count())->toBe(0)
        ->and(SimulatorMessage::query()->count())->toBe(0)
        ->and(sepaBalance($this->account))->toBe(10000);
});

it('refuses bad amounts', function (string $amount): void {
    try {
        sepaSend($this->user, $this->account, amount: $amount);
        $this->fail('Expected SepaPaymentRefused.');
    } catch (SepaPaymentRefused $e) {
        expect($e->errorCode)->toBe('ERR_SEPA_002');
    }
})->with(['0', '-1', '1.005', 'abc', '']);

it('refuses an account the user does not own', function (): void {
    $other = Account::factory()->create();
    LedgerBalances::seed($other->uuid, 'EUR', 10000);

    try {
        app(SepaPaymentService::class)->send($this->user, new OutgoingPayment($other->uuid, 'Hans', 'DE89370400440532013000', null, '1.00', null, 'k-x'));
        $this->fail('Expected SepaPaymentRefused.');
    } catch (SepaPaymentRefused $e) {
        expect($e->errorCode)->toBe('ERR_SEPA_006');
    }
});

it('rejects and refunds when the message surely never left', function (): void {
    $this->app->instance(SepaTransport::class, new class () implements SepaTransport {
        public function submit(string $xml, SepaScheme $scheme): void
        {
            throw TransportException::notSentBecause('down');
        }
    });

    $payment = sepaSend($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('NOT_SENT')
        ->and(sepaBalance($this->account))->toBe(10000);
});

it('keeps the payment submitted when the outcome is unknown', function (): void {
    $this->app->instance(SepaTransport::class, new class () implements SepaTransport {
        public function submit(string $xml, SepaScheme $scheme): void
        {
            throw TransportException::outcomeUnknown('timeout');
        }
    });

    $payment = sepaSend($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(sepaBalance($this->account))->toBe(7500);
});

it('binds the inbound handler as the message sink', function (): void {
    expect(app(InboundMessageSink::class))->toBeInstanceOf(SepaInboundHandler::class);
});

it('refuses to send from a frozen account, with no payment row', function (): void {
    Account::query()->where('uuid', $this->account->uuid)->update(['frozen' => true]);

    try {
        sepaSend($this->user, $this->account);
        $this->fail('Expected SepaPaymentRefused.');
    } catch (SepaPaymentRefused $e) {
        expect($e->errorCode)->toBe('ERR_SEPA_007');
    }

    expect(SepaPayment::query()->count())->toBe(0)
        ->and(SimulatorMessage::query()->count())->toBe(0);
});

it('treats any other transport failure as an unknown outcome', function (): void {
    $this->app->instance(SepaTransport::class, new class () implements SepaTransport {
        public function submit(string $xml, SepaScheme $scheme): void
        {
            throw new RuntimeException('connection reset');
        }
    });

    $payment = sepaSend($this->user, $this->account);

    expect($payment->status)->toBe(SepaPaymentStatus::Submitted)
        ->and(sepaBalance($this->account))->toBe(7500);
});

it('finishes the refund of a never-sent payment on a retry', function (): void {
    $payment = sepaSend($this->user, $this->account);
    // A crash right after the move to rejected, before the refund.
    SepaPayment::query()->whereKey($payment->id)->update(['status' => 'rejected', 'reason_code' => 'NOT_SENT']);

    $again = sepaSend($this->user, $this->account);

    expect($again->uuid)->toBe($payment->uuid)
        ->and(sepaBalance($this->account))->toBe(10000);
});
