<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\KycVerification;
use App\Domain\Sepa\Jobs\ScreenSepaCustomer;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Screening\EuSanctionsListImporter;
use App\Domain\Sepa\Screening\VerifiedIdentities;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Domain\User\Models\UserProfile;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Customer screening uses the name and birth date of the customer's latest
 * completed identity check, and the display name as a second name without a
 * birth date (legal review of 2026-12-18, point M2). A birth date nobody
 * verified never removes a hit.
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

function idScreenCustomer(string $displayName): User
{
    $user = User::factory()->create(['name' => $displayName]);
    $account = Account::factory()->create(['user_uuid' => $user->uuid]);
    app(IbanAllocator::class)->forAccount($account);

    return $user;
}

function idScreenVerify(User $user, string $first, string $last, ?string $birthDate = null, ?string $nationality = null): KycVerification
{
    return KycVerification::create([
        'user_id'            => $user->id,
        'type'               => KycVerification::TYPE_IDENTITY,
        'status'             => KycVerification::STATUS_COMPLETED,
        'provider'           => 'ondato',
        'provider_reference' => 'idv-' . Str::random(10),
        'target_level'       => 'verified',
        'verification_data'  => [],
        'first_name'         => $first,
        'last_name'          => $last,
        'date_of_birth'      => $birthDate,
        'nationality'        => $nationality,
        'completed_at'       => now(),
    ]);
}

it('reads the name, birth date and nationality of the latest completed identity check', function (): void {
    $user = User::factory()->create(['name' => 'Display Only']);
    idScreenVerify($user, 'Old', 'Name', '1980-01-01');
    $this->travel(1)->minutes();
    idScreenVerify($user, 'Ona', 'Onaitė', '1991-03-04', 'LT');
    KycVerification::create([
        'user_id'    => $user->id, 'type' => KycVerification::TYPE_IDENTITY, 'status' => KycVerification::STATUS_FAILED,
        'provider'   => 'ondato', 'provider_reference' => 'idv-failed', 'target_level' => 'verified', 'verification_data' => [],
        'first_name' => 'Failed', 'last_name' => 'Check', 'completed_at' => now()->addMinute(),
    ]);

    $identity = app(VerifiedIdentities::class)->forUser($user);

    expect($identity?->fullName())->toBe('Ona Onaitė')
        ->and($identity?->birthDate)->toBe('1991-03-04')
        ->and($identity?->nationality)->toBe('LT')
        ->and(app(VerifiedIdentities::class)->forUser(User::factory()->create()))->toBeNull();
});

it('blocks a customer whose verified name is listed, whatever display name they chose', function (): void {
    $user = idScreenCustomer('Friendly Nickname');
    idScreenVerify($user, 'Sanctioned', 'Person');

    $row = app(CustomerScreening::class)->screen($user);

    expect($row->status)->toBe(SepaCustomerScreening::HIT)
        ->and($row->subject_source)->toBe('identity');
    $case = SepaException::query()->where('type', 'customer_screening_hit')->sole();
    expect($case->details['name'])->toBe('Sanctioned Person')
        ->and($case->details['name_source'])->toBe('identity');
});

it('still screens the display name, as a possible alias', function (): void {
    $user = idScreenCustomer('Sanctioned Person');
    idScreenVerify($user, 'Ona', 'Onaitė');

    $row = app(CustomerScreening::class)->screen($user);

    expect($row->status)->toBe(SepaCustomerScreening::HIT)
        ->and($row->subject_source)->toBe('display');
});

it('lets only a verified birth date rule out a listed person, never one the customer typed', function (): void {
    config(['sepa.screening.provider' => 'eu']);
    app(EuSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));

    $typed = idScreenCustomer('Ivan Testovich Petrenko');
    UserProfile::query()->create(['user_id' => $typed->id, 'email' => $typed->email, 'date_of_birth' => '1990-02-02']);

    $verified = idScreenCustomer('Someone Else');
    idScreenVerify($verified, 'Ivan Testovich', 'Petrenko', '1990-02-02');

    $verifiedSame = idScreenCustomer('Someone Else');
    idScreenVerify($verifiedSame, 'Ivan Testovich', 'Petrenko', '1970-05-14');

    $screening = app(CustomerScreening::class);

    expect($screening->status($typed))->toBe(CustomerScreening::BLOCKED)
        ->and($screening->status($verified))->toBe(CustomerScreening::CLEAR)
        ->and($screening->status($verifiedSame))->toBe(CustomerScreening::BLOCKED);
});

it('clears a hit for the subject that hit, and the clearance stays tied to that name', function (): void {
    $user = idScreenCustomer('Friendly Nickname');
    idScreenVerify($user, 'Sanctioned', 'Person', '1990-01-01');
    $screening = app(CustomerScreening::class);
    $screening->screen($user);

    $screening->decide($user, 'cleared', $this->admin, 'Another person: born 1990, the listed one in 1960.');

    expect($screening->status($user))->toBe(CustomerScreening::CLEAR);

    // A rename keeps the identity clearance; the new display name is screened too.
    $user->forceFill(['name' => 'Another Nickname'])->save();
    expect($screening->screen($user)->status)->toBe(SepaCustomerScreening::CLEAR);
});

it('screens a customer again when their display name changes or an identity check is completed', function (): void {
    Queue::fake();
    $user = idScreenCustomer('Ona Onaitė');
    $outsider = User::factory()->create(['name' => 'No Iban']);

    $user->forceFill(['name' => 'Sanctioned Person'])->save();
    Queue::assertPushed(ScreenSepaCustomer::class, fn (ScreenSepaCustomer $job): bool => $job->userId === $user->id);

    Queue::fake();
    idScreenVerify($user, 'Ona', 'Onaitė');
    Queue::assertPushed(ScreenSepaCustomer::class, 1);

    Queue::fake();
    $outsider->forceFill(['name' => 'Sanctioned Person'])->save();
    idScreenVerify($outsider, 'Sanctioned', 'Person');
    $user->forceFill(['email_verified_at' => now()])->save();
    Queue::assertNothingPushed();
});

