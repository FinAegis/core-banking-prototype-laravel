<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Exceptions\SepaPaymentRefused;
use App\Domain\Sepa\Models\SepaResidenceDeclaration;
use App\Domain\Sepa\Screening\VerifiedIdentities;
use App\Infrastructure\Database\Savepoint;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

/**
 * Council Regulation (EU) No 833/2014, Article 5b, bans payment services
 * and electronic money for Russian nationals, people who live in Russia and
 * companies established there (legal review of 2026-12-18, point S3).
 * Citizens of the European Union, the European Economic Area and
 * Switzerland are exempt, and so are people with a residence permit there.
 * The same exemptions apply to the limit on deposits.
 *
 * The owner decided on 2026-12-20 that SEPA stays closed to a covered
 * customer unless a compliance officer recorded an exemption after seeing
 * the document. The customer states once where they live; only a compliance
 * officer changes it later, so nobody can change Russia to another country
 * to get in. A business registered in Russia closes SEPA for its owner and
 * members whatever the exemptions, because only people are exempt.
 */
final class RussiaMeasures
{
    /** The customer has not said where they live yet. */
    public const string RESIDENCE_REQUIRED = 'ERR_SEPA_017';

    /** The rule closes SEPA for this customer. */
    public const string NOT_AVAILABLE = 'ERR_SEPA_018';

    /** The customer named another country than the one on record. */
    public const string COUNTRY_RECORDED = 'ERR_SEPA_019';

    public const string CITIZENSHIP = 'citizenship';

    public const string RESIDENCE_PERMIT = 'residence_permit';

    /** @var array<string, string> */
    public const array EXEMPTIONS = [
        self::CITIZENSHIP      => 'Citizenship of a country of the European Union, the European Economic Area or Switzerland',
        self::RESIDENCE_PERMIT => 'A residence permit of a country of the European Union, the European Economic Area or Switzerland',
    ];

