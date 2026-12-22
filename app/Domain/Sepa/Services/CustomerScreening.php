<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaAccountIban;
use App\Domain\Sepa\Models\SepaApproval;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaCustomerScreeningEvent;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaScreeningClearance;
use App\Domain\Sepa\Models\SepaScreeningRun;
use App\Domain\Sepa\Screening\ManualDesignations;
use App\Domain\Sepa\Screening\SanctionsListSources;
use App\Domain\Sepa\Screening\SanctionsNameNormaliser;
use App\Domain\Sepa\Screening\ScreeningClearances;
use App\Domain\Sepa\Screening\ScreeningGate;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\Sepa\Screening\VerifiedIdentities;
use App\Domain\Sepa\Screening\VerifiedIdentity;
use App\Infrastructure\Database\Savepoint;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Checks our own SEPA customers against the sanctions list. A provider that
 * offers instant payments must do so right after every list change and at
 * least once a day, and may then not check the payer or the payee of an
 * instant payment one by one (Regulation (EU) No 260/2012, Article 5d).
 *
 * Two names are screened (legal review of 2026-12-18): the name and birth
 * date from the customer's latest completed identity check, and the display
 * name, which the customer can change and so may be an alias, without a
 * birth date. A birth date nobody verified never rules out a listed person.
 *
 * The result is stored per customer. A listed customer is blocked: no SEPA
 * payment leaves their account and incoming money is frozen, until an
 * operator clears them (a documented allow-list entry). A confirmed customer
 * stays blocked whatever later checks say.
 *
 * A stored result counts while it belongs to the current list and is less
 * than sepa.screening.customers.max_age_hours old. Otherwise status() checks
 * the customer again on the spot. An answer of "unavailable" never makes a
 * customer clear and never replaces a hit.
 */
final class CustomerScreening
{
    public const string CLEAR = 'clear';

    public const string BLOCKED = 'blocked';

    public const string UNAVAILABLE = 'unavailable';

    public const string CASE_TYPE = 'customer_screening_hit';

    public const string SOURCE_IDENTITY = 'identity';

    public const string SOURCE_DISPLAY = 'display';

    /** The legal name of a business the customer owns. */
    public const string SOURCE_BUSINESS = 'business';

    /** A beneficial owner, manager or representative of that business. */
    public const string SOURCE_BUSINESS_PERSON = 'business_person';

    public function __construct(
        private readonly ScreeningGate $gate,
        private readonly ScreeningClearances $clearances,
        private readonly SepaExceptionQueue $exceptions,
        private readonly VerifiedIdentities $identities,
        private readonly SanctionsFreeze $freeze,
    ) {
    }

    /**
     * Whether this customer may send and receive SEPA money now. A member
     * of a business also gets the status of the business's owner, when the
     * member holds a SEPA account of that business: that money is the
     * business's money (point M5). A block wins over an unavailable answer.
     */
    public function status(User $user): string
    {
        $status = $this->ownStatus($user);
        if ($status === self::BLOCKED) {
            return $status;
        }
        foreach (SepaBusinessCustomers::withAccountsOf($user) as $team) {
            $owner = User::query()->find($team->user_id);
            $business = $owner instanceof User ? $this->ownStatus($owner) : self::UNAVAILABLE;
            if ($business === self::BLOCKED) {
                return $business;
            }
            if ($business === self::UNAVAILABLE) {
                $status = self::UNAVAILABLE;
            }
        }

        return $status;
    }

