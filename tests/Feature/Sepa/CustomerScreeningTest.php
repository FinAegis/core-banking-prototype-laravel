<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Screening\EuSanctionsListImporter;
use App\Domain\Sepa\Screening\ScreeningClearances;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Domain\User\Models\UserProfile;
use App\Models\User;

/*
 * Our own SEPA customers are checked against the list right after every list
 * change and at least once a day (Regulation (EU) No 260/2012, Article 5d(1)).
 * A listed customer is blocked until an operator clears them.
 */

beforeEach(function (): void {
    config([
        'cache.default'                   => 'array',
        'sepa.enabled'                    => true,
        'sepa.transport'                  => 'simulator',
        'sepa.participant_bic'            => 'FINALT21XXX',
        'sepa.bank_code'                  => '12345',
        'sepa.screening.provider'         => 'simulated',
        'sepa.screening.simulated_names'  => ['SANCTIONED PERSON'],
        'sepa.screening.eu.min_entities'  => 1,
        'sepa.screening.eu.max_age_hours' => 48,
    ]);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
});

function sepaCustomer(string $name, bool $withIban = true): User
{
    $user = User::factory()->create(['name' => $name]);
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    if ($withIban) {
        app(IbanAllocator::class)->forAccount($account);
    }

    return $user;
}

it('stores a clear result for a customer who is not on the list', function (): void {
    $user = sepaCustomer('Ona Jonaityte');

    expect(app(CustomerScreening::class)->status($user))->toBe(CustomerScreening::CLEAR);

    $row = SepaCustomerScreening::query()->where('user_id', $user->id)->firstOrFail();
    expect($row->status)->toBe('clear')
        ->and($row->list_ref)->toStartWith('simulated:')
        ->and($row->checked_at)->not->toBeNull();
});

it('blocks a listed customer and opens one case however often it is checked', function (): void {
    $user = sepaCustomer('Sanctioned Person');
    $screening = app(CustomerScreening::class);

    $screening->screen($user);
    $screening->screen($user);

    expect($screening->status($user))->toBe(CustomerScreening::BLOCKED);

    $cases = SepaException::query()->where('type', 'customer_screening_hit')->get();
    expect($cases)->toHaveCount(1)
        ->and($cases->first()?->details['user_id'] ?? null)->toBe($user->id)
        ->and($cases->first()?->details['matched_name'] ?? null)->toBe('SANCTIONED PERSON');
});

it('answers unavailable without a list, never clear, and keeps an earlier hit', function (): void {
    $clean = sepaCustomer('Ona Jonaityte');
    $listed = sepaCustomer('Sanctioned Person');
    $screening = app(CustomerScreening::class);
    $screening->screen($listed);

    config(['sepa.screening.provider' => 'eu']);

    expect($screening->status($clean))->toBe(CustomerScreening::UNAVAILABLE)
        ->and($screening->status($listed))->toBe(CustomerScreening::BLOCKED)
        ->and(SepaCustomerScreening::query()->where('user_id', $listed->id)->value('status'))->toBe('hit');
});

it('checks again when the stored result is older than a day or from another list', function (): void {
    $user = sepaCustomer('Petras Petraitis');
    $screening = app(CustomerScreening::class);
    expect($screening->status($user))->toBe(CustomerScreening::CLEAR);

    // Another list: the customer is now on it.
    config(['sepa.screening.simulated_names' => ['SANCTIONED PERSON', 'PETRAS PETRAITIS']]);
    expect($screening->status($user))->toBe(CustomerScreening::BLOCKED);

    // A day later on the first list again: checked again, clear.
    config(['sepa.screening.simulated_names' => ['SANCTIONED PERSON']]);
    SepaCustomerScreening::query()->where('user_id', $user->id)->update(['status' => 'clear', 'checked_at' => now()->subHours(25), 'list_ref' => app(CustomerScreening::class)->listRef()]);
    $before = SepaCustomerScreening::query()->where('user_id', $user->id)->value('checked_at');

    expect($screening->status($user))->toBe(CustomerScreening::CLEAR)
        ->and(SepaCustomerScreening::query()->where('user_id', $user->id)->value('checked_at'))->not->toBe($before);
});

it('keeps a confirmed customer blocked after a clean check', function (): void {
    $user = sepaCustomer('Sanctioned Person');
    $screening = app(CustomerScreening::class);
    $screening->screen($user);

    $screening->decide($user, 'confirmed', $this->admin, 'Same person as the listed one. Reported to the authority.');
    config(['sepa.screening.simulated_names' => ['SOMEBODY ELSE']]);
    $screening->screen($user);

    expect($screening->status($user))->toBe(CustomerScreening::BLOCKED)
        ->and(SepaException::query()->where('type', 'customer_screening_hit')->value('status'))->toBe(SepaException::OPEN);
});

