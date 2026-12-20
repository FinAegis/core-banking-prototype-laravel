<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaAccountIban;
use App\Domain\Sepa\Models\SepaBusinessPerson;
use App\Domain\Sepa\Models\SepaBusinessProfile;
use App\Domain\Sepa\Screening\SanctionsNameNormaliser;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The details of business customers that SEPA screening checks: the company
 * and its beneficial owners, managers and representatives (legal review of
 * 2026-12-18, point M5). The business customer is the owner of a team with
 * is_business_organization; screening checks these details with the owner,
 * so a hit on any of them is a hit on the customer. Operators enter and
 * check the details from the company register and the documents the
 * business gives them.
 */
final class SepaBusinessCustomers
{
    public function __construct(private readonly CustomerScreening $screening)
    {
    }

    /**
     * The business organisations this user owns.
     *
     * @return Collection<int, Team>
     */
    public static function ownedBy(User $user): Collection
    {
        return Team::query()->where('user_id', $user->id)->where('is_business_organization', true)->orderBy('id')->get();
    }

    /**
     * The business organisations of other owners in which this user holds an
     * account with a SEPA IBAN. Their money is the business's money.
     *
     * @return Collection<int, Team>
     */
    public static function withAccountsOf(User $user): Collection
    {
        $teams = Account::query()->withoutGlobalScopes()
            ->where('user_uuid', $user->uuid)
            ->whereNotNull('team_id')
            ->whereIn('uuid', SepaAccountIban::query()->select('account_uuid'))
            ->pluck('team_id');

        return Team::query()->whereIn('id', $teams)->where('is_business_organization', true)->where('user_id', '!=', $user->id)->orderBy('id')->get();
    }

    /**
     * Every business organisation the user acts for: owned, joined, or
     * holding the user's SEPA account.
     *
     * @return Collection<int, Team>
     */
    public static function actingFor(User $user): Collection
    {
        $joined = Team::query()->where('is_business_organization', true)->whereIn('id', $user->teams()->pluck('teams.id'))->get();

        return self::ownedBy($user)->concat($joined)->concat(self::withAccountsOf($user))->unique('id')->values();
    }

    public static function profile(Team $team): ?SepaBusinessProfile
    {
        return SepaBusinessProfile::query()->where('team_id', $team->id)->first();
    }

    /**
     * The persons of a business that are in force, owners first.
     *
     * @return Collection<int, SepaBusinessPerson>
     */
    public static function personsInForce(SepaBusinessProfile $profile): Collection
    {
        return $profile->persons()->whereNull('removed_at')->orderBy('id')->get()
            ->sortBy(fn (SepaBusinessPerson $person): int => (int) array_search($person->role, array_keys(SepaBusinessPerson::ROLES), true))
            ->values();
    }

    /**
     * Whether an operator has checked the details of this business, with
     * the country where it is registered, and they name at least one
     * beneficial owner or manager. Under the
     * anti-money-laundering law a senior manager stands in for the
     * beneficial owner when no person owns or controls the company.
     */
    public static function ready(Team $team): bool
    {
        $profile = self::profile($team);
        // The country is needed for the Russia rules (RussiaMeasures).
        if (! $profile instanceof SepaBusinessProfile || $profile->checked_at === null || trim($profile->legal_name) === '' || trim((string) $profile->country) === '') {
            return false;
        }

        return $profile->persons()->whereNull('removed_at')->whereIn('role', [SepaBusinessPerson::BENEFICIAL_OWNER, SepaBusinessPerson::MANAGER])->exists();
    }

    public static function readyFor(User $user): bool
    {
        return self::actingFor($user)->every(fn (Team $team): bool => self::ready($team));
    }

    /**
     * The names screened for the businesses this user owns: each company's
     * legal name, then its persons in force with their birth dates.
     *
     * The scope keeps a cleared name of the owner from covering a person of
     * the business with the same name (ScreeningClearances::customerKey).
     *
     * @return list<array{source: string, name: string, birth_date: ?string, business: string, role: ?string, scope: string}>
     */
    public static function subjects(User $user): array
    {
        $subjects = [];
        foreach (self::ownedBy($user) as $team) {
            $profile = self::profile($team);
            if (! $profile instanceof SepaBusinessProfile) {
                continue;
            }
            $subjects[] = [
                'source'     => CustomerScreening::SOURCE_BUSINESS,
                'name'       => $profile->legal_name,
                'birth_date' => null,
                'business'   => $profile->legal_name,
                'role'       => null,
                'scope'      => 'business:' . $team->id,
            ];
            foreach (self::personsInForce($profile) as $person) {
                $subjects[] = [
                    'source'     => CustomerScreening::SOURCE_BUSINESS_PERSON,
                    'name'       => $person->name,
                    'birth_date' => $person->birth_date,
                    'business'   => $profile->legal_name,
                    'role'       => SepaBusinessPerson::ROLES[$person->role] ?? $person->role,
                    'scope'      => 'person:' . $person->uuid,
                ];
            }
        }

        return $subjects;
    }

