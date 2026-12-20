<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\Account\Models\Account;
use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\Auth\Services\AccountBlocker;
use App\Domain\CardIssuance\Models\Card;
use App\Domain\Compliance\Kyc\Models\BridgeCustomer;
use App\Domain\Sepa\Models\SepaCustomerScreening;
use App\Domain\Sepa\Models\SepaCustomerScreeningEvent;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Screening\ManualDesignations;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * Freezes a customer whom an operator confirmed as a listed person, on every
 * channel we run (legal review of 2026-12-18, point M1):
 *
 * - every account is frozen by staff, so the ledger refuses every posting
 *   but a deposit: incoming money still lands and stays. That is every
 *   account of the customer and of every business they own (accounts());
 * - the user is blocked (AccountBlocker), which ends every sign-in, token,
 *   API key and MCP grant. That stops the wallet sends we prepare and
 *   sponsor, conversions, card actions, exchange and transfers.
 *
 * What sits with partners (cards, the Bridge customer) and on-chain is not
 * ours to freeze; a case lists it for the operator. Applying it again
 * changes nothing while the freeze holds; it also completes a freeze that
 * stopped halfway. Lifting it is a deliberate operator step.
 */
final class SanctionsFreeze
{
    public const CASE_TYPE = 'customer_frozen';

    public const REASON_PREFIX = 'sanctions:';

    public function __construct(
        private readonly AccountBlocker $blocker,
        private readonly SepaExceptionQueue $exceptions,
    ) {
    }

    /**
     * Without an operator the system applies it again (enforceAll).
     */
    public function apply(User $customer, ?User $operator, ?SepaException $hitCase): void
    {
        // The block first: it ends every request at once, and the account
        // loop below may take longer.
        $blocked = false;
        if (! $customer->isBlocked()) {
            $this->blocker->block($customer, $operator, self::REASON_PREFIX . ' confirmed customer hit' . ($hitCase instanceof SepaException ? ', case ' . $hitCase->uuid : ''));
            $blocked = true;
        }

        $frozen = 0;
        foreach (self::accounts($customer) as $account) {
            if (! $account->frozen || $account->frozen_by_owner) {
                $account->recordFreeze(byStaff: true);
                $frozen++;
            }
        }

        $open = SepaException::query()->where('type', self::CASE_TYPE)->where('user_id', $customer->id)->where('status', SepaException::OPEN)->exists();
        if ($open && $frozen === 0 && ! $blocked) {
            return;
        }

        if (! $open) {
            $this->openCase($customer, $frozen);
        }

        SepaCustomerScreeningEvent::record($customer, 'frozen', [
            'operator_id' => $operator?->id,
            'note'        => "Accounts frozen: {$frozen}. Access blocked: " . ($blocked ? 'yes' : 'already') . '.',
        ]);
    }

    /**
     * The accounts the freeze covers: the customer's own, and every account
     * of every business organisation the customer owns, whoever of its
     * members holds it (point M5). Those are the accounts the customer
     * controls in the app (owner decision 2026-12-19): the owner of a
     * business creates its members. A team that is not a business
     * organisation is left out, because its owner cannot move the money of
     * its members, who sign in with their own credentials.
     *
     * @return Collection<int, Account>
     */
    public static function accounts(User $customer): Collection
    {
        $businesses = SepaBusinessCustomers::ownedBy($customer)->pluck('id');

        return Account::query()->withoutGlobalScopes()
            ->where(fn ($query) => $query->where('user_uuid', $customer->uuid)->orWhereIn('team_id', $businesses))
            ->orderBy('id')
            ->get();
    }

    /**
     * Apply the freeze again to every customer whose hit is confirmed: it
     * completes a freeze that stopped halfway, freezes accounts opened
     * since, puts back a freeze lifted without clearing the hit, and
     * freezes customers confirmed before the freeze existed. It changes
     * nothing while the freeze holds. Returns how many were checked.
     */
    public function enforceAll(): int
    {
        $checked = 0;
        SepaCustomerScreening::query()->whereNotNull('confirmed_at')->orderBy('id')->chunkById(200, function ($rows) use (&$checked): void {
            foreach ($rows as $row) {
                $customer = User::query()->find($row->user_id);
                if ($customer instanceof User) {
                    $this->apply($customer, null, null);
                    $checked++;
                }
            }
        });

        return $checked;
    }

    private function openCase(User $customer, int $frozen): void
    {
        $memberOf = $customer->teams()->where('teams.user_id', '!=', $customer->id)->where('teams.is_business_organization', true)->count();
        $this->exceptions->open(self::CASE_TYPE, null, [
            'user_id'              => $customer->id,
            'user_uuid'            => $customer->uuid,
            'accounts_frozen'      => $frozen,
            'cards'                => Card::query()->where('user_id', $customer->id)->count(),
            'wallet_addresses'     => BlockchainAddress::query()->where('user_uuid', $customer->uuid)->count(),
            'bridge_customer'      => BridgeCustomer::query()->where('user_id', $customer->id)->exists(),
            'member_of_businesses' => $memberOf,
            'note'                 => (ManualDesignations::isTransactionBan(CustomerScreening::blockingRow($customer)?->list_name)
                    ? 'Transactions with this customer are banned under Annex XIX of Council Regulation (EU) No 833/2014. No transaction with them may run, so their accounts here are frozen and their access is blocked. '
                        . 'The ban is not an asset freeze. Ask the lawyer how to end the relationship and pay out the balance. '
                    : 'This customer is confirmed as a listed person. Their accounts here are frozen and their access is blocked. ')
                . 'The accounts of every business they own are frozen as well. '
                . ($memberOf > 0
                    ? "The customer is also a member of businesses of other owners: {$memberOf}. Only the accounts held in the customer's name are frozen there. "
                        . 'If the customer owns, manages or represents one of those businesses, enter them as a person of it on the SEPA business customers page. '
                    : '')
                . 'Freeze their cards at the card provider and their Bridge customer as well. '
                . 'The customer holds the money in their own wallet addresses. We no longer prepare or sponsor their sends. '
                . 'Record the report to the authority on the customer\'s task under SEPA sanctions reports. '
                . 'To lift it after a proven mistake, clear the hit with sepa:customer-hit. Then unfreeze the accounts in the admin panel and run php artisan user:unblock.',
        ]);
    }
}
