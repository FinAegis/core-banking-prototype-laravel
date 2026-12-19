<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaCustomerScreeningEvent;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Models\SepaScreeningRun;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaOperatorActions;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;

/*
 * Step 2 of the sanctions work (legal review of 2026-12-18, points M1 and
 * S5): a confirmed customer is frozen on every channel we run, frozen money
 * is released only to a customer who is clear, and the screening evidence
 * outlives the customer.
 */

beforeEach(function (): void {
    config([
        'cache.default'                  => 'array',
        'sepa.enabled'                   => true,
        'sepa.transport'                 => 'simulator',
        'sepa.participant_bic'           => 'FINALT21XXX',
        'sepa.bank_code'                 => '12345',
        'sepa.screening.provider'        => 'simulated',
        'sepa.screening.simulated_names' => ['SANCTIONED PERSON'],
    ]);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
});

/**
 * @return array{0: User, 1: Account, 2: Account}
 */
function freezeCustomer(string $name): array
{
    $user = User::factory()->create(['name' => $name]);
    $euro = Account::factory()->create(['user_uuid' => $user->uuid]);
    $other = Account::factory()->create(['user_uuid' => $user->uuid]);
    app(IbanAllocator::class)->forAccount($euro);

    return [$user, $euro, $other];
}

function freezeIncoming(Account $account, string $debtor): SepaPayment
{
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming(
        $debtor,
        Iban::fromString('DE89370400440532013000'),
        app(IbanAllocator::class)->forAccount($account),
        '40.00',
        'Rent',
        SepaScheme::Sct,
    );
    app(SimulatorTransport::class)->runCycle();

    return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('end_to_end_id', $endToEndId)->firstOrFail();
}

describe('confirming a customer hit', function (): void {
    it('freezes every account of the customer by staff and blocks the user', function (): void {
        [$user, $euro, $other] = freezeCustomer('Sanctioned Person');
        $user->createToken('phone');
        $screening = app(CustomerScreening::class);
        $screening->screen($user);

        $screening->decide($user, 'confirmed', $this->admin, 'Same person as the listed one.');

        $user->refresh();
        expect($euro->refresh()->frozen)->toBeTrue()
            ->and($euro->frozen_by_owner)->toBeFalse()
            ->and($other->refresh()->frozen)->toBeTrue()
            ->and($user->blocked_at)->not->toBeNull()
            ->and($user->blocked_reason)->toStartWith('sanctions:')
            ->and($user->tokens()->count())->toBe(0);
    });

    it('never shows the block reason where a user record is turned into JSON', function (): void {
        [$user] = freezeCustomer('Sanctioned Person');
        $screening = app(CustomerScreening::class);
        $screening->screen($user);

        $screening->decide($user, 'confirmed', $this->admin, 'Same person as the listed one.');

        expect($user->refresh()->toArray())->not->toHaveKey('blocked_reason')
            ->and($user->toJson())->not->toContain('sanctions');
    });

    it('opens a case that lists what sits outside our ledger', function (): void {
        [$user] = freezeCustomer('Sanctioned Person');
        $screening = app(CustomerScreening::class);
        $screening->screen($user);

        $screening->decide($user, 'confirmed', $this->admin, 'Same person as the listed one.');

        $case = SepaException::query()->where('type', 'customer_frozen')->sole();
        expect($case->user_id)->toBe($user->id)
            ->and($case->details)->toHaveKeys(['accounts_frozen', 'cards', 'wallet_addresses', 'bridge_customer', 'note']);
    });

    it('changes nothing more when the hit is confirmed again', function (): void {
        [$user] = freezeCustomer('Sanctioned Person');
        $screening = app(CustomerScreening::class);
        $screening->screen($user);

        $screening->decide($user, 'confirmed', $this->admin, 'Same person as the listed one.');
        $screening->decide($user, 'confirmed', $this->admin, 'Checked again.');

        expect(SepaException::query()->where('type', 'customer_frozen')->count())->toBe(1)
            ->and(SepaCustomerScreeningEvent::query()->where('user_id', $user->id)->where('event', 'frozen')->count())->toBe(1);
    });

    it('freezes again when a lifted customer is confirmed again', function (): void {
        [$user, $euro] = freezeCustomer('Sanctioned Person');
        $screening = app(CustomerScreening::class);
        $screening->screen($user);
        $screening->decide($user, 'confirmed', $this->admin, 'Same person as the listed one.');
        $screening->decide($user, 'cleared', $this->admin, 'A namesake after all: other birth date.');
        SepaException::query()->where('type', 'customer_frozen')->update(['status' => SepaException::RESOLVED, 'open_marker' => null]);
        $euro->refresh()->forceFill(['frozen' => false])->save();
        $user->refresh()->forceFill(['blocked_at' => null, 'blocked_reason' => null])->save();

        config(['sepa.screening.simulated_names' => ['SANCTIONED PERSON', 'ANOTHER LISTED']]);
        $user->forceFill(['name' => 'Another Listed'])->save();
        $screening->screen($user->refresh());
        $screening->decide($user, 'confirmed', $this->admin, 'This one is the listed person.');

        expect($euro->refresh()->frozen)->toBeTrue()
            ->and($user->refresh()->blocked_at)->not->toBeNull()
            ->and(SepaException::query()->where('type', 'customer_frozen')->where('status', SepaException::OPEN)->count())->toBe(1);
    });

    it('keeps the freeze and the block when a confirmed hit is cleared later, and says how to lift them', function (): void {
        [$user, $euro] = freezeCustomer('Sanctioned Person');
        $screening = app(CustomerScreening::class);
        $screening->screen($user);
        $screening->decide($user, 'confirmed', $this->admin, 'Same person as the listed one.');

        $screening->decide($user, 'cleared', $this->admin, 'A namesake after all: other birth date.');

        $case = SepaException::query()->where('type', 'customer_frozen')->sole();
        expect($euro->refresh()->frozen)->toBeTrue()
            ->and($user->refresh()->blocked_at)->not->toBeNull()
            ->and(collect($case->notes ?? [])->pluck('text')->implode(' ') . ' ' . json_encode($case->details))->toContain('user:unblock');
    });
});

