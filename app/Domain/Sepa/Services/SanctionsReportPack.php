<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\AuditLog;
use App\Domain\Sepa\Enums\SepaDirection;
use App\Domain\Sepa\Enums\SepaScheme;
use App\Domain\Sepa\Models\SepaAccountIban;
use App\Domain\Sepa\Models\SepaBusinessPerson;
use App\Domain\Sepa\Models\SepaBusinessProfile;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaCustomerScreeningEvent;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaPayment;
use App\Domain\Sepa\Models\SepaSanctionsList;
use App\Domain\Sepa\Models\SepaSanctionsName;
use App\Domain\Sepa\Models\SepaSanctionsReport;
use App\Domain\Sepa\Screening\ManualDesignations;
use App\Domain\Sepa\Screening\SanctionsBirthDates;
use App\Domain\Sepa\Screening\SanctionsListSources;
use App\Domain\Sepa\Screening\VerifiedIdentities;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Locale;

/**
 * The evidence pack for a report to the authority (legal review of
 * 2026-12-18, point M4): the customer's identity data, the list entry, the
 * amounts on the freezing date and today, the type of funds, the decisions
 * and the timeline. Written as plain text, so the compliance officer can copy
 * it into the authority's form. Only the compliance officer may build it,
 * and each build writes an audit row, because it holds personal data.
 */
final class SanctionsReportPack
{
    /** @var array<string, string> */
    private const array STATUS_WORDS = [
        'pending'   => 'waiting to be sent',
        'submitted' => 'sent and waiting for settlement',
        'settled'   => 'settled',
        'rejected'  => 'rejected',
        'received'  => 'received and not yet credited',
        'credited'  => 'credited to the customer',
        'unknown'   => 'in a state that is not known',
        'returned'  => 'returned',
        'frozen'    => 'frozen',
        'held'      => 'held',
    ];

    /** @var array<string, string> */
    private const array OUTCOME_WORDS = [
        'credited' => 'to credit the payment',
        'sent'     => 'to send the payment',
        'rejected' => 'to reject the payment',
        'frozen'   => 'to freeze the payment',
        'returned' => 'to return the payment',
    ];

    public function __construct(
        private readonly VerifiedIdentities $identities,
        private readonly SanctionsReports $reports,
    ) {
    }

