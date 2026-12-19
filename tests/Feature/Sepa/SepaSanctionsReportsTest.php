<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Sepa\DataObjects\OutgoingPayment;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaSanctionsReport;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\LithuanianCalendar;
use App\Domain\Sepa\Services\SanctionsReportPack;
use App\Domain\Sepa\Services\SanctionsReports;
use App\Domain\Sepa\Services\SepaOperatorActions;
use App\Domain\Sepa\Services\SepaPaymentService;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Filament\Admin\Resources\SepaSanctionsReportResource\Pages\ListSepaSanctionsReports;
use App\Models\User;
use App\Notifications\SepaOnCallPage;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\LedgerBalances;

/*
 * Step 4a of the sanctions work (legal review of 2026-12-18, points M4 and
 * S7): every sanctions hold gets a report task with a due time of two
 * Lithuanian working days, the compliance officer records the report and
 * downloads an evidence pack, and the on-call person is paged.
 */

beforeEach(function (): void {
    config([
        'cache.default'                  => 'array',
        'sepa.enabled'                   => true,
        'sepa.transport'                 => 'simulator',
        'sepa.participant_bic'           => 'FINALT21XXX',
        'sepa.bank_code'                 => '12345',
        'sepa.screening.provider'        => 'simulated',
        'sepa.screening.simulated_names' => ['SANCTIONED PERSON', 'BLOCKED COMPANY LTD'],
        'sepa.on_call.email'             => 'oncall@example.test',
        'app.url'                        => 'https://bank.example.test',
    ]);
    $this->officer = User::factory()->create(['email' => 'officer@example.test']);
    $this->officer->assignRole('admin');
    $this->officer->assignRole('compliance_officer');
    Notification::fake();
});

/**
 * @return array{0: User, 1: Account}
 */
function repCustomer(string $name = 'Ona Onaite'): array
{
    $user = User::factory()->create(['name' => $name]);
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    LedgerBalances::seed($account->uuid, 'EUR', 10000);

    return [$user, $account];
}

function repFrozen(User $user, string $amount = '15.00'): SepaPayment
{
    $account = Account::query()->where('user_uuid', $user->uuid)->firstOrFail();
    app(SimulatorTransport::class)->deliverIncoming(
        'SANCTIONED PERSON',
        Iban::fromString('DE89370400440532013000'),
        app(IbanAllocator::class)->forAccount($account),
        $amount,
        null,
        SepaScheme::Sct,
    );
    app(SimulatorTransport::class)->runCycle();

    return SepaPayment::query()->where('user_id', $user->id)->where('status', SepaPaymentStatus::Frozen->value)->latest('id')->firstOrFail();
}

function repHeld(User $user, Account $account): SepaPayment
{
    return app(SepaPaymentService::class)->send($user, new OutgoingPayment(
        accountUuid: $account->uuid,
        creditorName: 'Sanctioned Person',
        creditorIban: 'DE89370400440532013000',
        creditorBic: null,
        amount: '12.50',
        remittanceInfo: null,
        idempotencyKey: 'rep-' . bin2hex(random_bytes(4)),
        scheme: SepaScheme::Sct,
        payeeCheckAccepted: true,
    ));
}

/** @return list<string> */
function repPages(): array
{
    $texts = [];
    Notification::assertSentOnDemand(SepaOnCallPage::class, function (SepaOnCallPage $page, array $channels, AnonymousNotifiable $notifiable) use (&$texts): bool {
        expect($notifiable->routes['mail'] ?? null)->toBe('oncall@example.test');
        $texts[] = $page->text;

        return true;
    });

    return $texts;
}

describe('the Lithuanian calendar', function (): void {
    it('knows the Lithuanian public holidays and nothing else', function (): void {
        foreach (['2026-01-01', '2026-02-16', '2026-03-11', '2026-04-06', '2026-05-01', '2026-06-24', '2026-07-06', '2027-11-01', '2026-11-02', '2026-12-24', '2026-12-25', '2026-12-26', '2026-12-27'] as $day) {
            expect(LithuanianCalendar::isWorkingDay(CarbonImmutable::parse($day . ' 12:00', 'Europe/Vilnius')))->toBeFalse($day);
        }
        // Good Friday is a TARGET holiday but a Lithuanian working day.
        foreach (['2026-04-03', '2026-12-28', '2026-12-31'] as $day) {
            expect(LithuanianCalendar::isWorkingDay(CarbonImmutable::parse($day . ' 12:00', 'Europe/Vilnius')))->toBeTrue($day);
        }
    });

    it('counts the due time to the end of the second working day and escalates on the morning of the last one', function (string $start, string $due, string $escalate): void {
        $from = CarbonImmutable::parse($start, 'Europe/Vilnius');

        expect(LithuanianCalendar::endOfWorkingDay($from, 2)->setTimezone('Europe/Vilnius')->format('Y-m-d H:i:s'))->toBe($due)
            ->and(LithuanianCalendar::morningOfWorkingDay($from, 1)->setTimezone('Europe/Vilnius')->format('Y-m-d H:i'))->toBe($escalate)
            ->and(LithuanianCalendar::endOfWorkingDay($from, 2)->getTimezone()->getName())->toBe('UTC');
    })->with([
        'a Monday'                  => ['2026-12-07 10:00', '2026-12-09 23:59:59', '2026-12-08 09:00'],
        'a Saturday'                => ['2026-12-05 10:00', '2026-12-08 23:59:59', '2026-12-07 09:00'],
        'before the Christmas days' => ['2026-12-23 10:00', '2026-12-29 23:59:59', '2026-12-28 09:00'],
        'late on a Friday'          => ['2026-12-04 23:30', '2026-12-08 23:59:59', '2026-12-07 09:00'],
    ]);
});

