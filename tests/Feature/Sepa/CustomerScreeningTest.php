<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Screening\EuSanctionsListImporter;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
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