    public function build(SepaSanctionsReport $report, User $operator): string
    {
        SanctionsReports::assertOfficer($operator);

        $payment = $report->payment;
        $customer = $report->customer;
        $case = SepaException::query()->find($report->exception_id);
        $details = $case instanceof SepaException ? (array) $case->details : [];

        $lines = ['# Sanctions report evidence pack', ''];
        $lines[] = 'This pack is for the report task ' . $report->uuid . '. ' . $operator->name . ' prepared it on ' . SanctionsReports::when(now()) . '.';

        $lines = [...$lines, '', '## The report', ''];
        $lines[] = match ($report->kind) {
            SepaSanctionsReport::KIND_CUSTOMER_HIT  => 'A customer matched an entry of the sanctions list. Their payments were stopped while the check was open.',
            SepaSanctionsReport::KIND_FROZEN_CREDIT => 'Money arrived for a customer who was already frozen under sanctions. The money was frozen too.',
            default                                 => 'A payment was held because a party to it matched an entry of the sanctions list.',
        };
        $lines[] = 'The hold started on ' . SanctionsReports::when($report->started_at) . '.';
        $lines[] = 'The report is due on ' . SanctionsReports::when($report->due_at) . '.';
        $lines[] = match ($report->status) {
            SepaSanctionsReport::REPORTED   => 'It was reported on ' . SanctionsReports::when($report->reported_at ?? now()) . ' with the reference ' . $report->authority_reference . '.',
            SepaSanctionsReport::NOT_NEEDED => 'It was closed without a report. The notes below say why.',
            default                         => 'It has not been reported yet.',
        };
        $lines[] = $report->aml_report_reference !== null
            ? 'The reference of the anti-money-laundering report is ' . $report->aml_report_reference . '.'
            : 'No anti-money-laundering report is recorded.';

        $lines = [...$lines, '', '## The customer', ''];
        if ($customer instanceof User) {
            $lines[] = 'The customer\'s name in our records is ' . $customer->name . '.';
            $identity = $this->identities->forUser($customer);
            $lines[] = $identity !== null
                ? 'Their identity check read the name ' . $identity->fullName()
                    . ($identity->birthDate !== null ? ', born on ' . $identity->birthDate : '')
                    . ($identity->nationality !== null ? ', with the nationality ' . $identity->nationality : '') . '.'
                : 'They have no completed identity check.';
            $lines[] = 'Their customer number is ' . $customer->uuid . ' and their email address is ' . $customer->email . '.';
            foreach ($this->ibans($customer) as $account => $iban) {
                $lines[] = 'Their account ' . $account . ' has the IBAN ' . $iban . '.';
            }
        } else {
            $lines[] = 'No customer of ours is linked to this hold.';
        }
        if ($customer instanceof User) {
            $lines = [...$lines, ...$this->businesses($customer, $details), ...$this->ownedTeams($customer)];
        }

        $lines = [...$lines, '', '## The list entry', ''];
        $entityKey = $this->entityKey($details, $payment, $report);
        $matched = $details['matched_name'] ?? (is_array($payment?->metadata['screening_hit'] ?? null) ? ($payment->metadata['screening_hit']['matched_name'] ?? null) : null);
        $list = $details['list'] ?? null;
        if ($entityKey !== null && str_starts_with($entityKey, ManualDesignations::KEY_PREFIX)) {
            $lines[] = 'The name ' . (is_string($matched) ? $matched : 'that hit') . ' matched a designation that an operator entered by hand.';
            $lines = [...$lines, ...$this->entry($entityKey)];
        } else {
            $lines[] = 'The name ' . (is_string($matched) ? $matched : 'that hit') . ' matched an entry of the ' . (is_string($list) ? $list : 'sanctions') . ' list.';
        }
        if ($entityKey !== null && ! str_starts_with($entityKey, ManualDesignations::KEY_PREFIX)) {
            $lines[] = 'The entry\'s number on the list is ' . (str_contains($entityKey, ':') ? substr($entityKey, strpos($entityKey, ':') + 1) : $entityKey) . '.';
            $lines = [...$lines, ...$this->entry($entityKey)];
        }

        $lines = [...$lines, '', '## The money', ''];
        $lines[] = match (true) {
            $payment instanceof SepaPayment && $payment->scheme === SepaScheme::SddCore        => 'The funds are the proceeds of a direct debit collection, held before they reached the customer\'s balance.',
            $payment instanceof SepaPayment && $payment->direction === SepaDirection::Incoming => 'The funds are an incoming credit transfer that was frozen before it reached the customer\'s balance.',
            $payment instanceof SepaPayment                                                    => 'The funds are an outgoing credit transfer that was held before it left the bank.',
            $report->kind === SepaSanctionsReport::KIND_CUSTOMER_HIT                           => 'The funds are the money on the customer\'s payment accounts.',
            default                                                                            => 'No payment record of ours is linked to this hold. The notes on the case describe the money.',
        };
        $lines[] = 'When the hold started, on ' . self::day($report->started_at) . ', the amounts were ' . self::amounts($report->amounts_at_start ?? []) . '.';
        if ($report->frozen_at !== null) {
            $lines[] = 'When the customer was frozen, on ' . self::day($report->frozen_at) . ', the amounts were ' . self::amounts($report->amounts_at_freeze ?? []) . '.';
        }
        $today = self::day(now());
        if ($payment instanceof SepaPayment) {
            $lines[] = 'Today, on ' . $today . ', the payment is ' . self::STATUS_WORDS[$payment->status->value] . '.';
        } elseif ($customer instanceof User) {
            $lines[] = 'Today, on ' . $today . ', the amounts are ' . self::amounts($this->reports->balances($customer->id)) . '.';
        }

        if ($payment instanceof SepaPayment) {
            $lines = [...$lines, '', '## The payment', ''];
            $lines[] = 'It is ' . ($payment->direction === SepaDirection::Incoming ? 'an incoming' : 'an outgoing') . ' payment of ' . bcdiv((string) $payment->amount_cents, '100', 2) . ' ' . $payment->currency . '.';
            $label = $payment->scheme->label();
            $acronym = preg_match('/^[A-Z0-9]{2,}/', $label) === 1;
            $label = $acronym ? $label : lcfirst($label);
            $lines[] = 'It was sent as ' . (! $acronym && preg_match('/^[aeiou]/', $label) === 1 ? 'an ' : 'a ') . $label . '.';
            $lines[] = 'The payer is ' . self::party($payment->debtor_name, $payment->direction === SepaDirection::Outgoing) . ', with the IBAN ' . $payment->debtor_iban . '.';
            $lines[] = 'The payee is ' . self::party($payment->creditor_name, $payment->direction === SepaDirection::Incoming) . ', with the IBAN ' . $payment->creditor_iban . ($payment->creditor_bic !== null && $payment->creditor_bic !== '' ? ' at the bank ' . $payment->creditor_bic : '') . '.';
            $lines[] = 'Its end-to-end reference is ' . $payment->end_to_end_id . '.';
            if ($payment->remittance_info !== null && $payment->remittance_info !== '') {
                $lines[] = 'Its remittance information is "' . $payment->remittance_info . '".';
            }
            $lines[] = 'It was created on ' . SanctionsReports::when($payment->created_at) . '.';
            $decision = $payment->metadata['freeze_decision'] ?? null;
            if (is_array($decision) && isset($decision['decided_at'])) {
                $lines[] = 'On ' . SanctionsReports::when(CarbonImmutable::parse((string) $decision['decided_at'])) . ', the freeze was confirmed as a true match.';
            }
        }

        $lines = [...$lines, '', '## The timeline', ''];
        foreach ($this->timeline($report, $case, $payment, $customer) as [$at, $text]) {
            $lines[] = SanctionsReports::when($at) . '. ' . $text;
        }

        if ($case instanceof SepaException && trim((string) $case->note) !== '') {
            $lines = [...$lines, '', '## The notes on the case', '', trim((string) $case->note)];
        }
        if (trim((string) $report->notes) !== '') {
            $lines = [...$lines, '', '## The notes on the report task', '', trim((string) $report->notes)];
        }

        SepaExceptionQueue::audit($operator, 'sepa.sanctions_report_pack', $payment, ['report_uuid' => $report->uuid]);

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<array{what: string, asset: string, amount: string}> $amounts
     */
    private static function amounts(array $amounts): string
    {
        if ($amounts === []) {
            return 'not known';
        }

        return implode(', ', array_map(static fn (array $row): string => $row['amount'] . ' ' . $row['asset'] . ($row['what'] !== 'payment' ? ' on account ' . $row['what'] : ''), $amounts));
    }

    /** A day, written out, in Vilnius time. */
    private static function day(DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->setTimezone(LithuanianCalendar::ZONE)->format('j F Y');
    }

    /** A party's name; an empty name on our side is our customer. */
    private static function party(string $name, bool $ours): string
    {
        $name = trim($name);

        return $name !== '' ? $name : ($ours ? 'our customer' : 'not given');
    }

    /**
     * @return array<string, string> IBAN by account
     */
    private function ibans(User $customer): array
    {
        $accounts = Account::query()->withoutGlobalScopes()->where('user_uuid', $customer->uuid)->pluck('uuid')->map(fn ($uuid): string => (string) $uuid)->all();

        return SepaAccountIban::query()->whereIn('account_uuid', $accounts)->whereNotNull('iban')->orderBy('account_uuid')->pluck('iban', 'account_uuid')->map(fn ($iban): string => (string) $iban)->all();
    }

    /**
     * @param array<string, mixed> $details
     */
    private function entityKey(array $details, ?SepaPayment $payment, SepaSanctionsReport $report): ?string
    {
        if (is_string($details['entity_key'] ?? null)) {
            return $details['entity_key'];
        }
        $hit = $payment?->metadata['screening_hit'] ?? null;
        if (is_array($hit) && is_string($hit['entity_key'] ?? null)) {
            return $hit['entity_key'];
        }
        if ($report->user_id !== null && $report->kind === SepaSanctionsReport::KIND_CUSTOMER_HIT) {
            $key = SepaCustomerScreening::query()->where('user_id', $report->user_id)->value('entity_key');

            return is_string($key) ? $key : null;
        }

        return null;
    }

    /**
     * The businesses the customer owns, with every person screened with
     * them, and which of them hit; then the businesses of other owners in
     * which the customer holds an account (point M5).
     *
     * @param array<string, mixed> $details the hit case's details
     *
     * @return list<string>
     */
    private function businesses(User $customer, array $details): array
    {
        $lines = [];
        foreach (SepaBusinessCustomers::ownedBy($customer) as $team) {
            $profile = SepaBusinessCustomers::profile($team);
            if (! $profile instanceof SepaBusinessProfile) {
                continue;
            }
            $lines[] = 'The customer owns the business ' . $profile->legal_name
                . ($profile->registration_number !== null ? ', with the registration number ' . $profile->registration_number : '')
                . ($profile->country !== null ? ', registered in ' . self::country($profile->country) : '') . '.';
            $lines = [...$lines, ...$this->persons($profile), ...$this->businessIbans($team, $customer)];
        }
        if (is_string($details['business'] ?? null)) {
            $lines[] = is_string($details['business_role'] ?? null)
                ? 'The name that hit is ' . (is_string($details['name'] ?? null) ? $details['name'] : 'a name') . ', the '
                    . $details['business_role'] . ' of ' . $details['business']
                    . (is_string($details['birth_date'] ?? null) ? ', born on ' . SanctionsBirthDates::describe($details['birth_date']) : '') . '.'
                : 'The name that hit is the company name ' . $details['business'] . '.';
        }

        foreach (SepaBusinessCustomers::withAccountsOf($customer) as $team) {
            $owner = User::query()->find($team->user_id);
            $profile = SepaBusinessCustomers::profile($team);
            $lines[] = 'The customer holds an account of the business ' . ($profile instanceof SepaBusinessProfile ? $profile->legal_name : $team->name) . '.';
            if ($owner instanceof User) {
                $lines[] = ($details['business_owner_id'] ?? null) === $owner->id
                    ? 'The owner of the business, ' . $owner->name . ', is the customer that matched the list. Their customer number is ' . $owner->uuid . '.'
                    : 'The owner of the business is ' . $owner->name . ', with the customer number ' . $owner->uuid . '.';
            }
            if ($profile instanceof SepaBusinessProfile) {
                $lines = [...$lines, ...$this->persons($profile)];
            }
        }

        return $lines === [] ? [] : ['', '## The business', '', ...$lines];
    }

    /**
     * The accounts that other members hold in a team the customer owns and
     * that is not a business organisation. The freeze covers them
     * (SanctionsFreeze::accounts); a business's are listed above.
     *
     * @return list<string>
     */
    private function ownedTeams(User $customer): array
    {
        $lines = [];
        $teams = Team::query()->where('user_id', $customer->id)->where('is_business_organization', false)->orderBy('id')->get();
        foreach ($teams as $team) {
            $accounts = Account::query()->withoutGlobalScopes()->where('team_id', $team->id)->where('user_uuid', '!=', $customer->uuid)
                ->orderBy('id')->pluck('uuid')->map(fn ($uuid): string => (string) $uuid)->all();
            if ($accounts === []) {
                continue;
            }
            $ibans = SepaAccountIban::query()->whereIn('account_uuid', $accounts)->whereNotNull('iban')->pluck('iban', 'account_uuid');
            $lines[] = 'The customer owns the team ' . $team->name . '. Other members hold these accounts in it, and the freeze covers them.';
            foreach ($accounts as $account) {
                $lines[] = '- The account ' . $account . (is_string($ibans[$account] ?? null) ? ', with the IBAN ' . $ibans[$account] : '') . '.';
            }
        }

        return $lines === [] ? [] : ['', '## The teams the customer owns', '', ...$lines];
    }

    /**
     * @return list<string>
     */
    private function persons(SepaBusinessProfile $profile): array
    {
        $persons = SepaBusinessCustomers::personsInForce($profile);
        if ($persons->isEmpty()) {
            return [];
        }
        $lines = ['The persons of the business screened with its owner are these.'];
        foreach ($persons as $person) {
            $lines[] = '- ' . $person->name . ', the ' . (SepaBusinessPerson::ROLES[$person->role] ?? $person->role)
                . ($person->shareInWords() !== null ? ' with a ' . $person->shareInWords() . ' share' : '')
                . ($person->birth_date !== null ? ', born on ' . SanctionsBirthDates::describe($person->birth_date) : '') . '.';
        }

        return $lines;
    }

    /**
     * The IBANs of the business's accounts that its members hold; the
     * owner's own are listed with the customer.
     *
     * @return list<string>
     */
    private function businessIbans(Team $team, User $owner): array
    {
        $accounts = Account::query()->withoutGlobalScopes()->where('team_id', $team->id)->where('user_uuid', '!=', $owner->uuid)
            ->pluck('uuid')->map(fn ($uuid): string => (string) $uuid)->all();

        return array_values(SepaAccountIban::query()->whereIn('account_uuid', $accounts)->whereNotNull('iban')->orderBy('account_uuid')->get()
            ->map(fn (SepaAccountIban $row): string => 'The account ' . $row->account_uuid . ' of the business, held by one of its members, has the IBAN ' . $row->iban . '.')
            ->all());
    }

    private static function country(string $code): string
    {
        $name = class_exists(Locale::class) ? Locale::getDisplayRegion('-' . $code, 'en') : '';

        return $name !== '' && $name !== $code ? $name : $code;
    }

    /**
     * What the active European Union list says about the entry.
     *
     * @return list<string>
     */
    private function entry(string $entityKey): array
    {
        if (str_starts_with($entityKey, ManualDesignations::KEY_PREFIX)) {
            return ManualDesignations::describe(substr($entityKey, strlen(ManualDesignations::KEY_PREFIX)));
        }
        $imported = SanctionsListSources::forEntityKey($entityKey);
        if ($imported === null) {
            return [];
        }
        [$listName, $entityId] = $imported;
        $list = SepaSanctionsList::active(SanctionsListSources::LISTS[$listName]['source']);
        $rows = $list !== null ? SepaSanctionsName::query()->where('list_id', $list->id)->where('entity_id', $entityId)->get() : collect();
        if ($rows->isEmpty()) {
            return ['The entry is not on the list that is active now.'];
        }

        $first = $rows->firstOrFail();
        $lines = ['The names on the entry are ' . $rows->pluck('whole_name')->unique()->implode('; ') . '.'];
        $birthDates = $rows->pluck('birth_dates')->filter()->map(fn ($dates): string => is_array($dates) ? implode(',', $dates) : (string) $dates)->unique()->first();
        if (is_string($birthDates) && $birthDates !== '') {
            $lines[] = 'The birth dates on the entry are ' . SanctionsBirthDates::describe($birthDates) . '.';
        }
        if ($first->eu_reference !== null) {
            $lines[] = ($listName === 'eu' ? 'The entry\'s reference in the regulation is ' : 'The entry\'s reference on the ' . SanctionsListSources::LISTS[$listName]['title'] . ' is ') . $first->eu_reference . '.';
        }
        $amended = $rows->pluck('amended_on')->filter()->max();
        if ($amended instanceof DateTimeInterface) {
            $lines[] = 'The entry was last amended on ' . self::day($amended) . '.';
        }

        return $lines;
    }

    /**
     * @return list<array{0: DateTimeInterface, 1: string}>
     */
    private function timeline(SepaSanctionsReport $report, ?SepaException $case, ?SepaPayment $payment, ?User $customer): array
    {
        $events = [];
        if ($payment instanceof SepaPayment) {
            $events[] = [$payment->created_at, 'The payment was created.'];
        }
        if ($case instanceof SepaException && $case->created_at !== null) {
            $events[] = [$case->created_at, 'The sanctions case was opened.'];
            if ($case->status !== SepaException::OPEN && $case->updated_at !== null) {
                $events[] = [$case->updated_at, 'The sanctions case was closed.'];
            }
        }
        if ($customer instanceof User) {
            // A routine check that found nothing is left out.
            $meaning = [
                SepaCustomerScreening::HIT => 'The customer matched an entry of the list.',
                'confirmed'                => 'An operator confirmed that the customer is the listed person.',
                'frozen'                   => 'The customer\'s accounts were frozen and their access was blocked.',
                'cleared'                  => 'An operator cleared the customer\'s match.',
            ];
            $customerEvents = SepaCustomerScreeningEvent::query()->where('user_id', $customer->id)->whereIn('event', array_keys($meaning))->orderBy('id')->get();
            foreach ($customerEvents as $event) {
                $events[] = [$event->created_at, $meaning[$event->event] . ($event->note !== null && $event->note !== '' ? ' The note says: ' . $event->note : '')];
            }
        }
        if ($payment instanceof SepaPayment) {
            $audits = AuditLog::query()->where('auditable_type', SepaPayment::class)->where('auditable_id', (string) $payment->id)->where('tags', 'sepa')->orderBy('id')->get();
            foreach ($audits as $audit) {
                $metadata = (array) $audit->metadata;
                $note = is_string($metadata['note'] ?? null) ? ' The note says: ' . $metadata['note'] : '';
                $authorised = is_string($metadata['authorisation'] ?? null) ? ' It was released under the authority\'s authorisation ' . $metadata['authorisation'] . '.' : '';
                $events[] = [$audit->created_at ?? now(), match ($audit->action) {
                    'sepa.payment_decided'            => 'An operator decided ' . (self::OUTCOME_WORDS[is_string($metadata['outcome'] ?? null) ? $metadata['outcome'] : ''] ?? 'on the payment') . '.' . $authorised . $note,
                    'sepa.finventi_received_released' => 'An operator released the money to the customer.' . $authorised . $note,
                    'sepa.freeze_confirmed'           => 'An operator confirmed the freeze as a true match.' . $note,
                    'sepa.approval_requested'         => 'An operator asked for a second approval.',
                    'sepa.approval_approved'          => 'A second operator approved the request.',
                    'sepa.approval_rejected'          => 'A second operator refused the request.',
                    'sepa.sanctions_report_recorded'  => 'The report to the authority was recorded.',
                    'sepa.sanctions_report_closed'    => 'The report task was closed without a report.',
                    'sepa.sanctions_report_pack'      => 'The evidence pack was prepared.',
                    default                           => 'An operator acted on the payment.' . $note,
                }];
            }
        }
        $events[] = [$report->created_at ?? now(), 'The report task was opened.'];
        usort($events, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $events;
    }
}