it('unblocks a cleared customer until their name changes', function (): void {
    $user = sepaCustomer('Sanctioned Person');
    $screening = app(CustomerScreening::class);
    $screening->screen($user);

    $screening->decide($user, 'cleared', $this->admin, 'Another person: born 1990, the listed one in 1960.');

    expect($screening->status($user))->toBe(CustomerScreening::CLEAR)
        ->and(SepaScreeningClearance::query()->where('kind', 'customer')->value('entity_key'))->toBe('simulated:SANCTIONED PERSON')
        ->and(SepaException::query()->where('type', 'customer_screening_hit')->value('status'))->toBe(SepaException::RESOLVED);

    $user->forceFill(['name' => 'Sanctioned Person Senior'])->save();
    expect($screening->screen($user)->status)->toBe('hit');
});

it('lets a listed person pass whose birth date is another', function (): void {
    config(['sepa.screening.provider' => 'eu']);
    app(EuSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));
    $other = sepaCustomer('Ivan Testovich Petrenko');
    UserProfile::query()->create(['user_id' => $other->id, 'email' => $other->email, 'date_of_birth' => '1990-02-02']);
    $same = sepaCustomer('Ivan Testovich Petrenko');
    UserProfile::query()->create(['user_id' => $same->id, 'email' => $same->email, 'date_of_birth' => '1970-05-14']);
    $unknown = sepaCustomer('Ivan Testovich Petrenko');

    $screening = app(CustomerScreening::class);

    expect($screening->status($other))->toBe(CustomerScreening::CLEAR)
        ->and($screening->status($same))->toBe(CustomerScreening::BLOCKED)
        ->and($screening->status($unknown))->toBe(CustomerScreening::BLOCKED);
});

it('refuses a decision from someone who is not an admin, or without a note', function (): void {
    $user = sepaCustomer('Sanctioned Person');
    $screening = app(CustomerScreening::class);
    $screening->screen($user);

    expect(fn () => $screening->decide($user, 'cleared', User::factory()->create(), 'Checked.'))->toThrow(App\Domain\Sepa\Exceptions\SepaOperatorRefused::class)
        ->and(fn () => $screening->decide($user, 'cleared', $this->admin, ' '))->toThrow(App\Domain\Sepa\Exceptions\SepaOperatorRefused::class)
        ->and(fn () => $screening->decide(sepaCustomer('Ona Jonaityte'), 'cleared', $this->admin, 'Checked.'))->toThrow(App\Domain\Sepa\Exceptions\SepaOperatorRefused::class);

    expect($screening->status($user))->toBe(CustomerScreening::BLOCKED);
});

it('screens every customer with a SEPA IBAN on the schedule, and nobody else', function (): void {
    $listed = sepaCustomer('Sanctioned Person');
    $clean = sepaCustomer('Ona Jonaityte');
    $noIban = sepaCustomer('Sanctioned Person', withIban: false);

    $this->artisan('sepa:screen-customers')->assertSuccessful();

    expect(SepaCustomerScreening::query()->where('user_id', $listed->id)->value('status'))->toBe('hit')
        ->and(SepaCustomerScreening::query()->where('user_id', $clean->id)->value('status'))->toBe('clear')
        ->and(SepaCustomerScreening::query()->where('user_id', $noIban->id)->exists())->toBeFalse();
});

it('does nothing on the schedule while SEPA is off', function (): void {
    sepaCustomer('Sanctioned Person');
    config(['sepa.enabled' => false]);

    $this->artisan('sepa:screen-customers')->assertSuccessful();

    expect(SepaCustomerScreening::query()->count())->toBe(0);
});

it('screens the customers right after a changed list is imported', function (): void {
    config(['sepa.screening.provider' => 'eu']);
    $user = sepaCustomer('Ivan Testovich Petrenko');

    $this->artisan('sepa:sanctions-import', ['--file' => base_path('tests/Fixtures/sepa/eu-fsf-sample.xml')])->assertSuccessful();

    expect(SepaCustomerScreening::query()->where('user_id', $user->id)->value('status'))->toBe('hit');
});

