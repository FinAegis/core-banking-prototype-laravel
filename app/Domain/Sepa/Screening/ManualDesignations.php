<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Screening;

use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaSanctionsDesignation;
use App\Domain\Sepa\Services\CustomerScreening;
use App\Domain\Sepa\Services\LithuanianCalendar;
use App\Domain\Sepa\Services\SepaApprovals;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Designations an operator enters by hand from the Official Journal (legal
 * review of 2026-12-18, point M6). Compliance cannot wait for the European
 * Union to update its consolidated list, so a new designation is entered the
 * day it is published. It is screened at once for payments and for our own
 * customers, and every customer is checked against it within a minute by
 * sepa:screen-customers --new-designations (or at once by sepa:designation
 * add). The check is recorded on the entry, so a crash only delays it.
 *
 * Any administrator may enter one, because that only makes screening
 * stricter. Only a compliance officer may retire one, because screening then
 * no longer checks it. Entries are never deleted.
 */
final class ManualDesignations
{
    public const string LIST_NAME = 'Designation entered by hand';

    /**
     * The list name of a hit on an Annex XIX entity. Such a hit refuses
     * money instead of freezing it.
     */
    public const string TRANSACTION_BAN_LIST = 'Annex XIX transaction ban, entered by hand';

    public const string KEY_PREFIX = 'manual:';

    public const string TRIGGER = 'manual_designation';

    private const int MAX_NAMES = 20;

    public const string BIRTH_DATE_HELP = 'Write each birth date as 1975-02-03, 1975-02 or 1975, separated by commas. Put a ~ in front of a date the designation gives as approximate, for example ~1975. Write a range of years as 1990..1992.';

    /**
     * @param list<string> $names
     */
    public function add(User $operator, string $subjectType, array $names, ?string $birthDates, string $reference, ?string $note, string $source = SepaSanctionsDesignation::OFFICIAL_JOURNAL): SepaSanctionsDesignation
    {
        SepaExceptionQueue::assertAdmin($operator);
        if (! array_key_exists($subjectType, SepaSanctionsDesignation::TYPES)) {
            throw new SepaOperatorRefused('Choose whether the entry is a person or a company.');
        }
        if (! array_key_exists($source, SepaSanctionsDesignation::SOURCES)) {
            throw new SepaOperatorRefused('Choose the list the designation was published in.');
        }
        if ($source === SepaSanctionsDesignation::ANNEX_XIX && $subjectType !== SepaSanctionsDesignation::ENTERPRISE) {
            throw new SepaOperatorRefused('Annex XIX lists only companies and other organisations.');
        }
        $names = self::names($names);
        $birthDates = self::birthDates($birthDates);
        $reference = trim($reference);
        if ($reference === '' || mb_strlen($reference) > 300) {
            throw new SepaOperatorRefused('Enter the reference of the designation, such as the Official Journal reference or the number of the government resolution, in up to 300 characters.');
        }
        $note = trim((string) $note);
        if (mb_strlen($note) > 2000) {
            throw new SepaOperatorRefused('The note can have up to 2000 characters.');
        }

        $designation = SepaSanctionsDesignation::query()->create([
            'uuid'         => (string) Str::uuid(),
            'subject_type' => $subjectType,
            'source'       => $source,
            'names'        => $names,
            'birth_dates'  => $birthDates,
            'reference'    => $reference,
            'note'         => $note !== '' ? $note : null,
            'entered_by'   => $operator->id,
        ]);

        SepaExceptionQueue::audit($operator, 'sepa.designation_added', null, [
            'designation'  => $designation->uuid,
            'subject_type' => $subjectType,
            'source'       => $source,
            'names'        => $names,
            'birth_dates'  => $birthDates,
            'reference'    => $reference,
            'note'         => $designation->note,
        ]);

        // Until checkCustomers() runs, every stored customer result is out
        // of date, so each customer is checked again before their next
        // payment.
        return $designation;
    }

    /**
     * Check every customer against the entries that were not checked yet
     * (Regulation (EU) No 260/2012, Article 5d(1)). Returns the counts, or
     * null when there was nothing to check. An entry added during the run
     * is checked by the next run.
     *
     * @return array{clear: int, hit: int, unavailable: int}|null
     */
    public function checkCustomers(CustomerScreening $customers): ?array
    {
        $ids = SepaSanctionsDesignation::query()->whereNull('customers_checked_at')->whereNull('retired_at')->pluck('id')->all();
        if ($ids === []) {
            return null;
        }

        $counts = $customers->screenAll(self::TRIGGER);
        SepaSanctionsDesignation::query()->whereIn('id', $ids)->whereNull('customers_checked_at')->update(['customers_checked_at' => now()]);

        return $counts;
    }