it('screens the customer when the queued job runs', function (): void {
    $user = idScreenCustomer('Ona Onaitė');
    idScreenVerify($user, 'Sanctioned', 'Person');

    $job = unserialize(serialize(new ScreenSepaCustomer($user->id)));
    assert($job instanceof ScreenSepaCustomer);
    $job->handle(app(CustomerScreening::class));

    expect(SepaCustomerScreening::query()->where('user_id', $user->id)->value('status'))->toBe(SepaCustomerScreening::HIT);
});

it('queues no screening while SEPA is off', function (): void {
    $user = idScreenCustomer('Ona Onaitė');
    config(['sepa.enabled' => false]);
    Queue::fake();

    $user->forceFill(['name' => 'Sanctioned Person'])->save();

    Queue::assertNothingPushed();
});

describe('after the final review', function (): void {
    it('opens a new case when the other name still hits after one name was cleared', function (): void {
        // Both names hit the same list entry.
        Queue::fake();
        $user = idScreenCustomer('Mr Sanctioned Person');
        idScreenVerify($user, 'Sanctioned Person', 'Junior');
        $screening = app(CustomerScreening::class);
        $screening->screen($user);

        $screening->decide($user, 'cleared', $this->admin, 'The verified person is not the listed one.');

        expect($screening->status($user))->toBe(CustomerScreening::BLOCKED)
            ->and(SepaException::query()->where('type', 'customer_screening_hit')->where('status', SepaException::OPEN)->count())->toBe(1);
    });

    it('clears the name the case shows, and opens a new case when another name still hits', function (): void {
        Queue::fake();
        $user = idScreenCustomer('Sanctioned Person');
        $screening = app(CustomerScreening::class);
        $screening->screen($user);

        // Renamed to another name that hits the same list entry; the queued
        // screening runs. The case keeps the name it was opened for.
        $user->forceFill(['name' => 'Sanctioned Person The Real One'])->save();
        $screening->screen($user);
        expect(SepaException::query()->where('type', 'customer_screening_hit')->sole()->details['name'])->toBe('Sanctioned Person');

        $screening->decide($user, 'cleared', $this->admin, 'Checked the person named in the case.');

        $open = SepaException::query()->where('type', 'customer_screening_hit')->where('status', SepaException::OPEN)->sole();
        expect(App\Domain\Sepa\Models\SepaScreeningClearance::query()->sole()->subject_name)->toBe('Sanctioned Person')
            ->and($screening->status($user))->toBe(CustomerScreening::BLOCKED)
            ->and($open->details['name'])->toBe('Sanctioned Person The Real One');
    });

    it('never clears the verified identity on a case that showed only the display name', function (): void {
        Queue::fake();
        $user = idScreenCustomer('Sanctioned Person Alias');
        $screening = app(CustomerScreening::class);
        $screening->screen($user);

        // The identity check completes with a name that hits the same entry.
        idScreenVerify($user, 'Sanctioned', 'Person', '1970-01-01');
        $screening->screen($user);

        $screening->decide($user, 'cleared', $this->admin, 'The display name belongs to another person.');

        $clearance = App\Domain\Sepa\Models\SepaScreeningClearance::query()->sole();
        $open = SepaException::query()->where('type', 'customer_screening_hit')->where('status', SepaException::OPEN)->sole();
        expect($clearance->subject_name)->toBe('Sanctioned Person Alias')
            ->and($screening->status($user))->toBe(CustomerScreening::BLOCKED)
            ->and($open->details['name_source'])->toBe(CustomerScreening::SOURCE_IDENTITY)
            ->and($open->details['birth_date_verified'])->toBeTrue();
    });

    it('screens again at once when the identity check behind a clear result is withdrawn', function (): void {
        config(['sepa.screening.provider' => 'eu']);
        app(EuSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));
        $user = idScreenCustomer('Someone Else');
        $check = idScreenVerify($user, 'Ivan Testovich', 'Petrenko', '1990-02-02');
        $screening = app(CustomerScreening::class);
        expect($screening->status($user))->toBe(CustomerScreening::CLEAR);

        // Ondato rejects the check with a plain update, which fires no events.
        KycVerification::query()->whereKey($check->id)->update(['status' => KycVerification::STATUS_FAILED]);
        $user->forceFill(['name' => 'Ivan Testovich Petrenko'])->saveQuietly();

        expect($screening->status($user))->toBe(CustomerScreening::BLOCKED);
    });

    it('trusts identity checks only from the configured providers', function (): void {
        $user = idScreenCustomer('Friendly Nickname');
        $check = idScreenVerify($user, 'Sanctioned', 'Person');
        $check->forceFill(['provider' => 'manual'])->save();

        expect(app(VerifiedIdentities::class)->forUser($user))->toBeNull();
    });

    it('skips a display name that has no letters when a verified identity exists', function (): void {
        config(['sepa.screening.provider' => 'eu']);
        app(EuSanctionsListImporter::class)->importFile(base_path('tests/Fixtures/sepa/eu-fsf-sample.xml'));
        $user = idScreenCustomer('...');
        idScreenVerify($user, 'Ona', 'Onaitė');

        expect(app(CustomerScreening::class)->status($user))->toBe(CustomerScreening::CLEAR);
    });
});
