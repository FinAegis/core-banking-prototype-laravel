<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Exceptions\SepaOperatorRefused;
use App\Domain\Sepa\Models\SepaAccountIban;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Screening\ScreeningClearances;
use App\Domain\Sepa\Screening\ScreeningGate;
use App\Domain\Sepa\Screening\ScreeningResult;
use App\Domain\Sepa\Screening\ScreeningSubject;
use App\Domain\User\Models\UserProfile;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Checks our own SEPA customers against the sanctions list. A provider that
 * offers instant payments must do so right after every list change and at
 * least once a day, and may then not check the payer or the payee of an
 * instant payment one by one (Regulation (EU) No 260/2012, Article 5d).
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

    public function __construct(
        private readonly ScreeningGate $gate,
        private readonly ScreeningClearances $clearances,
        private readonly SepaExceptionQueue $exceptions,
    ) {
    }

    /**
     * Whether this customer may send and receive SEPA money now.
     */
    public function status(User $user): string
    {
        $row = SepaCustomerScreening::query()->where('user_id', $user->id)->first();
        if ($row instanceof SepaCustomerScreening && $row->confirmed_at !== null) {
            return self::BLOCKED;
        }

        if (! $row instanceof SepaCustomerScreening || ! $this->fresh($row)) {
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
        $birthDate = self::birthDate($user);
        $key = ScreeningClearances::customerKey($user, $birthDate);
        $result = $this->gate->check(new ScreeningSubject(
            'customer',
            mb_substr(trim((string) $user->name), 0, 140),
            '',
            0,
            null,
            $birthDate,
            $this->clearances->keysFor($key),
        ));

        $row = SepaCustomerScreening::query()->firstOrNew(['user_id' => $user->id]);
        $wasHit = $row->exists && $row->status === SepaCustomerScreening::HIT;

        if ($result->outcome === ScreeningResult::HIT) {
            if (! $wasHit || $row->entity_key !== $result->entityKey) {
                $case = $this->exceptions->open(self::CASE_TYPE, null, [
                    'user_id'      => $user->id,
                    'user_uuid'    => $user->uuid,
                    'name'         => (string) $user->name,
                    'birth_date'   => $birthDate,
                    'list'         => $result->listName,
                    'matched_name' => $result->matchedName,
                    'entity_key'   => $result->entityKey,
                ]);
                $row->case_uuid = $case->uuid;
            }
            $row->status = SepaCustomerScreening::HIT;
            $row->entity_key = $result->entityKey;
            $row->matched_name = $result->matchedName !== null ? mb_substr($result->matchedName, 0, 600) : null;
            $row->list_name = $result->listName !== null ? mb_substr($result->listName, 0, 100) : null;
        } elseif ($result->outcome === ScreeningResult::CLEAR && $wasHit && $this->caseOpen($row)) {
            // An undecided hit stays until an operator decides it, even when
            // the name was changed since.
        } elseif ($result->outcome === ScreeningResult::CLEAR) {
            $row->status = SepaCustomerScreening::CLEAR;
            $row->entity_key = null;
            $row->matched_name = null;
            $row->list_name = null;
        } elseif (! $wasHit) {
            $row->status = SepaCustomerScreening::UNAVAILABLE;
        }

        $row->list_ref = $this->listRef();
        $row->checked_at = now();
        $row->save();

        return $row;
    }

    /**
     * Check every customer who has a SEPA IBAN.
     *
     * @return array{clear: int, hit: int, unavailable: int}
     */
    public function screenAll(): array
    {
        $clear = 0;
        $hit = 0;
        $unavailable = 0;

        $accounts = Account::query()->withoutGlobalScopes()
            ->whereIn('uuid', SepaAccountIban::query()->select('account_uuid'))
            ->select('user_uuid');

        User::query()->whereIn('uuid', $accounts)->orderBy('id')->chunkById(200, function ($users) use (&$clear, &$hit, &$unavailable): void {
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

        return ['clear' => $clear, 'hit' => $hit, 'unavailable' => $unavailable];
    }

    /**
     * The operator's decision on a listed customer. "cleared": the customer
     * is not the listed one; an allow-list entry is stored for their current
     * name and birth date and they are checked again. "confirmed": the
     * customer is the listed one and stays blocked; the case stays open for
     * the report to the authority.
     */
    public function decide(User $customer, string $decision, User $operator, string $note): string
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

        $case = $row->case_uuid !== null
            ? SepaException::query()->where('uuid', $row->case_uuid)->where('status', SepaException::OPEN)->first()
            : null;

        if ($decision === 'confirmed') {
            $row->forceFill(['confirmed_at' => now()])->save();
            if ($case instanceof SepaException) {
                $this->exceptions->note($case, 'Confirmed as the listed subject: ' . $note);
            }
            SepaExceptionQueue::audit($operator, 'sepa.customer_hit_confirmed', null, ['user_id' => $customer->id, 'entity_key' => $row->entity_key, 'note' => $note]);

            return self::BLOCKED;
        }

        if ($row->entity_key !== null) {
            $this->clearances->add(
                ScreeningClearances::CUSTOMER,
                ScreeningClearances::customerKey($customer, self::birthDate($customer)),
                (string) $customer->name,
                $row->entity_key,
                (string) $row->matched_name,
                $note,
                $operator,
            );
        }
        $row->forceFill(['confirmed_at' => null])->save();
        SepaExceptionQueue::audit($operator, 'sepa.customer_hit_cleared', null, ['user_id' => $customer->id, 'entity_key' => $row->entity_key, 'note' => $note]);
        if ($case instanceof SepaException) {
            $this->exceptions->resolve($case, $operator, $note);
        }

        // Checked again at once: another list entry may still hit.
        $this->screen($customer);

        return $this->status($customer);
    }

    /**
     * The list the stored results belong to: the active EU list's file id,
     * or the simulated names. Null when there is no list to check against,
     * or the EU list is older than sepa.screening.eu.max_age_hours.
     */
    public function listRef(): ?string
    {
        $provider = (string) config('sepa.screening.provider', 'simulated');
        if ($provider === 'eu') {
            $list = SepaSanctionsList::active(SepaSanctionsList::SOURCE_EU);
            $maxAge = max(1, (int) config('sepa.screening.eu.max_age_hours', 48));

            // A list that is out of date is no list: nothing checked against
            // it stays fresh, so the next check answers unavailable.
            if ($list === null || $list->checked_at === null || $list->checked_at->lt(now()->subHours($maxAge))) {
                return null;
            }

            return 'eu:' . $list->global_file_id;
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

    private function fresh(SepaCustomerScreening $row): bool
    {
        if ($row->status === SepaCustomerScreening::UNAVAILABLE || $row->checked_at === null) {
            return false;
        }

        $hours = max(1, (int) config('sepa.screening.customers.max_age_hours', 24));

        return $row->list_ref !== null
            && $row->list_ref === $this->listRef()
            && $row->checked_at->gte(now()->subHours($hours));
    }

    /**
     * The customer's birth date (Y-m-d) from their profile. A profile that
     * cannot be read gives none, which only ever keeps a hit.
     */
    private static function birthDate(User $user): ?string
    {
        try {
            $date = UserProfile::query()->where('user_id', $user->id)->value('date_of_birth');
        } catch (Throwable $e) {
            Log::warning('SEPA: the birth date of a customer could not be read for screening.', ['user_id' => $user->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }

        if ($date instanceof DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}/', $date) === 1 ? substr($date, 0, 10) : null;
    }
}
