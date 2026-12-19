<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Screening\EuSanctionsListImporter;
use App\Domain\Sepa\Screening\SanctionsListsScreening;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Tests\Support\LedgerBalances;

/*
 * What a SEPA payment is screened on (legal review of 2026-12-18, points M3
 * and M9): an instant payment skips the per-payment check only when the
 * other bank is in the European Union; an ordinary transfer is screened on
 * its purpose text too; a payment with a bank in a blocked country is held.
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
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    LedgerBalances::seed($this->account->uuid, 'EUR', 10000);
});

const INPUTS_IBAN_DE = 'DE89370400440532013000';
const INPUTS_IBAN_CH = 'CH9300762011623852957';
const INPUTS_IBAN_GB = 'GB82WEST12345698765432';
const INPUTS_IBAN_NO = 'NO9386011117947';

function inputsSend(User $user, Account $account, string $creditor, string $iban, SepaScheme $scheme, ?string $bic = null, ?string $remittance = null): SepaPayment
{
    return app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: $creditor,
        creditorIban: $iban,
        creditorBic: $bic,
        amount: '12.50',
        remittanceInfo: $remittance,
        idempotencyKey: 'inputs-' . bin2hex(random_bytes(6)),
        scheme: $scheme,
        payeeCheckAccepted: true,
    ));
}

function inputsReceive(Account $account, string $debtor, string $iban, SepaScheme $scheme, ?string $remittance = 'Rent'): SepaPayment
{
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming(
        $debtor,
        Iban::fromString($iban),
        app(IbanAllocator::class)->forAccount($account),
        '40.00',
        $remittance,
        $scheme,
    );
    if ($scheme === SepaScheme::Sct) {
        app(SimulatorTransport::class)->runCycle();
    }

    return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('end_to_end_id', $endToEndId)->firstOrFail();
}

describe('instant payments', function (): void {
    it('sends an instant payment to a bank in the European Union without a per-payment check', function (): void {
        $payment = inputsSend($this->user, $this->account, 'Sanctioned Person', INPUTS_IBAN_DE, SepaScheme::SctInst);

        expect($payment->status)->not->toBe(SepaPaymentStatus::Held)
            ->and(SepaException::query()->count())->toBe(0);
    });

    it('screens an instant payment to a bank outside the European Union and refuses a hit', function (string $iban): void {
        expect(fn () => inputsSend($this->user, $this->account, 'Sanctioned Person', $iban, SepaScheme::SctInst))
            ->toThrow(SepaPaymentRefused::class, 'This payment cannot be sent. Please contact support.');

        $case = SepaException::query()->sole();
        expect(SepaPayment::query()->count())->toBe(0)
            ->and($case->type)->toBe('instant_screening_refused')
            ->and($case->details['name'])->toBe('Sanctioned Person')
            ->and($case->details['user_id'])->toBe($this->user->id)
            ->and($case->details['list'])->toBe('simulated');
    })->with(['Switzerland' => [INPUTS_IBAN_CH], 'United Kingdom' => [INPUTS_IBAN_GB], 'Norway' => [INPUTS_IBAN_NO]]);

    it('sends an instant payment to an ordinary name at a bank outside the European Union', function (): void {
        $payment = inputsSend($this->user, $this->account, 'Hans Muster', INPUTS_IBAN_CH, SepaScheme::SctInst);

        expect($payment->status)->not->toBe(SepaPaymentStatus::Rejected)
            ->and(SepaException::query()->count())->toBe(0);
    });

    it('screens when either the BIC or the IBAN names a bank outside the European Union', function (): void {
        // A German IBAN at a Swiss bank is screened.
        expect(fn () => inputsSend($this->user, $this->account, 'Sanctioned Person', INPUTS_IBAN_DE, SepaScheme::SctInst, 'UBSWCHZH80A'))
            ->toThrow(SepaPaymentRefused::class);

        // A Swiss IBAN with a German BIC typed in is screened too: the
        // payer chooses the BIC, so it cannot lower the check.
        expect(fn () => inputsSend($this->user, $this->account, 'Sanctioned Person', INPUTS_IBAN_CH, SepaScheme::SctInst, 'cobadeffxxx'))
            ->toThrow(SepaPaymentRefused::class);
        expect(SepaException::query()->where('type', 'instant_screening_refused')->count())->toBe(2);
    });

    it('holds a payment when either the BIC or the IBAN names a blocked country', function (): void {
        config(['sepa.screening.blocked_countries' => ['CH']]);

        $payment = inputsSend($this->user, $this->account, 'Hans Muster', INPUTS_IBAN_CH, SepaScheme::Sct, 'COBADEFFXXX');
        expect($payment->status)->toBe(SepaPaymentStatus::Held)
            ->and($payment->metadata['screening_hit']['matched_name'])->toBe('CH');

        $other = inputsSend($this->user, $this->account, 'Hans Muster', INPUTS_IBAN_DE, SepaScheme::Sct, 'UBSWCHZH80A');
        expect($other->status)->toBe(SepaPaymentStatus::Held);
    });

    it('freezes an incoming instant payment from a listed name at a bank outside the European Union', function (): void {
        $payment = inputsReceive($this->account, 'Sanctioned Person', INPUTS_IBAN_CH, SepaScheme::SctInst);

        expect($payment->status)->toBe(SepaPaymentStatus::Frozen)
            ->and(SepaException::query()->where('type', 'screening_hit')->count())->toBe(1);
    });

    it('credits an incoming instant payment from a bank in the European Union without a per-payment check', function (): void {
        $payment = inputsReceive($this->account, 'Sanctioned Person', INPUTS_IBAN_DE, SepaScheme::SctInst);

        expect($payment->status)->toBe(SepaPaymentStatus::Credited);
    });
});

describe('blocked countries', function (): void {
    beforeEach(function (): void {
        config(['sepa.screening.blocked_countries' => ['CH']]);
    });

    it('holds an ordinary transfer to a bank in a blocked country, and stores no clearance for it', function (): void {
        $payment = inputsSend($this->user, $this->account, 'Hans Muster', INPUTS_IBAN_CH, SepaScheme::Sct);

        $case = SepaException::query()->where('sepa_payment_id', $payment->id)->sole();
        expect($payment->status)->toBe(SepaPaymentStatus::Held)
            ->and($case->details['list'])->toBe('Country measure')
            ->and($payment->metadata['screening_hit']['kind'])->toBe('country')
            ->and($payment->metadata['screening_hit']['entity_key'])->toBeNull();
    });

    it('refuses an instant payment to a bank in a blocked country', function (): void {
        expect(fn () => inputsSend($this->user, $this->account, 'Hans Muster', INPUTS_IBAN_CH, SepaScheme::SctInst))
            ->toThrow(SepaPaymentRefused::class, 'This payment cannot be sent. Please contact support.');
        expect(SepaException::query()->sole()->details['list'])->toBe('Country measure');
    });

    it('freezes an incoming payment from a bank in a blocked country', function (SepaScheme $scheme): void {
        $payment = inputsReceive($this->account, 'Hans Muster', INPUTS_IBAN_CH, $scheme);

        expect($payment->status)->toBe(SepaPaymentStatus::Frozen);
    })->with(['ordinary' => [SepaScheme::Sct], 'instant' => [SepaScheme::SctInst]]);
});

describe('the payment purpose text', function (): void {
    it('holds an ordinary transfer whose purpose names a listed person', function (): void {
        $payment = inputsSend($this->user, $this->account, 'Hans Muster', INPUTS_IBAN_DE, SepaScheme::Sct, null, 'Loan for Sanctioned Person, part 2');

        $case = SepaException::query()->where('sepa_payment_id', $payment->id)->sole();
        expect($payment->status)->toBe(SepaPaymentStatus::Held)
            ->and($case->details['via'])->toBe('remittance');
    });

    it('freezes an incoming ordinary transfer whose purpose names a listed person', function (): void {
        $payment = inputsReceive($this->account, 'Hans Muster', INPUTS_IBAN_DE, SepaScheme::Sct, 'On behalf of Sanctioned Person');

        expect($payment->status)->toBe(SepaPaymentStatus::Frozen);
    });

    it('sends an ordinary transfer with an ordinary purpose', function (): void {
        $payment = inputsSend($this->user, $this->account, 'Hans Muster', INPUTS_IBAN_DE, SepaScheme::Sct, null, 'Rent for December, flat 12');

        expect($payment->status)->not->toBe(SepaPaymentStatus::Held);
    });
});

describe('the EU list', function (): void {
    beforeEach(function (): void {
        config([
            'sepa.screening.provider'         => 'eu',
            'sepa.screening.eu.min_entities'  => 1,
            'sepa.screening.eu.max_age_hours' => 48,
        ]);
        app(EuSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));
    });

    function inputsEu(string $name, ?string $remittance = null): ScreeningResult
    {
        return app(SanctionsListsScreening::class)->screen(new ScreeningSubject('outgoing', $name, INPUTS_IBAN_DE, 1250, $remittance));
    }

    it('finds a listed name written with a Lithuanian ending and an initial', function (): void {
        expect(inputsEu('G. Müllersteinienė')->outcome)->toBe(ScreeningResult::HIT)
            ->and(inputsEu('Ivanas Petrenka')->outcome)->toBe(ScreeningResult::HIT);
    });

    it('finds a listed name in the purpose text, in order and with endings', function (): void {
        $hit = inputsEu('Hans Muster', 'Payment for Ivan Testovich Petrenko, invoice 12');

        expect($hit->outcome)->toBe(ScreeningResult::HIT)
            ->and($hit->via)->toBe('remittance')
            ->and(inputsEu('Hans Muster', 'Sąskaita Exampleworks Trading už spalį')->outcome)->toBe(ScreeningResult::HIT)
            ->and(inputsEu('Hans Muster', 'Ivan sent Petrenko the invoice')->outcome)->toBe(ScreeningResult::CLEAR)
            ->and(inputsEu('Hans Muster', 'Rent for December, flat 12')->outcome)->toBe(ScreeningResult::CLEAR)
            ->and(inputsEu('Ivan Testovich Petrenko', 'Rent')->via)->toBe('name');
    });
});

describe('the payer name', function (): void {
    it('names the payer by the verified name, not the display name', function (): void {
        $this->user->forceFill(['name' => 'Onutė the Great'])->save();
        App\Domain\Compliance\Models\KycVerification::create([
            'user_id'            => $this->user->id,
            'type'               => App\Domain\Compliance\Models\KycVerification::TYPE_IDENTITY,
            'status'             => App\Domain\Compliance\Models\KycVerification::STATUS_COMPLETED,
            'provider'           => 'ondato',
            'provider_reference' => 'idv-payer-name',
            'target_level'       => 'verified',
            'verification_data'  => [],
            'first_name'         => 'Ona',
            'middle_name'        => 'Marija',
            'last_name'          => 'Onaitė',
            'completed_at'       => now(),
        ]);

        $payment = inputsSend($this->user, $this->account, 'Hans Muster', INPUTS_IBAN_DE, SepaScheme::Sct);

        expect($payment->debtor_name)->toBe('Ona Onaitė');
    });

    it('names the payer by the display name when there is no identity check (the demo)', function (): void {
        $payment = inputsSend($this->user, $this->account, 'Hans Muster', INPUTS_IBAN_DE, SepaScheme::Sct);

        expect($payment->debtor_name)->toBe('Ona Onaite');
    });
});

describe('after the final review', function (): void {
    it('stores no clearance when an operator sends a payment held for its purpose text', function (): void {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $payment = inputsSend($this->user, $this->account, 'Hans Muster', INPUTS_IBAN_DE, SepaScheme::Sct, null, 'Loan for Sanctioned Person');

        expect(app(App\Domain\Sepa\Services\SepaOperatorActions::class)->decide($payment, 'sent', $admin, 'A family loan, checked with the customer.'))->toBeTrue();

        expect(App\Domain\Sepa\Models\SepaScreeningClearance::query()->count())->toBe(0);
        $again = inputsSend($this->user, $this->account, 'Hans Muster', INPUTS_IBAN_DE, SepaScheme::Sct, null, 'Loan for Sanctioned Person');
        expect($again->status)->toBe(SepaPaymentStatus::Held);
    });

    it('screens an incoming instant payment from a payer bank outside the European Union, even with an EU IBAN', function (): void {
        config(['sepa.simulator.counterparty_bic' => 'UBSWCHZH80A']);
        $payment = inputsReceive($this->account, 'Sanctioned Person', INPUTS_IBAN_DE, SepaScheme::SctInst);

        expect($payment->status)->toBe(SepaPaymentStatus::Frozen);
    });

    it('reads a BIC with digits in its bank code', function (): void {
        expect(App\Domain\Sepa\Screening\CounterpartyCountry::of(INPUTS_IBAN_DE, 'AB1CCHZZ'))->toBe(['DE', 'CH']);
    });

    it('freezes an incoming payment from a blocked country even while our customer cannot be screened', function (): void {
        config(['sepa.screening.blocked_countries' => ['CH']]);
        App\Domain\Sepa\Models\SepaCustomerScreening::query()->delete();
        config(['sepa.screening.provider' => 'eu']);

        $payment = inputsReceive($this->account, 'Hans Muster', INPUTS_IBAN_CH, SepaScheme::Sct);

        expect($payment->status)->toBe(SepaPaymentStatus::Frozen)
            ->and($payment->metadata['sanctions_hit']['list'] ?? null)->toBe('Country measure');
    });
});