    /**
     * The countries of the European Union, the European Economic Area and
     * Switzerland.
     *
     * @var list<string>
     */
    public const array EXEMPT_COUNTRIES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU',
        'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
        'IS', 'LI', 'NO', 'CH',
    ];

    /** @var list<string> */
    private const array RUSSIA = ['RU', 'RUS'];

    public function __construct(private readonly VerifiedIdentities $identities)
    {
    }

    /**
     * Why the rule closes SEPA for this user, as an error code, or null when
     * it does not.
     */
    public function refusal(User $user): ?string
    {
        $declaration = self::declaration($user);
        if (! $declaration instanceof SepaResidenceDeclaration) {
            return self::RESIDENCE_REQUIRED;
        }
        if ($this->businessInRussia($user)) {
            return self::NOT_AVAILABLE;
        }
        if ($this->covered($user, $declaration) && ! self::exempt($declaration)) {
            return self::NOT_AVAILABLE;
        }

        return null;
    }

    public static function declaration(User $user): ?SepaResidenceDeclaration
    {
        return SepaResidenceDeclaration::query()->where('user_id', $user->id)->first();
    }

    /**
     * A Russian nationality or identity document on the identity check, or
     * a home in Russia.
     */
    public function covered(User $user, SepaResidenceDeclaration $declaration): bool
    {
        if (self::russian($declaration->residence_country)) {
            return true;
        }
        $identity = $this->identities->forUser($user);

        return $identity !== null && (self::russian($identity->nationality) || self::russian($identity->documentCountry));
    }

    /**
     * Whether a recorded exemption counts today. A residence permit stops
     * counting on the day after its end date.
     */
    public static function exempt(SepaResidenceDeclaration $declaration): bool
    {
        if ($declaration->exemption === null) {
            return false;
        }

        return $declaration->exemption_until === null
            || $declaration->exemption_until->toDateString() >= CarbonImmutable::now(LithuanianCalendar::ZONE)->toDateString();
    }

    /**
     * The customer states where they live. The same country again changes
     * nothing; another one is refused (ERR_SEPA_019).
     */
    public function declare(User $user, string $country): SepaResidenceDeclaration
    {
        $country = self::country($country);
        $existing = self::declaration($user);
        if ($existing instanceof SepaResidenceDeclaration) {
            if ($existing->residence_country !== $country) {
                throw new SepaPaymentRefused(self::COUNTRY_RECORDED);
            }

            return $existing;
        }

        try {
            $declaration = Savepoint::forModel(SepaResidenceDeclaration::class, fn () => SepaResidenceDeclaration::query()->create([
                'user_id'           => $user->id,
                'residence_country' => $country,
                'declared_at'       => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            // Another request stated it first: answer as for a repeat.
            return $this->declare($user, $country);
        }
        SepaExceptionQueue::audit($user, 'sepa.residence_declared', null, ['user_id' => $user->id, 'country' => $country]);

        return $declaration;
    }

    public function changeCountry(User $operator, User $customer, string $country, string $note): SepaResidenceDeclaration
    {
        self::assertOfficer($operator, 'changes the country where a customer lives');
        $note = self::note($note, 'Write down why the country changes.');
        $country = self::country($country);

        $declaration = self::declaration($customer);
        $previous = $declaration?->residence_country;
        if ($declaration instanceof SepaResidenceDeclaration) {
            $declaration->forceFill(['residence_country' => $country])->save();
        } else {
            $declaration = SepaResidenceDeclaration::query()->create([
                'user_id'           => $customer->id,
                'residence_country' => $country,
                'declared_at'       => now(),
            ]);
        }
        SepaExceptionQueue::audit($operator, 'sepa.residence_changed', null, ['user_id' => $customer->id, 'from' => $previous, 'to' => $country, 'note' => $note]);

        return $declaration;
    }

    public function recordExemption(User $operator, User $customer, string $kind, string $country, ?string $until, string $note): SepaResidenceDeclaration
    {
        self::assertOfficer($operator, 'records an exemption');
        if (! array_key_exists($kind, self::EXEMPTIONS)) {
            throw new SepaOperatorRefused('Choose citizenship or a residence permit.');
        }
        $country = strtoupper(trim($country));
        if (! in_array($country, self::EXEMPT_COUNTRIES, true)) {
            throw new SepaOperatorRefused('The exemption needs a country of the European Union, the European Economic Area or Switzerland.');
        }
        $note = self::note($note, 'Write down which document was checked.');
        $end = self::until($until);
        $declaration = self::declaration($customer);
        if (! $declaration instanceof SepaResidenceDeclaration) {
            throw new SepaOperatorRefused('The customer has not stated the country where they live yet. Record it first.');
        }

        $declaration->forceFill([
            'exemption'             => $kind,
            'exemption_country'     => $country,
            'exemption_until'       => $end,
            'exemption_recorded_by' => $operator->id,
            'exemption_recorded_at' => now(),
            'exemption_note'        => $note,
        ])->save();
        SepaExceptionQueue::audit($operator, 'sepa.russia_exemption_recorded', null, [
            'user_id' => $customer->id,
            'kind'    => $kind,
            'country' => $country,
            'until'   => $end,
            'note'    => $note,
        ]);

        return $declaration;
    }

    public function removeExemption(User $operator, User $customer, string $note): void
    {
        self::assertOfficer($operator, 'removes an exemption');
        $note = self::note($note, 'Write down why the exemption is removed.');
        $declaration = self::declaration($customer);
        if (! $declaration instanceof SepaResidenceDeclaration || $declaration->exemption === null) {
            throw new SepaOperatorRefused('This customer has no exemption.');
        }

        $removed = ['kind' => $declaration->exemption, 'country' => $declaration->exemption_country, 'until' => $declaration->exemption_until?->toDateString()];
        $declaration->forceFill([
            'exemption'             => null,
            'exemption_country'     => null,
            'exemption_until'       => null,
            'exemption_recorded_by' => $operator->id,
            'exemption_recorded_at' => now(),
            'exemption_note'        => $note,
        ])->save();
        SepaExceptionQueue::audit($operator, 'sepa.russia_exemption_removed', null, ['user_id' => $customer->id, 'removed' => $removed, 'note' => $note]);
    }

    /**
     * Whether the user acts for a business registered in Russia.
     */
    private function businessInRussia(User $user): bool
    {
        foreach (SepaBusinessCustomers::actingFor($user) as $team) {
            if (self::russian(SepaBusinessCustomers::profile($team)?->country)) {
                return true;
            }
        }

        return false;
    }

    private static function russian(?string $country): bool
    {
        return in_array(strtoupper(trim((string) $country)), self::RUSSIA, true);
    }

    private static function country(string $country): string
    {
        $country = strtoupper(trim($country));
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new SepaOperatorRefused('Enter the country as its two-letter code, such as LT.');
        }

        return $country;
    }

    private static function note(string $note, string $missing): string
    {
        $note = trim($note);
        if ($note === '') {
            throw new SepaOperatorRefused($missing);
        }
        if (mb_strlen($note) > 2000) {
            throw new SepaOperatorRefused('The note can have up to 2000 characters.');
        }

        return $note;
    }

    private static function until(?string $until): ?string
    {
        $until = trim((string) $until);
        if ($until === '') {
            return null;
        }
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $until, LithuanianCalendar::ZONE);
        } catch (Throwable) {
            $date = null;
        }
        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $until) {
            throw new SepaOperatorRefused('Enter the end date as 2027-05-31.');
        }
        if ($until < CarbonImmutable::now(LithuanianCalendar::ZONE)->toDateString()) {
            throw new SepaOperatorRefused('The end date has passed.');
        }

        return $until;
    }

    private static function assertOfficer(User $operator, string $what): void
    {
        SepaExceptionQueue::assertAdmin($operator);
        if (! SepaApprovals::canApprove($operator)) {
            throw new SepaOperatorRefused('Only an administrator with the compliance officer role ' . $what . '.');
        }
    }
}