describe('opening a report task', function (): void {
    it('opens one task for a frozen incoming payment, from the moment the hold started', function (): void {
        $this->travelTo(Carbon::parse('2026-12-07 08:00:00', 'UTC'));
        [$user] = repCustomer();
        $payment = repFrozen($user);
        $case = SepaException::query()->where('sepa_payment_id', $payment->id)->where('type', 'screening_hit')->sole();

        $this->travel(4)->minutes();
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        $report = SepaSanctionsReport::query()->sole();
        expect($report->kind)->toBe(SepaSanctionsReport::KIND_PAYMENT_HOLD)
            ->and($report->status)->toBe(SepaSanctionsReport::OPEN)
            ->and($report->exception_id)->toBe($case->id)
            ->and($report->sepa_payment_id)->toBe($payment->id)
            ->and($report->user_id)->toBe($user->id)
            ->and($report->started_at->equalTo($case->created_at))->toBeTrue()
            ->and($report->due_at->setTimezone('Europe/Vilnius')->format('Y-m-d H:i:s'))->toBe('2026-12-09 23:59:59')
            ->and($report->amounts_at_start)->toBe([['what' => 'payment', 'asset' => 'EUR', 'amount' => '15.00']]);
    });

    it('opens a task for an outgoing payment held at sending', function (): void {
        [$user, $account] = repCustomer();
        $payment = repHeld($user, $account);
        expect($payment->status)->toBe(SepaPaymentStatus::Held);

        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        expect(SepaSanctionsReport::query()->sole()->sepa_payment_id)->toBe($payment->id);
    });

    it('opens a task for a customer hit and pages the on-call person without naming the customer', function (): void {
        [$user, $account] = repCustomer('Sanctioned Person');
        LedgerBalances::seed($account->uuid, 'EUR', 25000);
        app(CustomerScreening::class)->screen($user);

        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        $report = SepaSanctionsReport::query()->sole();
        expect($report->kind)->toBe(SepaSanctionsReport::KIND_CUSTOMER_HIT)
            ->and($report->user_id)->toBe($user->id)
            ->and($report->sepa_payment_id)->toBeNull()
            ->and($report->amounts_at_start)->toBe([['what' => $account->uuid, 'asset' => 'EUR', 'amount' => '250.00']]);

        $pages = repPages();
        expect($pages)->toHaveCount(1)
            ->and($pages[0])->toContain('A customer matched an entry of the sanctions list')
            ->and($pages[0])->not->toContain('Sanctioned')
            ->and($pages[0])->toContain($report->uuid);
    });

    it('gives money for a confirmed customer one working day and pages at once', function (): void {
        $this->travelTo(Carbon::parse('2026-12-07 08:00:00', 'UTC'));
        [$user, $account] = repCustomer('Sanctioned Person');
        $screening = app(CustomerScreening::class);
        $screening->screen($user);
        $screening->decide($user, 'confirmed', $this->officer, 'Same person as the listed one.');
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        Notification::fake();

        app(SimulatorTransport::class)->deliverIncoming('Some Payer', Iban::fromString('DE89370400440532013000'), app(IbanAllocator::class)->forAccount($account), '30.00', null, SepaScheme::Sct);
        app(SimulatorTransport::class)->runCycle();
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        $credit = SepaSanctionsReport::query()->where('kind', SepaSanctionsReport::KIND_FROZEN_CREDIT)->sole();
        expect($credit->due_at->setTimezone('Europe/Vilnius')->format('Y-m-d H:i:s'))->toBe('2026-12-08 23:59:59')
            ->and($credit->escalated_at)->not->toBeNull()
            ->and(repPages())->toHaveCount(1);
    });

    it('keeps the amounts on the day a customer is confirmed and frozen', function (): void {
        [$user, $account] = repCustomer('Sanctioned Person');
        $screening = app(CustomerScreening::class);
        $screening->screen($user);
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        LedgerBalances::seed($account->uuid, 'EUR', 40000);

        $screening->decide($user, 'confirmed', $this->officer, 'Same person as the listed one.');
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        $report = SepaSanctionsReport::query()->sole();
        expect($report->frozen_at)->not->toBeNull()
            ->and($report->amounts_at_freeze)->toBe([['what' => $account->uuid, 'asset' => 'EUR', 'amount' => '400.00']]);
    });

    it('opens no task for an old case that is closed, but does for an old case still open', function (): void {
        [$user] = repCustomer();
        $frozen = repFrozen($user);
        $old = SepaException::query()->where('sepa_payment_id', $frozen->id)->sole();
        $closed = SepaException::query()->create(['uuid' => (string) Str::uuid(), 'type' => 'screening_hit', 'user_id' => $user->id, 'status' => SepaException::RESOLVED, 'open_marker' => null, 'details' => []]);
        SepaException::query()->whereKey([$old->id, $closed->id])->update(['created_at' => now()->subDays(5)]);

        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        expect(SepaSanctionsReport::query()->pluck('exception_id')->all())->toBe([$old->id]);
    });
});