    /**
     * The stored screening that blocks this user, read without screening
     * anyone: the user's own, or that of the owner of a business in which
     * the user holds a SEPA account (point M5). A confirmed one comes first,
     * the earliest of them; then a hit, the user's own first. In each group
     * an asset freeze comes before a transaction ban. Null when none blocks.
     */
    public static function blockingRow(User $user): ?SepaCustomerScreening
    {
        $ids = SepaBusinessCustomers::withAccountsOf($user)->pluck('user_id')->push($user->id)->unique()->values()->all();
        $rows = SepaCustomerScreening::query()->whereIn('user_id', $ids)->get();
        // An asset freeze comes before a transaction ban in each group,
        // because it keeps money that a ban would send back.
        $freeze = static fn (SepaCustomerScreening $row): bool => ! ManualDesignations::isTransactionBan($row->list_name);
        $confirmed = $rows->whereNotNull('confirmed_at')->sortBy(fn (SepaCustomerScreening $row): int => (int) $row->confirmed_at?->getTimestamp())->values();
        $first = $confirmed->first($freeze) ?? $confirmed->first();
        if ($first instanceof SepaCustomerScreening) {
            return $first;
        }
        $hits = $rows->filter(fn (SepaCustomerScreening $row): bool => $row->status === SepaCustomerScreening::HIT)
            ->sortBy(fn (SepaCustomerScreening $row): int => $row->user_id === $user->id ? 0 : 1)->values();

        return $hits->first($freeze) ?? $hits->first();
    }

    /**
     * The allow-list key of one screened subject.
     *
     * @param array{name: string, birth_date: ?string, scope?: string} $subject
     */
    private static function subjectKey(User $user, array $subject): string
    {
        return ScreeningClearances::customerKey($user, $subject['name'], $subject['birth_date'], $subject['scope'] ?? null);
    }

    private function ownStatus(User $user): string
    {
        $row = SepaCustomerScreening::query()->where('user_id', $user->id)->first();
        if ($row instanceof SepaCustomerScreening && $row->confirmed_at !== null) {
            return self::BLOCKED;
        }

        if (! $row instanceof SepaCustomerScreening || ! $this->fresh($row, $user)) {
            $row = $this->screen($user);
        }

        return match ($row->status) {
            SepaCustomerScreening::CLEAR => self::CLEAR,
            SepaCustomerScreening::HIT   => self::BLOCKED,
            default                      => self::UNAVAILABLE,
        };
    }

    /**
     * Check the customer now and store the result. A new hit opens a case.
     */
    public function screen(User $user): SepaCustomerScreening
    {
        $result = ScreeningResult::clear();
        $hitSubject = null;
        $ban = null;
        $banSubject = null;
        $unavailable = false;
        $subjects = self::subjects($user, $this->identities->forUser($user));
        foreach ($subjects as $subject) {
            $answer = $this->gate->check(new ScreeningSubject(
                'customer',
                mb_substr($subject['name'], 0, 140),
                '',
                0,
                null,
                $subject['birth_date'],
                $this->clearances->keysFor(self::subjectKey($user, $subject)),
            ));
            // A ban on one subject must not hide an asset freeze on the next
            // one, such as a listed owner of a company under the ban.
            if ($answer->outcome === ScreeningResult::HIT && ManualDesignations::isTransactionBan($answer->listName)) {
                if ($ban === null) {
                    $ban = $answer;
                    $banSubject = $subject;
                }

                continue;
            }
            if ($answer->outcome === ScreeningResult::HIT) {
                $result = $answer;
                $hitSubject = $subject;
                break;
            }
            $unavailable = $unavailable || $answer->outcome !== ScreeningResult::CLEAR;
        }
        if ($hitSubject === null && $ban !== null) {
            $result = $ban;
            $hitSubject = $banSubject;
        } elseif ($hitSubject === null && $unavailable) {
            $result = ScreeningResult::unavailable();
        }

        $row = SepaCustomerScreening::query()->firstOrNew(['user_id' => $user->id]);
        $hash = self::subjectsHash($user, $subjects);

        try {
            return Savepoint::forModel($row, fn () => $this->store($row, $user, $result, $hitSubject, $hash));
        } catch (UniqueConstraintViolationException) {
            // Another check stored this customer's first result meanwhile;
            // this result is applied to that row.
            $row = SepaCustomerScreening::query()->where('user_id', $user->id)->firstOrFail();

            return $this->store($row, $user, $result, $hitSubject, $hash);
        }
    }