it('decides a hit from the command line', function (): void {
    $user = sepaCustomer('Sanctioned Person');
    app(CustomerScreening::class)->screen($user);

    $this->artisan('sepa:customer-hit', [
        'user'             => $user->uuid,
        'decision'         => 'cleared',
        '--note'           => 'Another person: other birth date.',
        '--operator-email' => $this->admin->email,
    ])->assertSuccessful();

    expect(app(CustomerScreening::class)->status($user))->toBe(CustomerScreening::CLEAR);
});

it('keeps a listed customer blocked while their case is open, even after a rename', function (): void {
    $user = sepaCustomer('Sanctioned Person');
    $screening = app(CustomerScreening::class);
    $screening->screen($user);

    $user->forceFill(['name' => 'Jane Doe'])->save();

    expect($screening->screen($user)->status)->toBe('hit')
        ->and($screening->status($user))->toBe(CustomerScreening::BLOCKED);
});

it('stops a customer with a fresh clear result once the EU list is out of date', function (): void {
    config(['sepa.screening.provider' => 'eu']);
    app(EuSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));
    $user = sepaCustomer('Ona Jonaityte');
    $screening = app(CustomerScreening::class);
    expect($screening->status($user))->toBe(CustomerScreening::CLEAR);

    SepaSanctionsList::query()->update(['checked_at' => now()->subHours(49)]);

    expect($screening->status($user))->toBe(CustomerScreening::UNAVAILABLE);
});

