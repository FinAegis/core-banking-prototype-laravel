<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Events\SepaPaymentStatusChanged;
use App\Domain\Sepa\Events\SepaPaymentUpdated;
use App\Domain\Sepa\Models\SepaEvent;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Repositories\SepaEventRepository;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;
use Tests\Support\LedgerBalances;

beforeEach(function (): void {
    config(['sepa.enabled' => true, 'sepa.transport' => 'simulator', 'sepa.participant_bic' => 'FINALT21XXX', 'sepa.bank_code' => '12345']);
});

function sepaEventsPayment(?int $userId, SepaPaymentStatus $status = SepaPaymentStatus::Pending): SepaPayment
{
    return SepaPayment::query()->create([
        'uuid'            => (string) Str::uuid(),
        'direction'       => SepaDirection::Outgoing,
        'scheme'          => SepaScheme::Sct,
        'status'          => $status,
        'user_id'         => $userId,
        'amount_cents'    => 2500,
        'currency'        => 'EUR',
        'debtor_name'     => 'Ona Onaite',
        'debtor_iban'     => 'LT121000011101001000',
        'creditor_name'   => 'Hans Muster',
        'creditor_iban'   => 'DE89370400440532013000',
        'end_to_end_id'   => 'E2E-' . Str::random(8),
        'message_id'      => 'FAE' . Str::random(8),
        'uetr'            => (string) Str::uuid(),
        'idempotency_key' => 'secret-key-' . Str::random(8),
        'metadata'        => ['internal' => 'x'],
    ]);
}

/** @return list<array{from: string|null, to: string, version: int}> */
function sepaStream(SepaPayment $payment): array
{
    $stream = [];
    foreach (SepaEvent::query()->where('aggregate_uuid', $payment->uuid)->orderBy('aggregate_version')->get() as $event) {
        $from = $event->event_properties['from'] ?? null;
        $stream[] = [
            'from'    => is_string($from) ? $from : null,
            'to'      => (string) $event->event_properties['to'],
            'version' => (int) $event->aggregate_version,
        ];
    }

    return $stream;
}

it('broadcasts each state change to the payment owner', function (): void {
    Event::fake([SepaPaymentUpdated::class]);
    $user = User::factory()->create();
    $payment = sepaEventsPayment($user->id);

    expect($payment->moveTo(SepaPaymentStatus::Submitted))->toBeTrue();

    Event::assertDispatchedTimes(SepaPaymentUpdated::class, 1);
    Event::assertDispatched(SepaPaymentUpdated::class, function (SepaPaymentUpdated $e) use ($user): bool {
        $channels = $e->broadcastOn();

        return $e->broadcastAs() === 'sepa.payment.updated'
            && count($channels) === 1
            && $channels[0] instanceof PrivateChannel
            && $channels[0]->name === "private-user.{$user->id}"
            && $e->broadcastWith()['status'] === 'submitted';
    });
});

it('broadcasts nothing when another worker moved the payment first', function (): void {
    Event::fake([SepaPaymentUpdated::class]);
    $user = User::factory()->create();
    $payment = sepaEventsPayment($user->id);
    $stale = SepaPayment::query()->findOrFail($payment->id);

    expect($payment->moveTo(SepaPaymentStatus::Submitted))->toBeTrue()
        ->and($stale->moveTo(SepaPaymentStatus::Rejected))->toBeFalse();

    Event::assertDispatchedTimes(SepaPaymentUpdated::class, 1);
    expect(collect(sepaStream($payment))->pluck('to')->all())->toBe(['pending', 'submitted']);
});

it('keeps metadata and the idempotency key out of the broadcast', function (): void {
    $user = User::factory()->create();
    $payload = (new SepaPaymentUpdated(sepaEventsPayment($user->id)))->broadcastWith();

    expect($payload)->not->toHaveKey('metadata')
        ->and($payload)->not->toHaveKey('idempotency_key')
        ->and($payload['id'])->toBeString()
        ->and($payload['amount'])->toBe('25.00');
});