    /**
     * The names screened for a customer: the verified identity with its
     * birth date first, then the display name without one, unless it is the
     * same name or has nothing to screen (no letters or digits). A customer
     * without an identity check is screened on the display name only; an
     * empty one answers unavailable. A customer who owns a business is then
     * screened with the company and its persons (SepaBusinessCustomers).
     *
     * @return list<array{source: string, name: string, birth_date: ?string, business?: string, role?: ?string, scope?: string}>
     */
    private static function subjects(User $user, ?VerifiedIdentity $identity): array
    {
        $subjects = [];
        if ($identity instanceof VerifiedIdentity) {
            $subjects[] = ['source' => self::SOURCE_IDENTITY, 'name' => $identity->fullName(), 'birth_date' => $identity->birthDate];
        }

        // The whole name: the clearance key holds all of it, the screening
        // reads its first 140 characters.
        $display = trim((string) $user->name);
        $normal = SanctionsNameNormaliser::normalise($display);
        $skip = $identity instanceof VerifiedIdentity
            && ($normal === '' || $normal === SanctionsNameNormaliser::normalise($identity->fullName()));
        if (! $skip) {
            $subjects[] = ['source' => self::SOURCE_DISPLAY, 'name' => $display, 'birth_date' => null];
        }

        return [...$subjects, ...SepaBusinessCustomers::subjects($user)];
    }

    /**
     * A fingerprint of the names and birth dates screened. A stored result
     * whose fingerprint differs from the customer's current one is stale,
     * also when the change fired no event (an identity check withdrawn by a
     * bulk update, a rename without an IBAN).
     *
     * @param list<array{source: string, name: string, birth_date: ?string, business?: string, role?: ?string, scope?: string}> $subjects
     */
    private static function subjectsHash(User $user, array $subjects): string
    {
        return hash('sha256', implode('|', array_map(
            fn (array $subject): string => self::subjectKey($user, $subject),
            $subjects,
        )));
    }

