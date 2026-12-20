<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Contracts\SepaScreening;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Finventi\FinventiIds;
use App\Domain\Sepa\Finventi\FinventiNotice;
use App\Domain\Sepa\Finventi\FinventiStatusSync;
use App\Domain\Sepa\Models\SepaBusinessPerson;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaSanctionsDesignation;
use App\Domain\Sepa\Models\SepaSanctionsReport;
use App\Domain\Sepa\Screening\ManualDesignations;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SanctionsFreeze;
use App\Domain\Sepa\Services\SanctionsReportPack;
use App\Domain\Sepa\Services\SanctionsReports;
use App\Domain\Sepa\Services\SepaBusinessCustomers;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;
use Tests\Support\LedgerBalances;

/*
 * Step 5e of the sanctions work (legal review of 2026-12-18, point S3):
 * Council Regulation (EU) No 833/2014, Article 5aa, bans every transaction
 * with the entities of its Annex XIX. It is a ban, not an asset freeze, so a
 * hit refuses money instead of freezing it. A name that is also on an asset
 * freeze list is frozen, because sending the money back would make it
 * available to a listed person.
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
    $this->admin = User::factory()->create(['email' => 'admin@example.test']);
    $this->admin->assignRole('admin');
});

function banEntry(User $admin, string $name = 'Vostok Machine Works'): SepaSanctionsDesignation
{
    return app(ManualDesignations::class)->add($admin, SepaSanctionsDesignation::ENTERPRISE, [$name], null, 'Annex XIX, entry 12, Council Regulation (EU) 2026/100', null, SepaSanctionsDesignation::ANNEX_XIX);
}

function banScreen(string $name): ScreeningResult
{
    return app(SepaScreening::class)->screen(new ScreeningSubject('outgoing', $name, 'DE89370400440532013000', 100, null));
}

function banIncoming(Account $account, string $debtor, SepaScheme $scheme = SepaScheme::Sct): SepaPayment
{
    $endToEndId = app(SimulatorTransport::class)->deliverIncoming($debtor, Iban::fromString('DE89370400440532013000'), app(IbanAllocator::class)->forAccount($account), '40.00', 'Invoice', $scheme);
    if ($scheme === SepaScheme::Sct) {
        app(SimulatorTransport::class)->runCycle();
    }

    return SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('end_to_end_id', $endToEndId)->firstOrFail();
}

function banBalance(Account $account): int
{
    return Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR');
}

it('enters an Annex XIX entity as a transaction ban and names the ban when it hits', function (): void {
    $entry = banEntry($this->admin);

    $hit = banScreen('Vostok Machine Works');

    expect($entry->source)->toBe('eu_annex_xix')
        ->and($hit->outcome)->toBe(ScreeningResult::HIT)
        ->and($hit->listName)->toBe(ManualDesignations::TRANSACTION_BAN_LIST)
        ->and(ManualDesignations::isTransactionBan($hit->listName))->toBeTrue()
        ->and(ManualDesignations::isTransactionBan(ManualDesignations::LIST_NAME))->toBeFalse()
        ->and(ManualDesignations::isTransactionBan(null))->toBeFalse();
});

it('takes only companies and other organisations under Annex XIX', function (): void {
    expect(fn () => app(ManualDesignations::class)->add($this->admin, SepaSanctionsDesignation::PERSON, ['Ivan Petrov'], null, 'Annex XIX', null, SepaSanctionsDesignation::ANNEX_XIX))
        ->toThrow(SepaOperatorRefused::class, 'Annex XIX lists only companies and other organisations.');
});

it('lets an asset freeze list win over a ban for the same name', function (): void {
    banEntry($this->admin, 'Sanctioned Person');
    expect(banScreen('Sanctioned Person')->listName)->toBe('simulated');

    banEntry($this->admin, 'Northern Fleet Supply');
    app(ManualDesignations::class)->add($this->admin, SepaSanctionsDesignation::ENTERPRISE, ['Northern Fleet Supply'], null, 'OJ L 2026/7', null);
    expect(banScreen('Northern Fleet Supply')->listName)->toBe(ManualDesignations::LIST_NAME);
});

it('answers unavailable instead of the ban while the asset freeze lists cannot be used', function (): void {
    // A ban hit would let the payment through to an operator without an
    // answer from the freeze lists, and a name on both lists must be frozen.
    banEntry($this->admin);
    config(['sepa.screening.provider' => 'eu', 'sepa.screening.lists' => ['eu']]);
    app()->forgetInstance(SepaScreening::class);

    expect(banScreen('Vostok Machine Works')->outcome)->toBe(ScreeningResult::UNAVAILABLE)
        ->and(banScreen('Somebody Else')->outcome)->toBe(ScreeningResult::UNAVAILABLE);
});

it('stores the freeze hit, not the ban, for a business named like a ban entry whose owner is listed', function (): void {
    banEntry($this->admin);
    $owner = User::factory()->create(['name' => 'Rasa Steponaviciute']);
    $owner->assignRole('customer_business');
    $team = Team::factory()->create(['user_id' => $owner->id, 'name' => 'Vostok', 'personal_team' => true, 'is_business_organization' => true]);
    $owner->forceFill(['current_team_id' => $team->id])->save();
    $business = app(SepaBusinessCustomers::class);
    $business->saveDetails($this->admin, $team, 'Vostok Machine Works', '1027700000000', 'LT');
    $business->addPerson($this->admin, $team, SepaBusinessPerson::BENEFICIAL_OWNER, 'Sanctioned Person', null, '100', 'LT');

    $row = app(CustomerScreening::class)->screen($owner);

    expect($row->status)->toBe(SepaCustomerScreening::HIT)
        ->and($row->list_name)->toBe('simulated')
        ->and(CustomerScreening::blockingRow($owner)?->list_name)->toBe('simulated');
});

it('refuses an incoming payment from a banned entity with RR04 and freezes nothing', function (): void {
    banEntry($this->admin);
    $customer = User::factory()->create(['name' => 'Ona Onaite']);
    $account = Account::factory()->create(['user_uuid' => $customer->uuid]);
    LedgerBalances::seed($account->uuid, 'EUR', 10000);

    $payment = banIncoming($account, 'Vostok Machine Works');

    $case = SepaException::query()->where('type', 'screening_hit')->sole();
    expect($payment->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('RR04')
        ->and(banBalance($account))->toBe(10000)
        ->and($payment->metadata['sanctions_hit']['list'] ?? null)->toBe(ManualDesignations::TRANSACTION_BAN_LIST)
        ->and($case->details['list'] ?? null)->toBe(ManualDesignations::TRANSACTION_BAN_LIST)
        ->and((string) $case->note)->toContain('refused under the Annex XIX transaction ban');
});

it('says in the evidence pack that the payment was refused under the ban, not frozen', function (): void {
    banEntry($this->admin);
    $officer = User::factory()->create();
    $officer->assignRole(['admin', 'compliance_officer']);
    $customer = User::factory()->create(['name' => 'Ona Onaite']);
    $account = Account::factory()->create(['user_uuid' => $customer->uuid]);
    LedgerBalances::seed($account->uuid, 'EUR', 10000);
    banIncoming($account, 'Vostok Machine Works');
    app(SanctionsReports::class)->run();

    $pack = app(SanctionsReportPack::class)->build(SepaSanctionsReport::query()->sole(), $officer);

    expect($pack)->toContain('A payment was refused because a party to it matched an entity under the Annex XIX transaction ban.')
        ->and($pack)->toContain('The payment was refused under the Annex XIX transaction ban. No money was taken or frozen.')
        ->and($pack)->not->toContain('frozen before it reached');
});

it('refuses incoming money for a customer held on a ban entry, instant payments too', function (SepaScheme $scheme): void {
    banEntry($this->admin);
    $customer = User::factory()->create(['name' => 'Vostok Machine Works']);
    $account = Account::factory()->create(['user_uuid' => $customer->uuid]);
    LedgerBalances::seed($account->uuid, 'EUR', 10000);
    expect(app(CustomerScreening::class)->status($customer))->toBe(CustomerScreening::BLOCKED);

    $payment = banIncoming($account, 'Petras Petraitis', $scheme);

    expect($payment->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('RR04')
        ->and(banBalance($account))->toBe(10000)
        ->and($payment->metadata['sanctions_hit']['kind'] ?? null)->toBe('customer');
})->with([
    'ordinary' => [SepaScheme::Sct],
    'instant'  => [SepaScheme::SctInst],
]);

it('still freezes money from a name on an asset freeze list', function (): void {
    $customer = User::factory()->create(['name' => 'Ona Onaite']);
    $account = Account::factory()->create(['user_uuid' => $customer->uuid]);
    LedgerBalances::seed($account->uuid, 'EUR', 10000);

    expect(banIncoming($account, 'Sanctioned Person')->status)->toBe(SepaPaymentStatus::Frozen);
});

it('freezes money from a listed payer even for a customer held on a ban entry', function (): void {
    banEntry($this->admin);
    $customer = User::factory()->create(['name' => 'Vostok Machine Works']);
    $account = Account::factory()->create(['user_uuid' => $customer->uuid]);
    LedgerBalances::seed($account->uuid, 'EUR', 10000);

    $payment = banIncoming($account, 'Sanctioned Person');

    expect($payment->status)->toBe(SepaPaymentStatus::Frozen)
        ->and($payment->metadata['sanctions_hit']['list'] ?? null)->toBe('simulated');
});

it('sends back a Finventi payment from a banned entity with RR04 instead of freezing it', function (): void {
    FinventiTestKit::enable();
    config(['sepa.finventi.swift.enabled' => true, 'sepa.finventi.swift.currencies' => 'EUR,USD']);
    Http::preventStrayRequests();
    banEntry($this->admin);
    $customer = User::factory()->create(['name' => 'Ona Onaite']);
    $account = Account::factory()->create(['user_uuid' => $customer->uuid]);
    LedgerBalances::seed($account->uuid, 'USD', 1000);
    $iban = app(IbanAllocator::class)->forAccount($account)->value();
    $details = FinventiTestKit::payment([
        'id'                               => 9601,
        'scheme'                           => 'SWIFT',
        'type'                             => 'PAYMENT',
        'direction'                        => 'INBOUND',
        'status'                           => 'ACCEPTED',
        'statusReason'                     => ['code' => 'pending_review', 'message' => null],
        'endToEndId'                       => 'INV-96',
        'instructedAmount'                 => 250000,
        'instructedCurrency'               => 'USD',
        'settlementAmount'                 => 250000,
        'settlementCurrency'               => 'USD',
        'settlementCurrencyFractionDigits' => 2,
        'debtor'                           => ['name' => 'Vostok Machine Works', 'account' => ['otherAccount' => ['id' => '0012345678']], 'agent' => ['bic' => 'CHASUS33XXX']],
        'creditor'                         => ['name' => 'Ona Onaite', 'account' => ['iban' => $iban]],
        'purpose'                          => 'Invoice 96',
    ]);
    Http::fake([
        FinventiTestKit::TOKEN_URL                               => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments/9601/review-action' => Http::response([], 200),
        FinventiTestKit::API . '/v3/payments/9601'               => Http::response($details),
    ]);

    app(FinventiStatusSync::class)->apply(FinventiNotice::fromWebhook(FinventiTestKit::notification(['trx_id' => 9601, 'type' => 'Payment', 'direction' => 'INBOUND', 'status' => 'Accepted', 'method' => 'SWIFT', 'end_to_end_id' => 'INV-96', 'currency' => 'USD', 'amount' => 250000])));

    $payment = SepaPayment::query()->where('message_id', FinventiIds::railMessageId('FNVX', 9601))->firstOrFail();
    expect($payment->status)->toBe(SepaPaymentStatus::Rejected)
        ->and($payment->reason_code)->toBe('RR04')
        ->and(Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('USD'))->toBe(1000)
        ->and(SepaException::query()->where('type', 'screening_hit')->sole()->details['list'] ?? null)->toBe(ManualDesignations::TRANSACTION_BAN_LIST);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/review-action') && $request['action'] === 'RETURN' && $request['returnReason'] === 'RR04');
});

it('says in the freeze case of a confirmed customer that the ban is the reason', function (): void {
    banEntry($this->admin);
    $officer = User::factory()->create();
    $officer->assignRole(['admin', 'compliance_officer']);
    $customer = User::factory()->create(['name' => 'Vostok Machine Works']);
    Account::factory()->create(['user_uuid' => $customer->uuid]);
    expect(app(CustomerScreening::class)->status($customer))->toBe(CustomerScreening::BLOCKED);
    config(['sepa.four_eyes_required' => false]);

    app(CustomerScreening::class)->decide($customer, 'confirmed', $officer, 'The company is entry 12 of Annex XIX.');

    $note = (string) SepaException::query()->where('type', SanctionsFreeze::CASE_TYPE)->sole()->details['note'];
    expect($note)->toContain('Transactions with this customer are banned under Annex XIX')
        ->and($note)->not->toContain('confirmed as a listed person');
});