    /**
     * How many customers have an undecided or a confirmed hit on this entry.
     * Retiring the entry does not release them: each case is decided.
     */
    public static function customersWithHit(SepaSanctionsDesignation $designation): int
    {
        return SepaCustomerScreening::query()
            ->where('entity_key', self::KEY_PREFIX . $designation->uuid)
            ->where(fn ($query) => $query->where('status', SepaCustomerScreening::HIT)->orWhereNotNull('confirmed_at'))
            ->count();
    }

    public function retire(SepaSanctionsDesignation $designation, User $operator, string $note): void
    {
        SepaExceptionQueue::assertAdmin($operator);
        if (! SepaApprovals::canApprove($operator)) {
            throw new SepaOperatorRefused('Only an administrator with the compliance officer role can retire an entry, because screening then no longer checks it.');
        }
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 2000) {
            throw new SepaOperatorRefused('A note of up to 2000 characters must say why the entry is retired.');
        }

        $retired = SepaSanctionsDesignation::query()
            ->whereKey($designation->id)
            ->whereNull('retired_at')
            ->update(['retired_at' => now(), 'retired_by' => $operator->id, 'retire_note' => $note]);
        if ($retired !== 1) {
            throw new SepaOperatorRefused('This entry is already retired.');
        }
        $designation->refresh();