    /**
     * Store one result. The row is saved before a case is opened, so a
     * first save that loses a race opens no case of its own.
     *
     * While a case is open for the stored hit, the row keeps the name that
     * case shows: the operator decides on what the case shows, and a
     * decision clears exactly that name. Another name that hits the same
     * entry then gets a case of its own after the decision.
     *
     * @param array{source: string, name: string, birth_date: ?string, business?: string, role?: ?string, scope?: string}|null $subject the subject that hit
     */
    private function store(SepaCustomerScreening $row, User $user, ScreeningResult $result, ?array $subject, string $hash): SepaCustomerScreening
    {
        $wasHit = $row->exists && $row->status === SepaCustomerScreening::HIT;
        $confirmed = $row->exists && $row->confirmed_at !== null;
        $openCase = false;
        $before = $row->exists ? [$row->status, $row->entity_key] : null;

        if ($confirmed) {
            // A confirmed customer keeps the hit that was confirmed, with its
            // details, whatever later checks say. A hit of another list
            // entry gets a case of its own, once.
            $row->status = SepaCustomerScreening::HIT;
            $openCase = $result->outcome === ScreeningResult::HIT
                && $result->entityKey !== $row->entity_key
                && ! $this->hadCaseFor($user, $result->entityKey);
        } elseif ($result->outcome === ScreeningResult::HIT) {
            // A decided (or missing) case is no case: a hit that remains
            // after a decision, for example on the other name, opens a new one.
            $openCase = ! $wasHit || $row->entity_key !== $result->entityKey || ! $this->caseOpen($row);
            $row->status = SepaCustomerScreening::HIT;
            if ($openCase) {
                $row->entity_key = $result->entityKey;
                $row->matched_name = $result->matchedName !== null ? mb_substr($result->matchedName, 0, 600) : null;
                $row->list_name = $result->listName !== null ? mb_substr($result->listName, 0, 100) : null;
                $row->subject_source = $subject['source'] ?? null;
                $row->subject_key = $subject !== null ? self::subjectKey($user, $subject) : null;
                $row->entity_fingerprint = $this->clearances->fingerprintOf($result->entityKey);
            }
        } elseif ($result->outcome === ScreeningResult::CLEAR && $wasHit && $this->caseOpen($row)) {
            // An undecided hit stays until an operator decides it, even when
            // the name was changed since.
        } elseif ($result->outcome === ScreeningResult::CLEAR) {
            $row->status = SepaCustomerScreening::CLEAR;
            $row->entity_key = null;
            $row->matched_name = null;
            $row->list_name = null;
            $row->subject_source = null;
            $row->subject_key = null;
            $row->entity_fingerprint = null;
        } elseif (! $wasHit) {
            $row->status = SepaCustomerScreening::UNAVAILABLE;
        }

        $row->list_ref = $this->listRef();
        $row->subjects_hash = $hash;
        $row->checked_at = now();
        $row->save();

        // The evidence: every change of the outcome or of the entry that hit,
        // and a further hit on a confirmed customer (point S5).
        if ($before !== [$row->status, $row->entity_key]) {
            SepaCustomerScreeningEvent::record($user, $row->status, [
                'entity_key'     => $row->entity_key,
                'matched_name'   => $row->matched_name,
                'list_name'      => $row->list_name,
                'subject_source' => $row->subject_source,
                'list_ref'       => $row->list_ref,
            ]);
        } elseif ($openCase && $confirmed) {
            SepaCustomerScreeningEvent::record($user, SepaCustomerScreening::HIT, [
                'entity_key'     => $result->entityKey,
                'matched_name'   => $result->matchedName,
                'list_name'      => $result->listName,
                'subject_source' => $subject['source'] ?? null,
                'list_ref'       => $row->list_ref,
            ]);
        }

        if ($openCase) {
            // Two checks of a first result can both find a new hit. The one
            // that comes second takes the case the other one opened.
            $case = $confirmed ? null : $this->openCaseFor($user, $result->entityKey);
            $case ??= $this->exceptions->open(self::CASE_TYPE, null, [
                'user_id'             => $user->id,
                'user_uuid'           => $user->uuid,
                'name'                => mb_substr($subject['name'] ?? (string) $user->name, 0, 600),
                'name_source'         => $subject['source'] ?? null,
                'birth_date'          => $subject['birth_date'] ?? null,
                'birth_date_verified' => ($subject['birth_date'] ?? null) !== null,
                'list'                => $result->listName,
                'matched_name'        => $result->matchedName,
                'entity_key'          => $result->entityKey,
            ] + (isset($subject['business']) ? ['business' => $subject['business'], 'business_role' => $subject['role'] ?? null] : []));
            if (! $confirmed) {
                $row->case_uuid = $case->uuid;
                $row->save();
            }
        }

        return $row;
    }

    /**
     * The open case of this customer for this list entry, if there is one.
     */
    private function openCaseFor(User $user, ?string $entityKey): ?SepaException
    {
        return SepaException::query()
            ->where('type', self::CASE_TYPE)
            ->whereNull('sepa_payment_id')
            ->where('status', SepaException::OPEN)
            ->whereNested(fn (QueryBuilder $query) => $query->where('details->user_id', $user->id)->where('details->entity_key', $entityKey))
            ->orderBy('id')
            ->first();
    }

    /**
     * Whether this customer ever had a case for this list entry.
     */
    private function hadCaseFor(User $user, ?string $entityKey): bool
    {
        return SepaException::query()
            ->where('type', self::CASE_TYPE)
            ->whereNull('sepa_payment_id')
            ->whereNested(fn (QueryBuilder $query) => $query->where('details->user_id', $user->id)->where('details->entity_key', $entityKey))
            ->exists();
    }