describe('deadlines', function (): void {
    it('escalates once on the morning of the last working day, and once more when overdue', function (): void {
        $this->travelTo(Carbon::parse('2026-12-07 08:00:00', 'UTC'));
        [$user] = repCustomer();
        repFrozen($user);
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        Notification::assertNothingSent();

        $this->travelTo(Carbon::parse('2026-12-08 06:59:00', 'UTC'));
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        Notification::assertNothingSent();

        $this->travelTo(Carbon::parse('2026-12-08 07:01:00', 'UTC'));
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        $report = SepaSanctionsReport::query()->sole();
        expect($report->escalated_at)->not->toBeNull()
            ->and($report->overdue_at)->toBeNull()
            ->and(repPages())->toHaveCount(1)
            ->and((string) $report->notes)->toContain('The report is due on 9 December 2026 at 23:59 Vilnius time');

        $this->travelTo(Carbon::parse('2026-12-09 22:01:00', 'UTC'));
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        expect($report->refresh()->overdue_at)->not->toBeNull()
            ->and(repPages())->toHaveCount(2);
    });

    it('does not escalate a task that was reported', function (): void {
        $this->travelTo(Carbon::parse('2026-12-07 08:00:00', 'UTC'));
        [$user] = repCustomer();
        repFrozen($user);
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        app(SanctionsReports::class)->record(SepaSanctionsReport::query()->sole(), $this->officer, 'FNTT-2026-118', null);

        $this->travelTo(Carbon::parse('2026-12-10 08:00:00', 'UTC'));
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        Notification::assertSentOnDemandTimes(SepaOnCallPage::class, 0);
    });
});

describe('closing a task', function (): void {
    it('closes by itself when the check found no match and the money was released', function (): void {
        [$user] = repCustomer();
        $payment = repFrozen($user);
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        config(['sepa.four_eyes_required' => false]);
        app(SepaOperatorActions::class)->decide($payment, 'credited', $this->officer, 'The payer is another person with a similar name.');

        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        $report = SepaSanctionsReport::query()->sole();
        expect($report->status)->toBe(SepaSanctionsReport::NOT_NEEDED)
            ->and($report->closed_by)->toBeNull()
            ->and((string) $report->notes)->toContain('The check found no match');
    });

    it('stays open after a release when the setting says every hold is reported', function (): void {
        config(['sepa.reports.close_when_cleared' => false, 'sepa.four_eyes_required' => false]);
        [$user] = repCustomer();
        $payment = repFrozen($user);
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        app(SepaOperatorActions::class)->decide($payment, 'credited', $this->officer, 'The payer is another person with a similar name.');

        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        expect(SepaSanctionsReport::query()->sole()->status)->toBe(SepaSanctionsReport::OPEN);
    });

    it('stays open when a held payment was rejected', function (): void {
        [$user, $account] = repCustomer();
        $payment = repHeld($user, $account);
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        app(SepaOperatorActions::class)->decide($payment, 'rejected', $this->officer, 'The payee is the listed person.');

        $this->artisan('sepa:scan-exceptions')->assertSuccessful();

        expect(SepaSanctionsReport::query()->sole()->status)->toBe(SepaSanctionsReport::OPEN);
    });

    it('records the report with the authority reference, only by the compliance officer', function (): void {
        [$user] = repCustomer();
        repFrozen($user);
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        $report = SepaSanctionsReport::query()->sole();
        $plain = User::factory()->create();
        $plain->assignRole('admin');
        $reports = app(SanctionsReports::class);

        expect(fn () => $reports->record($report, $plain, 'FNTT-1', null))->toThrow(SepaOperatorRefused::class, 'compliance officer')
            ->and(fn () => $reports->record($report, $this->officer, '  ', null))->toThrow(SepaOperatorRefused::class, 'reference');

        $reports->record($report, $this->officer, 'FNTT-2026-118', 'STR-77');

        $report->refresh();
        expect($report->status)->toBe(SepaSanctionsReport::REPORTED)
            ->and($report->authority_reference)->toBe('FNTT-2026-118')
            ->and($report->aml_report_reference)->toBe('STR-77')
            ->and($report->reported_at)->not->toBeNull()
            ->and($report->closed_by)->toBe($this->officer->id)
            ->and(AuditLog::query()->where('action', 'sepa.sanctions_report_recorded')->count())->toBe(1);
    });

    it('closes without a report only with a reason', function (): void {
        [$user] = repCustomer();
        repFrozen($user);
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        $report = SepaSanctionsReport::query()->sole();
        $reports = app(SanctionsReports::class);

        expect(fn () => $reports->close($report, $this->officer, ''))->toThrow(SepaOperatorRefused::class, 'reason');

        $reports->close($report, $this->officer, 'The lawyer confirmed that a hold of a false match is not reported.');
        expect($report->refresh()->status)->toBe(SepaSanctionsReport::NOT_NEEDED)
            ->and(AuditLog::query()->where('action', 'sepa.sanctions_report_closed')->count())->toBe(1);
    });
});

