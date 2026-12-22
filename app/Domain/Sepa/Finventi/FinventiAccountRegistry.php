<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Models\SepaAccountIban;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaFinventiAccount;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Domain\Sepa\Services\SepaIdentityCheck;
use App\Infrastructure\Database\Savepoint;
use App\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Registers our customers' SEPA IBANs with Finventi's Accounts API, which
 * Finventi requires before it processes payments for an account.
 *
 * Each IBAN is registered once as a private account, with our account id as
 * Finventi's clientAccountId and the customer's name as the holder name.
 * The idempotency key is stored before the call and reused for every repeat,
 * so an unclear answer is tried again without the risk of a second account.
 * An IBAN Finventi already has is taken as registered. When Finventi's free
 * account limit is reached, registering stops and the operator is told.
 *
 * Off unless SEPA_FINVENTI_REGISTER_ACCOUNTS is true. Business (LEGAL)
 * accounts are not registered here, because they need an organisation
 * identification we do not hold for them.
 */
final class FinventiAccountRegistry
{
    private const string LIMIT_CODE = 'FREE_ACCOUNT_CREATION_LIMIT_EXCEEDED';

    public function __construct(
        private readonly FinventiClient $client,
        private readonly SepaExceptionQueue $exceptions,
        private readonly SepaIdentityCheck $identity,
    ) {
    }

    public static function isEnabled(): bool
    {
        return (bool) config('sepa.enabled', false)
            && config('sepa.transport') === 'finventi'
            && (bool) config('sepa.finventi.register_accounts', false);
    }

    /**
     * The minute run: IBANs whose registration had an unclear answer, then
     * IBANs allocated in the last register_new_hours.
     *
     * @return array<string, int> the number of IBANs per outcome
     */
    public function registerNew(int $limit = 50): array
    {
        $since = now()->subHours(max(1, (int) config('sepa.finventi.register_new_hours', 24)));
        $pending = SepaFinventiAccount::query()->where('status', SepaFinventiAccount::PENDING)->orderBy('id')->limit($limit)->pluck('sepa_account_iban_id')->all();

        $rows = SepaAccountIban::query()->whereIn('id', $pending)->orderBy('id')->get()
            ->concat($this->unregistered($since, $limit));

        return $this->registerEach($rows->unique('id')->take($limit));
    }