describe('keeping the freeze in place', function (): void {
    it('freezes and blocks a confirmed customer again when the freeze was lifted without clearing the hit', function (): void {
        [$user, $euro] = freezeCustomer('Sanctioned Person');
        $screening = app(CustomerScreening::class);
        $screening->screen($user);
        $screening->decide($user, 'confirmed', $this->admin, 'Same person as the listed one.');
        $euro->refresh()->forceFill(['frozen' => false])->save();
        $user->refresh()->forceFill(['blocked_at' => null, 'blocked_reason' => null])->save();

        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        expect($euro->refresh()->frozen)->toBeTrue()
            ->and($user->refresh()->blocked_at)->not->toBeNull()
            ->and(SepaException::query()->where('type', 'customer_frozen')->where('status', SepaException::OPEN)->count())->toBe(1);
    });

    it('freezes an account the confirmed customer got after the confirmation', function (): void {
        [$user] = freezeCustomer('Sanctioned Person');
        $screening = app(CustomerScreening::class);
        $screening->screen($user);
        $screening->decide($user, 'confirmed', $this->admin, 'Same person as the listed one.');
        $late = Account::factory()->create(['user_uuid' => $user->uuid]);

        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        expect($late->refresh()->frozen)->toBeTrue();
    });

    it('freezes a customer who was confirmed before the freeze existed', function (): void {
        [$user, $euro] = freezeCustomer('Sanctioned Person');
        app(CustomerScreening::class)->screen($user);
        SepaCustomerScreening::query()->where('user_id', $user->id)->update(['confirmed_at' => now()->subMonth()]);

        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        expect($euro->refresh()->frozen)->toBeTrue()
            ->and($user->refresh()->blocked_at)->not->toBeNull()
            ->and(SepaException::query()->where('type', 'customer_frozen')->count())->toBe(1)
            ->and(SepaCustomerScreeningEvent::query()->where('user_id', $user->id)->where('event', 'frozen')->value('operator_id'))->toBeNull();
    });

    it('refuses user:unblock while the hit is confirmed', function (): void {
        $this->admin->forceFill(['email' => 'ops-admin@example.test'])->save();
        [$user] = freezeCustomer('Sanctioned Person');
        $user->forceFill(['email' => 'listed@example.test'])->save();
        $screening = app(CustomerScreening::class);
        $screening->screen($user);
        $screening->decide($user, 'confirmed', $this->admin, 'Same person as the listed one.');

        $this->artisan('user:unblock', ['email' => 'listed@example.test', '--operator-email' => 'ops-admin@example.test'])
            ->expectsOutputToContain('confirmed as a listed person')
            ->assertFailed();

        expect($user->refresh()->blocked_at)->not->toBeNull();
    });
});

