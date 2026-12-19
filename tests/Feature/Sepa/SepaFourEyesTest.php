<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaApproval;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaApprovals;
use App\Domain\Sepa\Services\SepaOperatorActions;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Tests\Support\LedgerBalances;

/*
 * Step 3a of the sanctions work (legal review of 2026-12-18, point M8):
 * releasing frozen money, sending a held payment and clearing a customer hit
 * take effect only after a second administrator with the compliance officer
 * role approves them in the admin panel. The command line only prepares.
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
        'sepa.four_eyes_required'        => true,
    ]);
    $this->maker = User::factory()->create(['email' => 'maker@example.test']);
    $this->maker->assignRole('admin');
    $this->checker = User::factory()->create(['email' => 'checker@example.test']);
    $this->checker->assignRole('admin');
    $this->checker->assignRole('compliance_officer');
    $this->customer = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->customer->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
});

function fourEyesBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

function fourEyesHeld(User $user, Account $account): SepaPayment
{
    return app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: 'Sanctioned Person',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '12.50',
        remittanceInfo: null,
        idempotencyKey: 'four-eyes-held',
        scheme: SepaScheme::Sct,
        payeeCheckAccepted: true,
    ))->refresh();
}

function fourEyesFrozen(Account $account): SepaPayment
{
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming(
        'Sanctioned Person',
        Iban::fromString('DE89370400440532013000'),
        app(IbanAllocator::class)->forAccount($account),
        '40.00',
        'Rent',
        SepaScheme::Sct,
    );
    app(SimulatorTransport::class)->runCycle();

    return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('end_to_end_id', $endToEndId)->firstOrFail();
}

describe('a frozen incoming payment', function (): void {
    it('is credited only after a second compliance admin approves the release', function (): void {
        $payment = fourEyesFrozen($this->account);
        expect($payment->status)->toBe(SepaPaymentStatus::Frozen);

        $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'The payer is another person.', $this->maker, SepaApprovals::VIA_PANEL);

        expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Frozen)
            ->and(fourEyesBalance($this->account))->toBe(10000)
            ->and($approval->status)->toBe(SepaApproval::PENDING);

        app(SepaApprovals::class)->approve($approval, $this->checker, 'Checked the birth dates.');

        expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Credited)
            ->and(fourEyesBalance($this->account))->toBe(14000)
            ->and($approval->refresh()->status)->toBe(SepaApproval::APPROVED)
            ->and($approval->requested_by)->toBe($this->maker->id)
            ->and($approval->decided_by)->toBe($this->checker->id)
            ->and(AuditLog::query()->where('action', 'sepa.approval_approved')->count())->toBe(1);
    });

    it('is refused when the release is decided directly, without an approval', function (): void {
        $payment = fourEyesFrozen($this->account);

        expect(fn () => app(SepaOperatorActions::class)->decide($payment, 'credited', $this->checker, 'Released.'))
            ->toThrow(SepaOperatorRefused::class, 'second approval');
        expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Frozen);
    });

    it('is only requested by sepa:decide, never credited', function (): void {
        $payment = fourEyesFrozen($this->account);

        $this->artisan('sepa:decide', ['payment' => $payment->uuid, 'outcome' => 'credited', '--operator-email' => 'maker@example.test', '--note' => 'Another person.'])
            ->expectsOutputToContain('Confirm the request yourself in the admin panel')
            ->assertSuccessful();

        $approval = SepaApproval::query()->sole();
        expect($approval->requested_via)->toBe(SepaApprovals::VIA_CONSOLE)
            ->and($approval->status)->toBe(SepaApproval::PENDING)
            ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Frozen);
    });
});

describe('a held outgoing payment', function (): void {
    it('is sent, and its payee cleared, only after approval', function (): void {
        $payment = fourEyesHeld($this->customer, $this->account);
        expect($payment->status)->toBe(SepaPaymentStatus::Held);

        $approval = app(SepaApprovals::class)->request(SepaApprovals::SEND_HELD, $payment, 'A namesake.', $this->maker, SepaApprovals::VIA_PANEL);
        expect(SepaScreeningClearance::query()->count())->toBe(0);

        app(SepaApprovals::class)->approve($approval, $this->checker, 'Agreed.');

        expect($payment->refresh()->status)->not->toBe(SepaPaymentStatus::Held)
            ->and(SepaScreeningClearance::query()->count())->toBe(1);
    });

    it('can still be rejected by one admin at once', function (): void {
        $payment = fourEyesHeld($this->customer, $this->account);

        expect(app(SepaOperatorActions::class)->decide($payment, 'rejected', $this->maker, 'The payee is the listed person.'))->toBeTrue();
        expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Rejected);
    });
});

describe('a customer hit', function (): void {
    it('is cleared only after approval, and sepa:customer-hit only requests it', function (): void {
        $listed = User::factory()->create(['name' => 'Sanctioned Person']);
        app(CustomerScreening::class)->screen($listed);

        $this->artisan('sepa:customer-hit', ['user' => $listed->uuid, 'decision' => 'cleared', '--operator-email' => 'maker@example.test', '--note' => 'Another person: born 1990.'])
            ->expectsOutputToContain('Confirm the request yourself in the admin panel')
            ->assertSuccessful();

        expect(app(CustomerScreening::class)->status($listed))->toBe(CustomerScreening::BLOCKED);

        app(SepaApprovals::class)->confirm(SepaApproval::query()->sole(), $this->maker);
        app(SepaApprovals::class)->approve(SepaApproval::query()->sole(), $this->checker, 'Birth dates differ.');

        expect(app(CustomerScreening::class)->status($listed))->toBe(CustomerScreening::CLEAR)
            ->and(SepaScreeningClearance::query()->where('kind', 'customer')->count())->toBe(1);
    });

    it('is refused when cleared directly, without an approval', function (): void {
        $listed = User::factory()->create(['name' => 'Sanctioned Person']);
        app(CustomerScreening::class)->screen($listed);

        expect(fn () => app(CustomerScreening::class)->decide($listed, 'cleared', $this->checker, 'Another person.'))
            ->toThrow(SepaOperatorRefused::class, 'second approval');
        expect(app(CustomerScreening::class)->status($listed))->toBe(CustomerScreening::BLOCKED)
            ->and(SepaScreeningClearance::query()->count())->toBe(0);
    });

    it('can still be confirmed by one admin at once', function (): void {
        $listed = User::factory()->create(['name' => 'Sanctioned Person']);
        app(CustomerScreening::class)->screen($listed);

        expect(app(CustomerScreening::class)->decide($listed, 'confirmed', $this->maker, 'Same person.'))->toBe(CustomerScreening::BLOCKED);
    });
});

describe('who may approve', function (): void {
    it('refuses the requester and an admin without the compliance role', function (): void {
        $payment = fourEyesFrozen($this->account);
        $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'Another person.', $this->checker, SepaApprovals::VIA_PANEL);
        $plainAdmin = User::factory()->create();
        $plainAdmin->assignRole('admin');

        expect(fn () => app(SepaApprovals::class)->approve($approval, $this->checker, 'Mine.'))->toThrow(SepaOperatorRefused::class, 'another administrator')
            ->and(fn () => app(SepaApprovals::class)->approve($approval, $plainAdmin, 'Ok.'))->toThrow(SepaOperatorRefused::class, 'compliance officer');
        expect($approval->refresh()->status)->toBe(SepaApproval::PENDING)
            ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Frozen);
    });

    it('refuses a request from someone who is not an admin', function (): void {
        $payment = fourEyesFrozen($this->account);

        expect(fn () => app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'Please.', $this->customer, SepaApprovals::VIA_PANEL))
            ->toThrow(SepaOperatorRefused::class);
    });

    it('returns the open request when the same one is made again', function (): void {
        $payment = fourEyesFrozen($this->account);
        $first = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'Another person.', $this->maker, SepaApprovals::VIA_PANEL);
        $second = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'Again.', $this->maker, SepaApprovals::VIA_CONSOLE);

        expect($second->id)->toBe($first->id)
            ->and(SepaApproval::query()->count())->toBe(1);
    });

    it('refuses a request for an action that does not fit the payment', function (): void {
        $payment = fourEyesHeld($this->customer, $this->account);

        expect(fn () => app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'Wrong.', $this->maker, SepaApprovals::VIA_PANEL))
            ->toThrow(SepaOperatorRefused::class);
    });
});

describe('the outcome of an approval', function (): void {
    it('keeps the refusal and moves nothing when the action is refused at approval', function (): void {
        $payment = fourEyesFrozen($this->account);
        $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'Another person.', $this->maker, SepaApprovals::VIA_PANEL);
        config(['sepa.screening.simulated_names' => ['SANCTIONED PERSON', 'ONA ONAITE']]);
        app(CustomerScreening::class)->screen($this->customer);

        expect(fn () => app(SepaApprovals::class)->approve($approval, $this->checker, 'Ok.'))->toThrow(SepaOperatorRefused::class, 'not cleared');

        expect($approval->refresh()->status)->toBe(SepaApproval::FAILED)
            ->and($approval->error)->toContain('not cleared')
            ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Frozen)
            ->and(fourEyesBalance($this->account))->toBe(10000);
    });

    it('moves nothing when a request is rejected, and lets the requester withdraw it', function (): void {
        $payment = fourEyesFrozen($this->account);
        $first = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'Another person.', $this->maker, SepaApprovals::VIA_PANEL);
        app(SepaApprovals::class)->reject($first, $this->checker, 'Not enough evidence.');
        $second = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'More evidence now.', $this->maker, SepaApprovals::VIA_PANEL);
        app(SepaApprovals::class)->reject($second, $this->maker, 'Withdrawn.');

        expect($first->refresh()->status)->toBe(SepaApproval::REJECTED)
            ->and($second->refresh()->status)->toBe(SepaApproval::REJECTED)
            ->and($payment->refresh()->status)->toBe(SepaPaymentStatus::Frozen);
    });

    it('cannot be approved twice', function (): void {
        $payment = fourEyesFrozen($this->account);
        $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'Another person.', $this->maker, SepaApprovals::VIA_PANEL);
        app(SepaApprovals::class)->approve($approval, $this->checker, 'Ok.');

        expect(fn () => app(SepaApprovals::class)->approve($approval->refresh(), $this->checker, 'Again.'))->toThrow(SepaOperatorRefused::class);
        expect(fourEyesBalance($this->account))->toBe(14000);
    });
});

describe('the switch', function (): void {
    it('acts at once, as before, while four eyes are off', function (): void {
        config(['sepa.four_eyes_required' => false]);
        $payment = fourEyesFrozen($this->account);

        expect(app(SepaOperatorActions::class)->decide($payment, 'credited', $this->maker, 'Released.'))->toBeTrue();
    });

    it('fails ops:verify-env in production while four eyes are off', function (): void {
        $check = function (): array {
            Illuminate\Support\Facades\Artisan::call('ops:verify-env', ['--json' => true]);
            $decoded = json_decode(Illuminate\Support\Facades\Artisan::output(), true);

            return collect($decoded['checks'])->keyBy('name')->get('sepa.four_eyes') ?? ['result' => 'MISSING', 'detail' => ''];
        };
        expect($check()['result'])->toBe('PASS');

        config(['sepa.four_eyes_required' => false]);
        expect($check()['result'])->toBe('WARN');

        app()->detectEnvironment(fn (): string => 'production');
        try {
            expect($check()['result'])->toBe('FAIL')
                ->and($check()['detail'])->toContain('SEPA_FOUR_EYES_REQUIRED');
        } finally {
            app()->detectEnvironment(fn (): string => 'testing');
        }
    });

    it('lets user:promote grant the compliance officer role', function (): void {
        $this->artisan('user:promote', ['email' => 'maker@example.test', '--role' => 'compliance_officer'])->assertSuccessful();

        expect($this->maker->refresh()->hasRole('compliance_officer'))->toBeTrue();
    });
});

describe('after the final review', function (): void {
    it('lets a compliance admin close a request that stopped halfway, and then it can be asked again', function (): void {
        $payment = fourEyesFrozen($this->account);
        $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'Another person.', $this->maker, SepaApprovals::VIA_PANEL);
        SepaApproval::query()->whereKey($approval->id)->update(['status' => SepaApproval::EXECUTING, 'decided_by' => $this->checker->id]);

        expect(fn () => app(SepaApprovals::class)->closeUnfinished($approval->refresh(), $this->checker, 'Too early.'))
            ->toThrow(SepaOperatorRefused::class, '15 minutes');

        $this->travel(16)->minutes();
        app(SepaApprovals::class)->closeUnfinished($approval->refresh(), $this->checker, 'The payment is still frozen.');

        expect($approval->refresh()->status)->toBe(SepaApproval::FAILED)
            ->and($approval->error)->toContain('stopped halfway')
            ->and(AuditLog::query()->where('action', 'sepa.approval_closed_unfinished')->count())->toBe(1);
        $again = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'Asking again.', $this->maker, SepaApprovals::VIA_PANEL);
        expect($again->id)->not->toBe($approval->id);
    });

    it('refuses to clear a customer hit whose list entry changed after the request', function (): void {
        $listed = User::factory()->create(['name' => 'Sanctioned Person']);
        app(CustomerScreening::class)->screen($listed);
        $approval = app(SepaApprovals::class)->request(SepaApprovals::CLEAR_CUSTOMER_HIT, $listed, 'A namesake.', $this->maker, SepaApprovals::VIA_PANEL);
        App\Domain\Sepa\Models\SepaCustomerScreening::query()->where('user_id', $listed->id)->update(['entity_key' => 'eu:99999']);

        expect(fn () => app(SepaApprovals::class)->approve($approval, $this->checker, 'Ok.'))->toThrow(SepaOperatorRefused::class, 'changed since');
        expect($approval->refresh()->status)->toBe(SepaApproval::FAILED)
            ->and(SepaScreeningClearance::query()->count())->toBe(0);
    });

    it('refuses to clear a customer hit that was confirmed after the request', function (): void {
        $listed = User::factory()->create(['name' => 'Sanctioned Person']);
        app(CustomerScreening::class)->screen($listed);
        $approval = app(SepaApprovals::class)->request(SepaApprovals::CLEAR_CUSTOMER_HIT, $listed, 'A namesake.', $this->maker, SepaApprovals::VIA_PANEL);
        app(CustomerScreening::class)->decide($listed, 'confirmed', $this->maker, 'The same person after all.');

        expect(fn () => app(SepaApprovals::class)->approve($approval, $this->checker, 'Ok.'))->toThrow(SepaOperatorRefused::class, 'changed since');
        expect(App\Domain\Sepa\Models\SepaCustomerScreening::query()->where('user_id', $listed->id)->value('confirmed_at'))->not->toBeNull();
    });

    it('needs the requester of a command line request to confirm it in the panel before approval', function (): void {
        $payment = fourEyesFrozen($this->account);
        $this->artisan('sepa:decide', ['payment' => $payment->uuid, 'outcome' => 'credited', '--operator-email' => 'maker@example.test', '--note' => 'Another person.'])->assertSuccessful();
        $approval = SepaApproval::query()->sole();

        expect(fn () => app(SepaApprovals::class)->approve($approval, $this->checker, 'Ok.'))->toThrow(SepaOperatorRefused::class, 'confirm the request')
            ->and(fn () => app(SepaApprovals::class)->confirm($approval->refresh(), $this->checker))->toThrow(SepaOperatorRefused::class);

        app(SepaApprovals::class)->confirm($approval->refresh(), $this->maker);
        app(SepaApprovals::class)->approve($approval->refresh(), $this->checker, 'Ok.');

        expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Credited);
    });

    it('refuses an approver who invited the administrator who asked', function (): void {
        App\Domain\User\Models\UserInvitation::query()->forceCreate([
            'id'   => (string) Illuminate\Support\Str::uuid(), 'email' => 'MAKER@example.test', 'token' => Illuminate\Support\Str::random(64),
            'role' => 'admin', 'invited_by' => $this->checker->id, 'expires_at' => now()->addDay(),
        ]);
        $payment = fourEyesFrozen($this->account);
        $approval = app(SepaApprovals::class)->request(SepaApprovals::RELEASE_FROZEN, $payment, 'Another person.', $this->maker, SepaApprovals::VIA_PANEL);

        expect(fn () => app(SepaApprovals::class)->approve($approval, $this->checker, 'Ok.'))->toThrow(SepaOperatorRefused::class, 'invited');
        expect($payment->refresh()->status)->toBe(SepaPaymentStatus::Frozen);
    });
});