describe('the evidence pack', function (): void {
    it('holds the identity, the list entry, the amounts, the type of funds and the timeline', function (): void {
        [$user] = repCustomer('Ona Onaite');
        $payment = repFrozen($user);
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        $report = SepaSanctionsReport::query()->sole();

        $pack = app(SanctionsReportPack::class)->build($report, $this->officer);

        expect($pack)->toContain('Ona Onaite')
            ->toContain('SANCTIONED PERSON')
            ->toContain('15.00 EUR')
            ->toContain('The funds are an incoming credit transfer that was frozen before it reached the customer\'s balance.')
            ->toContain($payment->end_to_end_id)
            ->toContain('The sanctions case was opened')
            ->and(AuditLog::query()->where('action', 'sepa.sanctions_report_pack')->count())->toBe(1);

        $plain = User::factory()->create();
        $plain->assignRole('admin');
        expect(fn () => app(SanctionsReportPack::class)->build($report, $plain))->toThrow(SepaOperatorRefused::class, 'compliance officer');
    });
});

describe('the admin page and the command', function (): void {
    it('lists open tasks and lets the compliance officer record one', function (): void {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setServingStatus(true);
        [$user] = repCustomer();
        repFrozen($user);
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        $report = SepaSanctionsReport::query()->sole();
        $this->actingAs($this->officer);

        Livewire::test(ListSepaSanctionsReports::class)
            ->assertCanSeeTableRecords([$report])
            ->callTableAction('record', $report, ['authority_reference' => 'FNTT-9', 'aml_report_reference' => ''])
            ->assertNotified('The report is recorded.');

        expect($report->refresh()->authority_reference)->toBe('FNTT-9');
    });

    it('hides the actions from an admin without the compliance officer role', function (): void {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setServingStatus(true);
        [$user] = repCustomer();
        repFrozen($user);
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        $plain = User::factory()->create();
        $plain->assignRole('admin');
        $this->actingAs($plain);

        Livewire::test(ListSepaSanctionsReports::class)
            ->assertTableActionHidden('record', SepaSanctionsReport::query()->sole())
            ->assertTableActionHidden('pack', SepaSanctionsReport::query()->sole());
    });

    it('lists, records and prints a pack from the command line', function (): void {
        [$user] = repCustomer();
        repFrozen($user);
        $this->artisan('sepa:scan-exceptions')->assertSuccessful();
        $report = SepaSanctionsReport::query()->sole();

        $this->artisan('sepa:report', ['action' => 'list'])->expectsOutputToContain($report->uuid)->assertSuccessful();
        $this->artisan('sepa:report', ['action' => 'pack', 'report' => $report->uuid, '--operator-email' => 'officer@example.test'])
            ->expectsOutputToContain('SANCTIONED PERSON')->assertSuccessful();
        $this->artisan('sepa:report', ['action' => 'sent', 'report' => $report->uuid, '--reference' => 'FNTT-5', '--operator-email' => 'officer@example.test'])
            ->assertSuccessful();

        expect($report->refresh()->authority_reference)->toBe('FNTT-5');
    });
});

describe('the on-call address', function (): void {
    it('is checked by the environment check while SEPA is on', function (): void {
        config(['sepa.on_call.email' => '']);

        $this->artisan('ops:verify-env', ['--json' => true])->expectsOutputToContain('SEPA_ON_CALL_EMAIL');
    });
});