    /**
     * The IBANs that are not registered and have not been refused, oldest
     * first. With $since, only those allocated from then on.
     *
     * @return Collection<int, SepaAccountIban>
     */
    public function unregistered(?Carbon $since, int $limit): Collection
    {
        $tenant = FinventiTenant::key();

        return SepaAccountIban::query()
            ->whereNotNull('iban')
            ->when($since !== null, fn ($query) => $query->where('created_at', '>=', $since))
            ->whereNotExists(fn (QueryBuilder $query) => $query
                ->from('sepa_finventi_accounts')
                ->whereColumn('sepa_finventi_accounts.sepa_account_iban_id', 'sepa_account_ibans.id')
                ->where('sepa_finventi_accounts.tenant_key', $tenant))
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * @param Collection<int, SepaAccountIban> $rows
     *
     * @return array<string, int> the number of IBANs per outcome
     */
    public function registerEach(Collection $rows): array
    {
        $counts = [SepaFinventiAccount::REGISTERED => 0, SepaFinventiAccount::PENDING => 0, SepaFinventiAccount::FAILED => 0];

        // After Finventi's account limit was reached, nothing is sent until
        // the operator has resolved that case.
        if ($this->limitReached()) {
            return $counts;
        }

        foreach ($rows as $row) {
            try {
                $outcome = $this->register($row);
            } catch (FinventiAccountLimitReached) {
                $counts[SepaFinventiAccount::FAILED]++;

                break;
            }
            $counts[$outcome]++;
        }

        return $counts;
    }

    /**
     * Register one IBAN. Returns the outcome: registered, pending (try again
     * later) or failed.
     *
     * @throws FinventiAccountLimitReached when Finventi's account limit is reached
     */
    public function register(SepaAccountIban $row): string
    {
        $registration = $this->registration($row);
        if ($registration->status !== SepaFinventiAccount::PENDING) {
            return $registration->status;
        }

        $holder = $this->holder($row);
        $name = $holder instanceof User ? $this->identity->verifiedName($holder) : null;
        if ($name === null && $holder instanceof User && $this->identity->required()) {
            // Never the display name: the holder's IBAN waits for their
            // identity check, and nothing is sent until then.
            return SepaFinventiAccount::PENDING;
        }
        if ($name === null) {
            return $this->fail($registration, 'The account holder has no name to register.');
        }

        try {
            $response = $this->client->createAccount([
                'accountType'       => 'PRIVATE',
                'accountHolderName' => $name,
                'clientAccountId'   => $row->account_uuid,
                'iban'              => $registration->iban,
            ], $registration->idempotency_key);
        } catch (FinventiAuthFailed | ConnectionException $e) {
            Log::warning('SEPA: an account could not be registered with Finventi now; it is tried again.', ['iban_id' => $row->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return SepaFinventiAccount::PENDING;
        }

        if ($response->successful()) {
            return $this->registered($registration, $response->json('id'));
        }

        $code = is_string($response->json('code')) ? mb_substr((string) $response->json('code'), 0, 80) : "HTTP {$response->status()}";

        if ($response->status() === 403 && $code === self::LIMIT_CODE) {
            $this->fail($registration, $code);
            if (! $this->limitReached()) {
                $this->exceptions->open('finventi_account_limit', null, [
                    'tenant_key' => FinventiTenant::key(),
                    'iban'       => $registration->iban,
                    'note'       => 'Finventi refused to register more accounts because the free account limit is reached. Agree the paid Accounts API with Finventi, resolve this case, then run sepa:finventi-register-accounts --retry-failed --apply.',
                ]);
            }

            throw new FinventiAccountLimitReached($code);
        }

        if ($response->status() === 400) {
            // Most often the IBAN is registered already, for example by an
            // earlier call whose answer was lost before we stored the key.
            $existing = $this->existing($registration->iban);
            if ($existing !== null) {
                return $this->registered($registration, $existing);
            }
        }

        if ($response->status() === 401 || $response->serverError()) {
            return SepaFinventiAccount::PENDING;
        }

        return $this->fail($registration, $code);
    }

    /**
     * True while the operator case about this tenant's account limit at
     * Finventi is open.
     */
    public function limitReached(): bool
    {
        return SepaException::query()
            ->where('type', 'finventi_account_limit')
            ->where('status', SepaException::OPEN)
            ->whereNested(fn (QueryBuilder $query) => $query->where('details->tenant_key', FinventiTenant::key()))
            ->exists();
    }

    private function registration(SepaAccountIban $row): SepaFinventiAccount
    {
        $found = SepaFinventiAccount::query()->where('sepa_account_iban_id', $row->id)->first();
        if ($found instanceof SepaFinventiAccount) {
            return $found;
        }

        try {
            return Savepoint::forModel(SepaFinventiAccount::class, fn () => SepaFinventiAccount::query()->create([
                'sepa_account_iban_id' => $row->id,
                'iban'                 => (string) $row->iban,
                'idempotency_key'      => FinventiIds::key('account', (string) $row->id),
                'status'               => SepaFinventiAccount::PENDING,
            ]));
        } catch (UniqueConstraintViolationException) {
            return SepaFinventiAccount::query()->where('sepa_account_iban_id', $row->id)->firstOrFail();
        }
    }

    /**
     * The account holder. Their verified name is registered, as on the
     * payments; the display name only where no identity check is required
     * (the demo).
     */
    private function holder(SepaAccountIban $row): ?User
    {
        $account = Account::query()->withoutGlobalScopes()->where('uuid', $row->account_uuid)->first();

        return $account instanceof Account ? User::query()->where('uuid', $account->user_uuid)->first() : null;
    }

    private function existing(string $iban): ?int
    {
        try {
            $response = $this->client->findAccounts($iban);
        } catch (FinventiAuthFailed | ConnectionException) {
            return null;
        }

        $accounts = $response->successful() ? $response->json('accounts') : null;
        foreach (is_array($accounts) ? $accounts : [] as $account) {
            if (is_array($account) && ($account['iban'] ?? null) === $iban && ($account['status'] ?? null) === 'OPEN' && is_int($account['id'] ?? null)) {
                return $account['id'];
            }
        }

        return null;
    }

    private function registered(SepaFinventiAccount $registration, mixed $id): string
    {
        $registration->update([
            'status'              => SepaFinventiAccount::REGISTERED,
            'finventi_account_id' => is_int($id) ? $id : null,
            'last_error'          => null,
        ]);

        return SepaFinventiAccount::REGISTERED;
    }

    private function fail(SepaFinventiAccount $registration, string $error): string
    {
        $registration->update(['status' => SepaFinventiAccount::FAILED, 'last_error' => mb_substr($error, 0, 300)]);
        Log::warning('SEPA: Finventi refused to register an account.', ['iban_id' => $registration->sepa_account_iban_id, 'error' => mb_substr($error, 0, 200)]);

        return SepaFinventiAccount::FAILED;
    }
}