describe('the operator command', function (): void {
    it('says the customer is frozen, and that a later clearing leaves the freeze', function (): void {
        $this->admin->forceFill(['email' => 'ops-admin@example.test'])->save();
        [$user] = freezeCustomer('Sanctioned Person');
        app(CustomerScreening::class)->screen($user);

        $this->artisan('sepa:customer-hit', ['user' => $user->uuid, 'decision' => 'confirmed', '--operator-email' => 'ops-admin@example.test', '--note' => 'Same person as the listed one.'])
            ->expectsOutputToContain('accounts are frozen and their access is blocked')
            ->assertSuccessful();

        $this->artisan('sepa:customer-hit', ['user' => $user->uuid, 'decision' => 'cleared', '--operator-email' => 'ops-admin@example.test', '--note' => 'A namesake after all.'])
            ->expectsOutputToContain('stay frozen')
            ->assertSuccessful();
    });
});

describe('releasing frozen incoming money', function (): void {
    it('credits a frozen incoming payment only to a customer who is clear now', function (): void {
        [$user, $euro] = freezeCustomer('Sanctioned Person');
        app(CustomerScreening::class)->screen($user);
        $payment = freezeIncoming($euro, 'Hans Muster');
        expect($payment->status)->toBe(SepaPaymentStatus::Frozen);

        expect(fn () => app(SepaOperatorActions::class)->decide($payment, 'credited', $this->admin, 'Released.'))
            ->toThrow(SepaOperatorRefused::class, 'not cleared by the sanctions check');

        app(CustomerScreening::class)->decide($user, 'cleared', $this->admin, 'Another person: born 1990, the listed one in 1960.');

        expect(app(SepaOperatorActions::class)->decide($payment->refresh(), 'credited', $this->admin, 'The customer is clear now.'))->toBeTrue();
    });
});

describe('the screening evidence', function (): void {
    it('stores an event when the outcome changes, and none for the same outcome again', function (): void {
        [$user] = freezeCustomer('Sanctioned Person');
        config(['sepa.screening.simulated_names' => ['SOMEBODY ELSE']]);
        $screening = app(CustomerScreening::class);

        $screening->screen($user);
        $screening->screen($user);
        config(['sepa.screening.simulated_names' => ['SANCTIONED PERSON']]);
        $screening->screen($user);
        $screening->screen($user);

        expect(SepaCustomerScreeningEvent::query()->where('user_id', $user->id)->orderBy('id')->pluck('event')->all())->toBe(['clear', 'hit']);
        $hit = SepaCustomerScreeningEvent::query()->where('user_id', $user->id)->where('event', 'hit')->sole();
        expect($hit->entity_key)->toBe('simulated:SANCTIONED PERSON')
            ->and($hit->user_uuid)->toBe($user->uuid);
    });

    it('stores each decision with its operator and note', function (): void {
        [$user] = freezeCustomer('Sanctioned Person');
        $screening = app(CustomerScreening::class);
        $screening->screen($user);

        $screening->decide($user, 'confirmed', $this->admin, 'Same person as the listed one.');

        $confirmed = SepaCustomerScreeningEvent::query()->where('user_id', $user->id)->where('event', 'confirmed')->sole();
        expect($confirmed->operator_id)->toBe($this->admin->id)
            ->and($confirmed->note)->toBe('Same person as the listed one.');
    });

    it('records every daily run with its counts', function (): void {
        [$listed] = freezeCustomer('Sanctioned Person');
        freezeCustomer('Ona Onaite');

        $this->artisan('sepa:screen-customers');

        $run = SepaScreeningRun::query()->sole();
        expect($run->trigger)->toBe('daily')
            ->and($run->hit)->toBe(1)
            ->and($run->clear)->toBe(1)
            ->and($run->unavailable)->toBe(0)
            ->and($run->finished_at)->not->toBeNull();
    });

    it('keeps the events, the cases and the clearances when the user is deleted, linked by the user id', function (): void {
        $user = User::factory()->create(['name' => 'Sanctioned Person']);
        $screening = app(CustomerScreening::class);
        $screening->screen($user);
        $screening->decide($user, 'cleared', $this->admin, 'Another person: born 1990, the listed one in 1960.');
        $id = $user->id;

        $user->delete();

        expect(SepaCustomerScreening::query()->where('user_id', $id)->count())->toBe(0)
            ->and(SepaCustomerScreeningEvent::query()->where('user_id', $id)->count())->toBeGreaterThan(1)
            ->and(SepaException::query()->where('type', 'customer_screening_hit')->value('user_id'))->toBe($id)
            ->and(SepaScreeningClearance::query()->where('kind', 'customer')->value('user_id'))->toBe($id);
    });
});