        SepaExceptionQueue::audit($operator, 'sepa.designation_retired', null, [
            'designation' => $designation->uuid,
            'reference'   => $designation->reference,
            'note'        => $note,
        ]);
    }

    /**
     * The version of the entries in force, or null when there are none.
     * Customer results belong to a version, so a change makes them out of
     * date.
     */
    public static function version(): ?string
    {
        $uuids = SepaSanctionsDesignation::query()->whereNull('retired_at')->orderBy('uuid')->pluck('uuid')->all();

        return $uuids === [] ? null : substr(hash('sha256', implode(',', $uuids)), 0, 16);
    }

    /**
     * The names of the entries in force, in the shape SanctionsListsScreening
     * uses: normalised name, strong, label, person, birth dates, entry key,
     * and then the name of the list for a hit.
     *
     * @return list<array{0: string, 1: bool, 2: string, 3: bool, 4: ?string, 5: string, 6: string}>
     */
    public function rows(): array
    {
        $version = self::version();
        if ($version === null) {
            return [];
        }

        /** @var list<array{0: string, 1: bool, 2: string, 3: bool, 4: ?string, 5: string, 6: string}> $rows */
        $rows = Cache::remember("sepa:sanctions:manual:v2:{$version}", 3600, function (): array {
            $rows = [];
            foreach (SepaSanctionsDesignation::query()->whereNull('retired_at')->orderBy('id')->get() as $designation) {
                foreach ($designation->names as $name) {
                    $normalised = SanctionsNameNormaliser::normalise($name);
                    if ($normalised === '') {
                        continue;
                    }
                    $rows[] = [
                        $normalised,
                        true,
                        $name . ' (' . $designation->reference . ')',
                        $designation->subject_type === SepaSanctionsDesignation::PERSON,
                        $designation->birth_dates,
                        self::KEY_PREFIX . $designation->uuid,
                        self::listName($designation->source),
                    ];
                }
            }

            return $rows;
        });

        return $rows;
    }

    /**
     * Whether a hit with this list name comes from the Annex XIX transaction
     * ban, which refuses money and never freezes it.
     */
    public static function isTransactionBan(mixed $listName): bool
    {
        return $listName === self::TRANSACTION_BAN_LIST;
    }

    /**
     * The fingerprint of an entry in force, or null when it was retired.
     */
    public static function fingerprint(string $uuid): ?string
    {
        $designation = SepaSanctionsDesignation::query()->where('uuid', $uuid)->whereNull('retired_at')->first();
        if (! $designation instanceof SepaSanctionsDesignation) {
            return null;
        }
        $names = array_map(fn (string $name): string => SanctionsNameNormaliser::normalise($name), $designation->names);
        sort($names);

        return hash('sha256', (string) json_encode([
            'source'      => 'manual',
            'type'        => $designation->subject_type,
            'names'       => array_values(array_unique($names)),
            'birth_dates' => $designation->birth_dates,
            'reference'   => $designation->reference,
        ]));
    }

    /**
     * What the entry says, in sentences for the evidence pack.
     *
     * @return list<string>
     */
    public static function describe(string $uuid): array
    {
        $designation = SepaSanctionsDesignation::query()->where('uuid', $uuid)->first();
        if (! $designation instanceof SepaSanctionsDesignation) {
            return ['The entry entered by hand no longer exists.'];
        }

        $lines = [
            'The entry was entered by hand from the ' . (SepaSanctionsDesignation::SOURCES[$designation->source] ?? 'a sanctions list') . ' on ' . self::day($designation->created_at) . '.',
            'The names on the entry are ' . implode('; ', $designation->names) . '.',
        ];
        if ($designation->birth_dates !== null) {
            $lines[] = 'The birth dates on the entry are ' . SanctionsBirthDates::describe($designation->birth_dates) . '.';
        }
        $lines[] = ($designation->source === SepaSanctionsDesignation::OFFICIAL_JOURNAL ? 'The Official Journal reference is ' : 'The reference of the designation is ') . $designation->reference . '.';
        if ($designation->retired_at !== null) {
            $lines[] = 'The entry was retired on ' . self::day($designation->retired_at) . '.';
        }

        return $lines;
    }

    /**
     * The name of the list a hit on an entry shows. An entry from the
     * Official Journal keeps the name it had before entries named their list.
     */
    public static function listName(string $source): string
    {
        if ($source === SepaSanctionsDesignation::ANNEX_XIX) {
            return self::TRANSACTION_BAN_LIST;
        }

        return $source === SepaSanctionsDesignation::OFFICIAL_JOURNAL || ! isset(SepaSanctionsDesignation::SOURCES[$source])
            ? self::LIST_NAME
            : ucfirst(SepaSanctionsDesignation::SOURCES[$source]) . ', entered by hand';
    }

    private static function day(?DateTimeInterface $moment): string
    {
        return $moment === null ? 'an unknown day' : CarbonImmutable::instance($moment)->setTimezone(LithuanianCalendar::ZONE)->format('j F Y');
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function names(array $names): array
    {
        $clean = [];
        foreach ($names as $name) {
            $name = trim((string) preg_replace('/\s+/u', ' ', $name));
            if ($name === '') {
                continue;
            }
            if (mb_strlen($name) > 500) {
                throw new SepaOperatorRefused('A name can have up to 500 characters.');
            }
            if (SanctionsNameNormaliser::normalise($name) === '') {
                throw new SepaOperatorRefused('Each name needs letters.');
            }
            $clean[$name] = true;
        }

        if ($clean === []) {
            throw new SepaOperatorRefused('Enter at least one name of the listed person or company.');
        }
        if (count($clean) > self::MAX_NAMES) {
            throw new SepaOperatorRefused(sprintf('Enter up to %d names.', self::MAX_NAMES));
        }

        return array_keys($clean);
    }

    /**
     * Birth dates in the list's own format: 1975-02-03, 1975-02, 1975, a
     * range of years such as 1990..1992, and a "~" in front of a date that
     * is approximate. A date that does not exist would rule out every
     * customer with a verified birth date, so it is refused.
     */
    private static function birthDates(?string $dates): ?string
    {
        $tokens = array_values(array_filter(array_map('trim', explode(',', (string) $dates)), fn (string $token): bool => $token !== ''));
        foreach ($tokens as $token) {
            if (! self::birthDateToken($token)) {
                throw new SepaOperatorRefused(self::BIRTH_DATE_HELP);
            }
        }

        return $tokens === [] ? null : mb_substr(implode(',', array_values(array_unique($tokens))), 0, 1000);
    }

    private static function birthDateToken(string $token): bool
    {
        if (preg_match('/^(\d{4})\.\.(\d{4})$/', $token, $range) === 1) {
            return (int) $range[1] < (int) $range[2];
        }
        if (preg_match('/^~?(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$/', $token, $date) !== 1) {
            return false;
        }
        $month = isset($date[2]) ? (int) $date[2] : 1;
        $day = isset($date[3]) ? (int) $date[3] : 1;

        return checkdate($month, $day, (int) $date[1]);
    }
}