    /**
     * Check every customer who has a SEPA IBAN, and the owner of every
     * business with a SEPA IBAN, whoever of its members holds it.
     *
     * @return array{clear: int, hit: int, unavailable: int}
     */
    public function screenAll(string $trigger = 'daily'): array
    {
        $clear = 0;
        $hit = 0;
        $unavailable = 0;
        $run = SepaScreeningRun::query()->create(['trigger' => $trigger, 'list_ref' => $this->listRef(), 'started_at' => now()]);

        $accounts = Account::query()->withoutGlobalScopes()
            ->whereIn('uuid', SepaAccountIban::query()->select('account_uuid'));
        $owners = Team::query()->where('is_business_organization', true)
            ->whereIn('id', (clone $accounts)->whereNotNull('team_id')->select('team_id'))
            ->select('user_id');

        $customers = User::query()
            ->where(fn ($query) => $query->whereIn('uuid', (clone $accounts)->select('user_uuid'))->orWhereIn('id', $owners))
            ->orderBy('id');

        $customers->chunkById(200, function ($users) use (&$clear, &$hit, &$unavailable): void {
            foreach ($users as $user) {
                $row = $this->screen($user);
                if ($row->confirmed_at !== null || $row->status === SepaCustomerScreening::HIT) {
                    $hit++;
                } elseif ($row->status === SepaCustomerScreening::CLEAR) {
                    $clear++;
                } else {
                    $unavailable++;
                }
            }
        });

        $run->forceFill(['clear' => $clear, 'hit' => $hit, 'unavailable' => $unavailable, 'finished_at' => now()])->save();

        return ['clear' => $clear, 'hit' => $hit, 'unavailable' => $unavailable];
    }

    /**
     * The operator's decision on a listed customer. "cleared": the customer
     * is not the listed one; an allow-list entry is stored for the name that
     * hit (and its verified birth date) and they are checked again. "confirmed": the
     * customer is the listed one and stays blocked; the case stays open for
     * the report to the authority.
     */
    public function decide(User $customer, string $decision, User $operator, string $note, ?SepaApproval $approval = null): string
    {
        SepaExceptionQueue::assertAdmin($operator);

        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 2000) {
            throw new SepaOperatorRefused('A note of up to 2000 characters must say what was checked.');
        }
        if (! in_array($decision, ['cleared', 'confirmed'], true)) {
            throw new SepaOperatorRefused('The decision must be cleared or confirmed.');
        }

        $row = SepaCustomerScreening::query()->where('user_id', $customer->id)->first();
        if (! $row instanceof SepaCustomerScreening || ($row->status !== SepaCustomerScreening::HIT && $row->confirmed_at === null)) {
            throw new SepaOperatorRefused('This customer has no sanctions hit to decide.');
        }
        if ($decision === 'cleared') {
            // Clearing a hit needs a second approval (point M8).
            SepaApprovals::assertApproved($approval, SepaApprovals::CLEAR_CUSTOMER_HIT, $customer);
        }

        $case = $row->case_uuid !== null
            ? SepaException::query()->where('uuid', $row->case_uuid)->where('status', SepaException::OPEN)->first()
            : null;

        if ($decision === 'confirmed') {
            $first = $row->confirmed_at === null;
            $row->forceFill(['confirmed_at' => $row->confirmed_at ?? now()])->save();
            if ($case instanceof SepaException) {
                $this->exceptions->note($case, 'Confirmed as the listed subject: ' . $note);
            }
            SepaExceptionQueue::audit($operator, 'sepa.customer_hit_confirmed', null, ['user_id' => $customer->id, 'entity_key' => $row->entity_key, 'note' => $note]);
            if ($first) {
                SepaCustomerScreeningEvent::record($customer, 'confirmed', ['entity_key' => $row->entity_key, 'matched_name' => $row->matched_name, 'list_name' => $row->list_name, 'list_ref' => $row->list_ref, 'operator_id' => $operator->id, 'note' => $note]);
            }

            // The whole customer is frozen, not only SEPA (point M1).
            $this->freeze->apply($customer, $operator, $case);

            return self::BLOCKED;
        }