    public function saveDetails(User $operator, Team $team, string $legalName, ?string $registrationNumber, ?string $country): SepaBusinessProfile
    {
        SepaExceptionQueue::assertAdmin($operator);
        if (! (bool) $team->is_business_organization) {
            throw new SepaOperatorRefused('This team is not a business organisation, so it has no business details.');
        }
        $legalName = trim($legalName);
        if (SanctionsNameNormaliser::normalise($legalName) === '' || mb_strlen($legalName) > 300) {
            throw new SepaOperatorRefused('Enter the legal name of the company, as the company register writes it, in up to 300 characters.');
        }
        $registrationNumber = self::optional($registrationNumber, 60, 'Enter the registration number in up to 60 characters.');
        $country = self::country($country);

        $profile = SepaBusinessProfile::query()->firstOrNew(['team_id' => $team->id]);
        // Changed details need a new check.
        $profile->fill(['legal_name' => $legalName, 'registration_number' => $registrationNumber, 'country' => $country])
            ->forceFill(['checked_at' => null, 'checked_by' => null])->save();
        SepaExceptionQueue::audit($operator, 'sepa.business_details_saved', null, [
            'team_id'             => $team->id,
            'legal_name'          => $legalName,
            'registration_number' => $registrationNumber,
            'country'             => $country,
        ]);
        $this->screenOwner($team);

        return $profile;
    }

    public function addPerson(User $operator, Team $team, string $role, string $name, ?string $birthDate, ?string $ownershipPercent, ?string $country): SepaBusinessPerson
    {
        SepaExceptionQueue::assertAdmin($operator);
        $profile = self::profile($team);
        if (! $profile instanceof SepaBusinessProfile) {
            throw new SepaOperatorRefused('Enter the company details first.');
        }
        if (! array_key_exists($role, SepaBusinessPerson::ROLES)) {
            throw new SepaOperatorRefused('Choose whether the person is a beneficial owner, a manager or a representative.');
        }
        $name = trim($name);
        if (SanctionsNameNormaliser::normalise($name) === '' || mb_strlen($name) > 300) {
            throw new SepaOperatorRefused('Enter the full name of the person in up to 300 characters.');
        }
        $birthDate = self::birthDate($birthDate);
        $ownershipPercent = self::percent($ownershipPercent);
        $country = self::country($country);

        $person = SepaBusinessPerson::query()->create([
            'uuid'              => (string) Str::uuid(),
            'profile_id'        => $profile->id,
            'role'              => $role,
            'name'              => $name,
            'birth_date'        => $birthDate,
            'ownership_percent' => $ownershipPercent,
            'country'           => $country,
            'entered_by'        => $operator->id,
        ]);
        $profile->forceFill(['checked_at' => null, 'checked_by' => null])->save();
        SepaExceptionQueue::audit($operator, 'sepa.business_person_added', null, [
            'team_id'     => $team->id,
            'person_uuid' => $person->uuid,
            'role'        => $role,
            'name'        => $name,
            'birth_date'  => $birthDate,
        ]);
        $this->screenOwner($team);

        return $person;
    }

    public function removePerson(User $operator, SepaBusinessPerson $person): void
    {
        SepaExceptionQueue::assertAdmin($operator);
        if ($person->removed_at !== null) {
            throw new SepaOperatorRefused('This person was already removed.');
        }
        $person->forceFill(['removed_at' => now(), 'removed_by' => $operator->id])->save();
        $person->profile?->forceFill(['checked_at' => null, 'checked_by' => null])->save();
        $team = Team::query()->find($person->profile?->team_id);
        SepaExceptionQueue::audit($operator, 'sepa.business_person_removed', null, [
            'team_id'     => $team?->id,
            'person_uuid' => $person->uuid,
            'role'        => $person->role,
            'name'        => $person->name,
        ]);
        if ($team instanceof Team) {
            $this->screenOwner($team);
        }
    }

    public function markChecked(User $operator, Team $team): void
    {
        SepaExceptionQueue::assertAdmin($operator);
        $profile = self::profile($team);
        if (! $profile instanceof SepaBusinessProfile) {
            throw new SepaOperatorRefused('Enter the company details first.');
        }
        if (trim((string) $profile->country) === '') {
            throw new SepaOperatorRefused('Enter the country where the company is registered first.');
        }
        $profile->forceFill(['checked_at' => now(), 'checked_by' => $operator->id])->save();
        SepaExceptionQueue::audit($operator, 'sepa.business_details_checked', null, ['team_id' => $team->id]);
    }

    /**
     * A change of the details changes what is screened, so the owner is
     * screened again at once instead of at the next payment.
     */
    private function screenOwner(Team $team): void
    {
        $owner = User::query()->find($team->user_id);
        if ($owner instanceof User && (bool) config('sepa.enabled', false)) {
            $this->screening->screen($owner);
        }
    }

    private static function optional(?string $value, int $max, string $error): ?string
    {
        $value = trim((string) $value);
        if (mb_strlen($value) > $max) {
            throw new SepaOperatorRefused($error);
        }

        return $value === '' ? null : $value;
    }

    private static function country(?string $country): ?string
    {
        $country = strtoupper(trim((string) $country));
        if ($country !== '' && preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new SepaOperatorRefused('Enter the country as its two-letter code, such as LT.');
        }

        return $country === '' ? null : $country;
    }

    private static function birthDate(?string $birthDate): ?string
    {
        $birthDate = trim((string) $birthDate);
        if ($birthDate === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $birthDate, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) || $birthDate > now()->toDateString()) {
            throw new SepaOperatorRefused('Enter the birth date as year, month and day, such as 1980-02-03.');
        }

        return $birthDate;
    }

    private static function percent(?string $percent): ?string
    {
        $percent = trim((string) $percent);
        if ($percent === '') {
            return null;
        }
        // A plain number only: is_numeric() alone lets 1e2 through, which
        // bcmath refuses with an error.
        if (preg_match('/^\d{1,3}(\.\d{1,2})?$/', $percent) !== 1 || ! is_numeric($percent) || bccomp($percent, '0', 2) <= 0 || bccomp($percent, '100', 2) > 0) {
            throw new SepaOperatorRefused('Enter the share of ownership as a number above 0 and up to 100.');
        }

        return bcadd($percent, '0', 2);
    }
}