it('broadcasts nothing for a payment without an owner', function (): void {
    Event::fake([SepaPaymentUpdated::class]);
    $payment = sepaEventsPayment(null);

    expect($payment->moveTo(SepaPaymentStatus::Submitted))->toBeTrue();

    Event::assertNotDispatched(SepaPaymentUpdated::class);
});

it('records every state of a sent payment in its event stream', function (): void {
    $user = User::factory()->create(['name' => 'Ona Onaite']);
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    LedgerBalances::seed($account->uuid, 'EUR', 10000);

    $payment = app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: 'Hans Muster',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '25.00',
        remittanceInfo: null,
        idempotencyKey: 'events-k-1',
    ));
    app(SimulatorTransport::class)->runCycle();

    expect($payment->fresh()?->status)->toBe(SepaPaymentStatus::Settled)
        ->and(sepaStream($payment))->toBe([
            ['from' => null, 'to' => 'pending', 'version' => 1],
            ['from' => 'pending', 'to' => 'submitted', 'version' => 2],
            ['from' => 'submitted', 'to' => 'settled', 'version' => 3],
        ]);
    expect(SepaEvent::query()->where('aggregate_uuid', $payment->uuid)->firstOrFail()->event_class)
        ->toBe('sepa_payment_status_changed');
});

it('keeps the old status when the event cannot be recorded', function (): void {
    $payment = sepaEventsPayment(null);

    app()->bind(SepaEventRepository::class, fn () => new class () extends SepaEventRepository {
        /**
         * @param array<int, ShouldBeStored> $events
         * @return Illuminate\Support\LazyCollection<int, Spatie\EventSourcing\StoredEvents\StoredEvent>
         */
        public function persistMany(array $events, ?string $uuid = null): Illuminate\Support\LazyCollection
        {
            throw new RuntimeException('event store down');
        }

        public function persist(ShouldBeStored $event, ?string $uuid = null): Spatie\EventSourcing\StoredEvents\StoredEvent
        {
            throw new RuntimeException('event store down');
        }
    });

    expect(fn () => $payment->moveTo(SepaPaymentStatus::Submitted))->toThrow(RuntimeException::class, 'event store down');
    expect(SepaPayment::query()->findOrFail($payment->id)->status)->toBe(SepaPaymentStatus::Pending);
});

it('records a status change with the reason code', function (): void {
    $payment = sepaEventsPayment(null, SepaPaymentStatus::Submitted);
    $payment->moveTo(SepaPaymentStatus::Rejected, ['reason_code' => 'AC04']);

    $last = SepaEvent::query()->where('aggregate_uuid', $payment->uuid)->orderByDesc('aggregate_version')->firstOrFail();
    expect($last->event_properties['to'])->toBe('rejected')
        ->and($last->event_properties['reasonCode'])->toBe('AC04')
        ->and(SepaPaymentStatusChanged::class)->toBeString();
});

it('creates no payment row when its first event cannot be recorded', function (): void {
    $attributes = sepaEventsPayment(null)->only([
        'direction', 'scheme', 'status', 'amount_cents', 'currency', 'debtor_name', 'debtor_iban', 'creditor_name', 'creditor_iban', 'uetr',
    ]);
    $before = SepaPayment::query()->count();

    app()->bind(SepaEventRepository::class, fn () => new class () extends SepaEventRepository {
        /**
         * @param array<int, ShouldBeStored> $events
         * @return Illuminate\Support\LazyCollection<int, Spatie\EventSourcing\StoredEvents\StoredEvent>
         */
        public function persistMany(array $events, ?string $uuid = null): Illuminate\Support\LazyCollection
        {
            throw new RuntimeException('event store down');
        }
    });

    expect(fn () => SepaPayment::open(array_merge($attributes, [
        'uuid'          => (string) Str::uuid(),
        'end_to_end_id' => 'E2E-OPEN',
        'message_id'    => 'FAE-OPEN',
    ])))->toThrow(RuntimeException::class, 'event store down');
    expect(SepaPayment::query()->count())->toBe($before);
});