        $cleared = $this->hitName($customer, $row, $case);
        if ($cleared === null) {
            // Nothing says which name hit: screen again, so the case shows it.
            $this->screen($customer);

            throw new SepaOperatorRefused('The name that hit is not known any more. The customer was screened again; decide on the case that is open now.');
        }
        if ($row->entity_key !== null) {
            $this->clearances->add(
                ScreeningClearances::CUSTOMER,
                $cleared['key'],
                $cleared['name'],
                $row->entity_key,
                (string) $row->matched_name,
                $note,
                $operator,
                $customer->id,
                $row->entity_fingerprint,
            );
        }
        $wasConfirmed = $row->confirmed_at !== null;
        $row->forceFill(['confirmed_at' => null])->save();
        SepaExceptionQueue::audit($operator, 'sepa.customer_hit_cleared', null, ['user_id' => $customer->id, 'entity_key' => $row->entity_key, 'note' => $note]);
        SepaCustomerScreeningEvent::record($customer, 'cleared', ['entity_key' => $row->entity_key, 'matched_name' => $row->matched_name, 'list_name' => $row->list_name, 'list_ref' => $row->list_ref, 'operator_id' => $operator->id, 'note' => $note]);
        if ($wasConfirmed) {
            // The freeze and the block stay until an operator lifts them.
            $frozenCase = SepaException::query()->where('type', SanctionsFreeze::CASE_TYPE)->where('user_id', $customer->id)->where('status', SepaException::OPEN)->first();
            if ($frozenCase instanceof SepaException) {
                $this->exceptions->note($frozenCase, 'The confirmed hit was cleared on ' . now()->toDateString() . '. The freeze and the block stay until an operator lifts them. To lift them, unfreeze the accounts in the admin panel and run php artisan user:unblock.');
            }
        }
        if ($case instanceof SepaException) {
            $this->exceptions->resolve($case, $operator, $note);
        }

        // Checked again at once: another list entry may still hit.
        $this->screen($customer);