it('stores the first result of a customer once when two checks race', function (): void {
    $user = sepaCustomer('Sanctioned Person');

    // Another check stores this customer's first result while this one runs.
    $raced = false;
    SepaCustomerScreening::creating(function (SepaCustomerScreening $row) use ($user, &$raced): void {
        if (! $raced && (int) $row->user_id === (int) $user->id) {
            $raced = true;
            SepaCustomerScreening::query()->insert(['user_id' => $user->id, 'status' => 'clear', 'checked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    $row = app(CustomerScreening::class)->screen($user);

    expect($raced)->toBeTrue()
        ->and($row->status)->toBe('hit')
        ->and(SepaCustomerScreening::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(SepaCustomerScreening::query()->where('user_id', $user->id)->value('status'))->toBe('hit')
        ->and(SepaException::query()->where('type', 'customer_screening_hit')->count())->toBe(1);
});

it('opens no second case when another check of the first result already opened one', function (): void {
    $user = sepaCustomer('Sanctioned Person');

    // Another check stored this customer's first hit and opened its case,
    // but has not yet linked the case to the stored result.
    $raced = null;
    SepaCustomerScreening::creating(function (SepaCustomerScreening $row) use ($user, &$raced): void {
        if ($raced === null && (int) $row->user_id === (int) $user->id) {
            SepaCustomerScreening::query()->insert(['user_id' => $user->id, 'status' => 'hit', 'entity_key' => 'simulated:SANCTIONED PERSON', 'checked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $raced = app(SepaExceptionQueue::class)->open('customer_screening_hit', null, ['user_id' => $user->id, 'entity_key' => 'simulated:SANCTIONED PERSON']);
        }
    });

    $row = app(CustomerScreening::class)->screen($user);

    expect($raced)->toBeInstanceOf(SepaException::class)
        ->and(SepaException::query()->where('type', 'customer_screening_hit')->count())->toBe(1)
        ->and($row->case_uuid)->toBe($raced?->uuid)
        ->and(app(CustomerScreening::class)->status($user))->toBe(CustomerScreening::BLOCKED);
});

it('checks the customer again at once when a clearance is revoked after a rename that keeps the cleared name', function (string $rename): void {
    $user = sepaCustomer('Sanctioned Person ' . str_repeat('Longname ', 25));
    $screening = app(CustomerScreening::class);
    $screening->screen($user);
    $screening->decide($user, 'cleared', $this->admin, 'Another person: other birth date.');

    // The same name for the list check, written another way.
    $user->update(['name' => $rename === 'case and spaces' ? '  sanctioned   PERSON ' . str_repeat('LONGNAME  ', 25) : $user->name]);
    $screening->screen($user);
    expect($screening->status($user))->toBe(CustomerScreening::CLEAR);

    $screening->revokeClearance(SepaScreeningClearance::query()->sole(), $this->admin, 'The birth date in the profile was wrong.');

    expect(SepaCustomerScreening::query()->where('user_id', $user->id)->value('status'))->toBe('hit')
        ->and($screening->status($user))->toBe(CustomerScreening::BLOCKED);
})->with([
    'a name longer than the stored one' => ['unchanged'],
    'case and spaces'                   => ['case and spaces'],
]);

it('keeps the hit details of a confirmed customer whatever later checks say', function (array $listed, int $newCases): void {
    $user = sepaCustomer('Sanctioned Person');
    $screening = app(CustomerScreening::class);
    $screening->screen($user);
    $screening->decide($user, 'confirmed', $this->admin, 'Same person as the listed one. Reported to the authority.');
    // Closed by the operator once the report was made.
    app(SepaExceptionQueue::class)->resolve(SepaException::query()->where('type', 'customer_screening_hit')->sole(), $this->admin, 'Reported.');

    config(['sepa.screening.simulated_names' => $listed]);
    $screening->screen($user);
    $screening->screen($user);

    $row = SepaCustomerScreening::query()->where('user_id', $user->id)->sole();
    expect($row->status)->toBe('hit')
        ->and($row->entity_key)->toBe('simulated:SANCTIONED PERSON')
        ->and($row->matched_name)->toBe('SANCTIONED PERSON')
        ->and($row->list_name)->toBe('simulated')
        ->and($row->confirmed_at)->not->toBeNull()
        ->and($screening->status($user))->toBe(CustomerScreening::BLOCKED)
        // A hit of another list entry gets one case of its own.
        ->and(SepaException::query()->where('type', 'customer_screening_hit')->where('status', SepaException::OPEN)->count())->toBe($newCases);
})->with([
    'a clean check'          => [['SOMEBODY ELSE'], 0],
    'a hit of another entry' => [['PERSON'], 1],
]);

it('revokes a clearance from the command line with an audit row, and checks the customer again at once', function (): void {
    $user = sepaCustomer('Sanctioned Person');
    $screening = app(CustomerScreening::class);
    $screening->screen($user);
    $screening->decide($user, 'cleared', $this->admin, 'Another person: other birth date.');
    expect($screening->status($user))->toBe(CustomerScreening::CLEAR);
    $clearance = SepaScreeningClearance::query()->sole();

    $this->artisan('sepa:revoke-clearance', ['--list' => true])
        ->expectsOutputToContain('simulated:SANCTIONED PERSON')
        ->assertSuccessful();

    $this->artisan('sepa:revoke-clearance', [
        'clearance'        => $clearance->id,
        '--note'           => 'The birth date in the profile was wrong.',
        '--operator-email' => $this->admin->email,
    ])->assertSuccessful();

    $audit = AuditLog::query()->where('action', 'sepa.screening_clearance_revoked')->sole();
    expect($clearance->refresh()->revoked_at)->not->toBeNull()
        ->and($audit->metadata)->toMatchArray(['clearance_id' => $clearance->id, 'kind' => 'customer', 'entity_key' => 'simulated:SANCTIONED PERSON', 'note' => 'The birth date in the profile was wrong.', 'operator_id' => $this->admin->id])
        ->and(SepaCustomerScreening::query()->where('user_id', $user->id)->value('status'))->toBe('hit')
        ->and($screening->status($user))->toBe(CustomerScreening::BLOCKED);
});

it('refuses to revoke a clearance without an admin or a note, and revokes it only once', function (): void {
    $clearance = app(ScreeningClearances::class)->add(
        ScreeningClearances::COUNTERPARTY,
        ScreeningClearances::counterpartyKey('DE89370400440532013000', 'Sanctioned Person'),
        'Sanctioned Person',
        'simulated:SANCTIONED PERSON',
        'SANCTIONED PERSON',
        'Checked.',
        $this->admin,
    );
    $customer = User::factory()->create();

    $this->artisan('sepa:revoke-clearance', ['clearance' => $clearance->id, '--note' => 'Wrong.'])->assertFailed();
    $this->artisan('sepa:revoke-clearance', ['clearance' => $clearance->id, '--note' => 'Wrong.', '--operator-email' => $customer->email])->assertFailed();
    $this->artisan('sepa:revoke-clearance', ['clearance' => $clearance->id, '--operator-email' => $this->admin->email])->assertFailed();
    expect($clearance->refresh()->revoked_at)->toBeNull();

    $this->artisan('sepa:revoke-clearance', ['clearance' => $clearance->id, '--note' => 'Wrong.', '--operator-email' => $this->admin->email])->assertSuccessful();
    $this->artisan('sepa:revoke-clearance', ['clearance' => $clearance->id, '--note' => 'Again.', '--operator-email' => $this->admin->email])
        ->expectsOutputToContain('already revoked')
        ->assertFailed();

    expect(AuditLog::query()->where('action', 'sepa.screening_clearance_revoked')->count())->toBe(1)
        ->and(app(ScreeningClearances::class)->keysFor(ScreeningClearances::counterpartyKey('DE89370400440532013000', 'Sanctioned Person')))->toBe([]);
});
