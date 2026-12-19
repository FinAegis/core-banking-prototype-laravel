<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaPaymentStatus;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Models\SepaSanctionsName;
use App\Domain\Sepa\Screening\EuSanctionsListImporter;
use App\Domain\Sepa\Screening\SanctionsListsScreening;
use App\Domain\Sepa\Screening\ScreeningGate;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Transport\SimulatorTransport;
use App\Domain\Sepa\ValueObjects\Iban;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LedgerBalances;

/*
 * The "eu" provider checks the other party against the imported EU
 * consolidated sanctions list. A similar name counts as a hit (owner,
 * 2026-12-11). No list, a stale list or an empty name answer "unavailable".
 */

beforeEach(function (): void {
    // CI runs on Redis: keys from earlier tests (the cached names, the hourly
    // log guard) would leak in.
    config([
        'cache.default'                   => 'array',
        'sepa.enabled'                    => true,
        'sepa.transport'                  => 'simulator',
        'sepa.participant_bic'            => 'FINALT21XXX',
        'sepa.bank_code'                  => '12345',
        'sepa.screening.provider'         => 'eu',
        'sepa.screening.eu.min_entities'  => 1,
        'sepa.screening.eu.max_age_hours' => 48,
    ]);
    app(EuSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));
});

function euScreen(string $name): ScreeningResult
{
    return app(SanctionsListsScreening::class)->screen(new ScreeningSubject('incoming', $name, 'DE89370400440532013000', 4000, null));
}

it('hits a listed name in another order and with accents', function (): void {
    $result = euScreen('Petrenko, Ivan Testovič');

    expect($result->outcome)->toBe(ScreeningResult::HIT)
        ->and($result->listName)->toBe('EU consolidated sanctions list')
        ->and($result->matchedName)->toEndWith('(EU.9001.01)');
});

it('does not hit a person whose birth date rules out every listed one', function (): void {
    $subject = fn (?string $birthDate): ScreeningResult => app(SanctionsListsScreening::class)->screen(
        new ScreeningSubject('customer', 'Ivan Testovich Petrenko', '', 0, null, $birthDate),
    );

    expect($subject('1980-01-01')->outcome)->toBe(ScreeningResult::CLEAR)
        ->and($subject('1970-05-14')->outcome)->toBe(ScreeningResult::HIT)
        ->and($subject('1971-09-30')->outcome)->toBe(ScreeningResult::HIT)
        ->and($subject(null)->outcome)->toBe(ScreeningResult::HIT);
});

it('hits a similar spelling and a company name with its legal form', function (): void {
    expect(euScreen('Gretchen Mullerstien')->outcome)->toBe(ScreeningResult::HIT)
        ->and(euScreen('EXAMPLEWORKS TRADING LIMITED LLC')->outcome)->toBe(ScreeningResult::HIT)
        ->and(euScreen('Ivan Petrenko')->outcome)->toBe(ScreeningResult::HIT);
});

it('clears a name that is not on the list', function (): void {
    expect(euScreen('Ona Onaite')->outcome)->toBe(ScreeningResult::CLEAR)
        ->and(euScreen('Vanya Smith')->outcome)->toBe(ScreeningResult::CLEAR);
});

it('answers unavailable without an active list', function (): void {
    SepaSanctionsName::query()->delete();
    SepaSanctionsList::query()->delete();

    expect(euScreen('Ona Onaite')->outcome)->toBe(ScreeningResult::UNAVAILABLE);
});

it('answers unavailable when the list was not checked for more than 48 hours', function (): void {
    $this->travel(47)->hours();
    expect(euScreen('Ona Onaite')->outcome)->toBe(ScreeningResult::CLEAR);

    $this->travel(2)->hours();
    expect(euScreen('Ona Onaite')->outcome)->toBe(ScreeningResult::UNAVAILABLE);
});

it('answers unavailable for a name with no letters', function (string $name): void {
    expect(euScreen($name)->outcome)->toBe(ScreeningResult::UNAVAILABLE);
})->with(['empty' => [''], 'punctuation' => ['- . -']]);

it('freezes an incoming payment from a listed name through the real binding', function (): void {
    $user = User::factory()->create(['name' => 'Ona Onaite']);
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    LedgerBalances::seed($account->uuid, 'EUR', 10000);

    $endToEndId = app(SimulatorTransport::class)->deliverIncoming(
        'Ivan Testovich Petrenko',
        Iban::fromString('DE89370400440532013000'),
        app(IbanAllocator::class)->forAccount($account),
        '40.00',
        'Rent',
    );
    app(SimulatorTransport::class)->runCycle();

    $payment = SepaPayment::query()->where('direction', SepaDirection::Incoming->value)->where('end_to_end_id', $endToEndId)->firstOrFail();
    expect($payment->status)->toBe(SepaPaymentStatus::Frozen)
        ->and(Account::query()->where('uuid', $account->uuid)->firstOrFail()->getBalance('EUR'))->toBe(10000)
        ->and(SepaException::query()->where('type', 'screening_hit')->count())->toBe(1);
});

it('holds an outgoing payment to a listed name through the real binding', function (): void {
    $user = User::factory()->create(['name' => 'Ona Onaite']);
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    LedgerBalances::seed($account->uuid, 'EUR', 10000);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->postJson('/api/v1/sepa/payments', [
        'account_uuid'  => $account->uuid,
        'creditor_name' => 'Exampleworks Trading Ltd',
        'creditor_iban' => 'DE89370400440532013000',
        'amount'        => '12.50',
    ], ['Idempotency-Key' => 'sepa-eu-screen-key-01'])
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'held');

    expect(SepaPayment::query()->sole()->metadata['screening_hit']['entity_key'] ?? null)->toBe('eu:9002')
        ->and(SepaException::query()->sole()->details)->toMatchArray(['list' => 'EU consolidated sanctions list']);
});

it('answers within the time limit for a list of the real size', function (): void {
    $list = SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU);
    assert($list instanceof SepaSanctionsList);
    $rows = [];
    for ($i = 0; $i < 32000; $i++) {
        // Words of five to nine letters, so every word comparison really runs.
        $name = strtoupper(substr(md5('a' . $i), 0, 5 + $i % 5) . ' ' . substr(md5('b' . $i), 0, 6 + $i % 4) . ' ' . substr(md5('c' . $i), 0, 7));
        $name = (string) preg_replace('/[0-9]/', 'K', $name);
        $rows[] = [
            'list_id'      => $list->id,
            'entity_id'    => (string) (100000 + $i),
            'eu_reference' => 'EU.T.' . $i,
            'subject_type' => 'person',
            'whole_name'   => $name,
            'normalised'   => $name,
            'strong'       => $i % 3 !== 0,
        ];
    }
    foreach (array_chunk($rows, 1000) as $chunk) {
        SepaSanctionsName::query()->insert($chunk);
    }

    foreach (['cold', 'warm'] as $round) {
        $started = hrtime(true);
        $result = app(ScreeningGate::class)->check(new ScreeningSubject('incoming', 'Kazimieras Petrauskas Jonaitis', 'DE89370400440532013000', 4000, null));
        $elapsedMs = (hrtime(true) - $started) / 1_000_000;

        expect($result->outcome)->toBe(ScreeningResult::CLEAR, "{$round} check")
            ->and($elapsedMs)->toBeLessThan($round === 'warm' ? 300.0 : 1500.0);
    }
});

it('tells the operator once an hour when screening stops because the list is stale', function (): void {
    $log = Log::spy();
    $this->travel(49)->hours();

    euScreen('Ona Onaite');
    euScreen('Ona Onaite');

    $log->shouldHaveReceived('critical')->once();
});