        return $this->status($customer);
    }

    /**
     * The name a "cleared" decision covers: the one the open case shows, and
     * its clearance key as stored when it hit. Never the customer's current
     * name, which may have changed since the case was opened.
     *
     * @return array{key: string, name: string}|null
     */
    private function hitName(User $customer, SepaCustomerScreening $row, ?SepaException $case): ?array
    {
        $details = $case instanceof SepaException ? (array) $case->details : [];
        $name = isset($details['name']) && is_string($details['name']) ? $details['name'] : null;
        $birthDate = isset($details['birth_date']) && is_string($details['birth_date']) ? $details['birth_date'] : null;

        if ($row->subject_key !== null) {
            if ($name === null) {
                // No open case to read the name from: one of the names the
                // customer is screened on now may still be the one that hit.
                foreach (self::subjects($customer, $this->identities->forUser($customer)) as $subject) {
                    if (hash_equals($row->subject_key, self::subjectKey($customer, $subject))) {
                        $name = $subject['name'];
                        break;
                    }
                }
            }

            return $name !== null ? ['key' => $row->subject_key, 'name' => $name] : null;
        }

        // A hit stored before the key was kept: the case says what hit.
        return $name !== null ? ['key' => ScreeningClearances::customerKey($customer, $name, $birthDate), 'name' => $name] : null;
    }

    /**
     * Revoke an allow-list entry, for example when the check behind it was
     * wrong. Only an admin may, with a note, and an audit row is written.
     * A customer the entry covered is checked again at once, so it stops
     * counting now and not only at the next daily check.
     */
    public function revokeClearance(SepaScreeningClearance $clearance, User $operator, string $note): void
    {
        SepaExceptionQueue::assertAdmin($operator);

        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 2000) {
            throw new SepaOperatorRefused('A note of up to 2000 characters must say why the entry is revoked.');
        }

        if (! $this->clearances->revoke($clearance)) {
            throw new SepaOperatorRefused('This allow-list entry was already revoked.');
        }

        SepaExceptionQueue::audit($operator, 'sepa.screening_clearance_revoked', null, [
            'clearance_id' => $clearance->id,
            'kind'         => $clearance->kind,
            'entity_key'   => $clearance->entity_key,
            'note'         => $note,
        ]);

        if ($clearance->kind === ScreeningClearances::CUSTOMER) {
            $customer = $this->customerOf($clearance);
            if ($customer instanceof User) {
                $this->screen($customer);
            }
        }
    }

    /**
     * The customer an allow-list entry was made for, while one of the names
     * they are screened on (with its birth date) is still the one it covers.
     * The key holds the customer's id, so it decides.
     */
    private function customerOf(SepaScreeningClearance $clearance): ?User
    {
        $found = null;
        User::query()->whereIn('id', SepaCustomerScreening::query()->select('user_id'))->orderBy('id')
            ->chunkById(500, function ($users) use ($clearance, &$found): bool {
                /** @var \Illuminate\Support\Collection<int, User> $users */
                $identities = $this->identities->forUsers($users);
                foreach ($users as $user) {
                    foreach (self::subjects($user, $identities[(string) $user->uuid] ?? null) as $subject) {
                        if (hash_equals($clearance->subject_key, self::subjectKey($user, $subject))) {
                            $found = $user;

                            return false;
                        }
                    }
                }

                return true;
            });

        return $found;
    }

    /**
     * The list the stored results belong to: the active EU list's file id,
     * or the simulated names, and the version of the designations entered by
     * hand. Null when there is no list to check against, or the EU list is
     * older than sepa.screening.eu.max_age_hours.
     */
    public function listRef(): ?string
    {
        $ref = $this->providerRef();
        $manual = ManualDesignations::version();

        return $ref !== null && $manual !== null ? $ref . '|manual:' . $manual : $ref;
    }

    private function providerRef(): ?string
    {
        $provider = (string) config('sepa.screening.provider', 'simulated');
        if ($provider === 'eu') {
            // A list that is out of date is no list: nothing checked against
            // it stays fresh, so the next check answers unavailable. A change
            // of any list changes the reference.
            $lists = SanctionsListSources::configured();
            $refs = [];
            foreach ($lists as $name) {
                $list = SanctionsListSources::fresh($name);
                if ($list === null) {
                    return null;
                }
                $refs[] = $name . ':' . $list->global_file_id;
            }

            return $refs === [] ? null : implode('|', $refs);
        }

        if ($provider === 'simulated') {
            return 'simulated:' . substr(hash('sha256', (string) json_encode(array_values((array) config('sepa.screening.simulated_names', [])))), 0, 16);
        }

        return $provider;
    }

    private function caseOpen(SepaCustomerScreening $row): bool
    {
        return $row->case_uuid !== null
            && SepaException::query()->where('uuid', $row->case_uuid)->where('status', SepaException::OPEN)->exists();
    }

    private function fresh(SepaCustomerScreening $row, User $user): bool
    {
        if ($row->status === SepaCustomerScreening::UNAVAILABLE || $row->checked_at === null || $row->subjects_hash === null) {
            return false;
        }

        $hours = max(1, (int) config('sepa.screening.customers.max_age_hours', 24));

        return $row->list_ref !== null
            && $row->list_ref === $this->listRef()
            && $row->checked_at->gte(now()->subHours($hours))
            && hash_equals($row->subjects_hash, self::subjectsHash($user, self::subjects($user, $this->identities->forUser($user))));
    }
}
