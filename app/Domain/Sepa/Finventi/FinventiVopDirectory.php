<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use App\Domain\Account\Models\Account;
use App\Domain\Auth\Services\PrivyAccountLinker;
use App\Domain\Sepa\Models\SepaAccountIban;
use App\Domain\Sepa\Models\SepaFinventiVopEntry;
use App\Domain\Sepa\Payee\VerifiedHolderNames;
use App\Domain\Sepa\Services\SepaExceptionQueue;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Keeps Finventi's payee check list of our customers up to date. When
 * another bank checks a name against one of our IBANs, Finventi answers from
 * this list, which we fill through its account data import service.
 *
 * Each run compares our SEPA IBANs and their holders' names with what we
 * last sent: a new IBAN is added, a changed name is sent again, and the IBAN
 * of a holder who is gone or deleted their account is taken off. The name
 * is the verified legal name from the holder's latest completed identity
 * check, never the display name; a holder without one is not listed.
 * Adding, updating and taking off are each safe to repeat, so an unclear
 * answer, an outage of the service or of its auth server is simply tried
 * again by the next run. A batch that Finventi refuses as a whole is split
 * until only the entry it refuses is left, with at most
 * SPLIT_CALLS_PER_RUN calls a run, so that a refusal of every entry cannot
 * make thousands of calls. A new name that Finventi refuses is tried again
 * after 15, 30, 60 and 120 minutes; after the fifth refusal an operator
 * gets one case and the name is not sent again until it changes. Only a
 * keyed hash of each name is stored here, never the name.
 *
 * The rows are kept per Finventi tenant. After a change of tenant the old
 * tenant's list still holds our IBANs; each run warns about them, and they
 * are taken off with that tenant's settings and removeAll().
 *
 * Off unless SEPA is on and SEPA_FINVENTI_VOP_DIRECTORY is true.
 */
final class FinventiVopDirectory
{
    /** Finventi takes holder names of at most this many characters. */
    public const int NAME_LENGTH = 70;

    /** Calls one run may make to find the entries of refused batches. */
    public const int SPLIT_CALLS_PER_RUN = 50;

    /** Refusals of one new name before an operator gets a case. */
    public const int NAME_UPDATE_ATTEMPTS = 5;

    /** The pause after the first refusal of a new name; it doubles after each. */
    private const int NAME_RETRY_MINUTES = 15;

    private int $splitCalls = 0;

    /**
     * A customer who deleted their account keeps a row with a made-up name
     * and this address (GdprService::anonymizeUser). Their IBAN is taken off.
     */
    private const string ERASED_EMAIL_SUFFIX = '@anonymized.local';

    public function __construct(
        private readonly FinventiVopClient $client,
        private readonly SepaExceptionQueue $exceptions,
        private readonly VerifiedHolderNames $verifiedNames,
    ) {
    }

    public static function isEnabled(): bool
    {
        return (bool) config('sepa.enabled', false)
            && (bool) config('sepa.finventi.vop.directory', false);
    }

    /**
     * The work the next run would do, without calling Finventi.
     *
     * @return array{add: int, update: int, remove: int}
     */
    public function pending(): array
    {
        $work = $this->work($this->maxPerRun());

        return ['add' => count($work['add']), 'update' => count($work['update']), 'remove' => count($work['remove'])];
    }

    /**
     * The IBANs still on the list of another Finventi tenant than the one
     * configured now, by tenant key. They were listed before the tenant
     * changed, and only a run with that tenant's settings can take them off.
     *
     * @return array<string, int>
     */
    public function otherTenants(): array
    {
        $counts = [];
        SepaFinventiVopEntry::query()->withoutGlobalScopes()
            ->where('tenant_key', '!=', FinventiTenant::key())
            ->where('status', '!=', SepaFinventiVopEntry::REMOVED)
            ->selectRaw('tenant_key, count(*) as entries')
            ->groupBy('tenant_key')
            ->orderBy('tenant_key')
            ->get()
            ->each(function (SepaFinventiVopEntry $row) use (&$counts): void {
                $counts[$row->tenant_key] = (int) $row->getAttribute('entries');
            });

        return $counts;
    }

    /**
     * How many IBANs removeAll() would take off, without calling Finventi.
     */
    public function removeAllCount(): int
    {
        return SepaFinventiVopEntry::query()->where('status', '!=', SepaFinventiVopEntry::REMOVED)->count();
    }

    /**
     * Take every IBAN we listed off the list of the configured tenant, for
     * example before leaving that tenant. Stops early like a normal run;
     * a later call goes on with what is left.
     *
     * @return array{listed: int, removed: int, failed: int, stopped: string|null, refused: bool}
     */
    public function removeAll(): array
    {
        $result = ['listed' => 0, 'removed' => 0, 'failed' => 0, 'stopped' => null, 'refused' => false];

        try {
            SepaFinventiVopEntry::query()
                ->where('status', '!=', SepaFinventiVopEntry::REMOVED)
                ->orderBy('id')
                ->chunkById($this->batchSize(), function (Collection $entries) use (&$result): void {
                    /** @var Collection<int, SepaFinventiVopEntry> $entries */
                    /** @var list<array{row: SepaAccountIban, name: string|null, hash: string|null}> $batch */
                    $batch = $entries->map(fn (SepaFinventiVopEntry $entry): array => [
                        // The IBAN as it was sent to Finventi, even when its
                        // row is gone since.
                        'row'  => (new SepaAccountIban())->forceFill(['id' => $entry->sepa_account_iban_id, 'iban' => $entry->iban]),
                        'name' => null,
                        'hash' => null,
                    ])->values()->all();
                    $this->remove($batch, $result);
                });
        } catch (FinventiVopStopped $stop) {
            $result['stopped'] = $stop->getMessage();
            $result['refused'] = $stop->refused;
            $log = $stop->refused ? 'error' : 'warning';
            Log::{$log}('SEPA: taking our IBANs off the Finventi payee check list stopped; run it again to go on.', ['reason' => $stop->getMessage()]);
        }

        return $result;
    }

    /**
     * Make refused IBANs try again on the next run.
     */
    public function retryFailed(): int
    {
        return SepaFinventiVopEntry::query()->where('status', SepaFinventiVopEntry::FAILED)->update([
            'name_hash'         => null,
            'update_attempts'   => 0,
            'refused_name_hash' => null,
            'retry_at'          => null,
        ]);
    }

    /**
     * One run. Stops early when Finventi cannot be reached or refuses us;
     * what is left is done by a later run.
     *
     * @return array{listed: int, removed: int, failed: int, stopped: string|null, refused: bool}
     */
    public function sync(): array
    {
        $result = ['listed' => 0, 'removed' => 0, 'failed' => 0, 'stopped' => null, 'refused' => false];
        $work = $this->work($this->maxPerRun());
        $this->splitCalls = 0;

        try {
            foreach (array_chunk($work['add'], $this->batchSize()) as $batch) {
                $this->add($batch, $result);
            }
            foreach ($work['update'] as $item) {
                $this->update($item, $result);
            }
            foreach (array_chunk($work['remove'], $this->batchSize()) as $batch) {
                $this->remove($batch, $result);
            }
        } catch (FinventiVopStopped $stop) {
            $result['stopped'] = $stop->getMessage();
            $result['refused'] = $stop->refused;
            $log = $stop->refused ? 'error' : 'warning';
            Log::{$log}('SEPA: the Finventi payee check list run stopped; a later run goes on.', ['reason' => $stop->getMessage()]);
        }

        return $result;
    }

    /**
     * @param list<array{row: SepaAccountIban, name: string|null, hash: string|null}> $batch
     * @param array{listed: int, removed: int, failed: int, stopped: string|null, refused: bool} $result
     *
     * @param bool $split whether this call is half of a refused batch
     *
     * @throws FinventiVopStopped
     */
    private function add(array $batch, array &$result, bool $split = false): void
    {
        if ($split && ++$this->splitCalls > self::SPLIT_CALLS_PER_RUN) {
            // A refusal of every entry, for example after a change of the
            // import format, would otherwise take a call per entry.
            throw new FinventiVopStopped('Finventi refused the account import for more entries than one run looks into. Check what Finventi refuses before the next run.', true);
        }

        $byIban = [];
        foreach ($batch as $item) {
            $byIban[(string) $item['row']->iban] = $item;
        }

        // Recorded before the call: if the answer is lost, Finventi may have
        // the IBAN, so a holder who is gone by the next run is taken off.
        foreach ($batch as $item) {
            $this->mark($item, SepaFinventiVopEntry::PENDING, null);
        }

        $response = $this->call(fn (): Response => $this->client->importAccounts(array_values(array_map(fn (array $item): array => [
            'iban'                 => (string) $item['row']->iban,
            'account_holder_names' => [(string) $item['name']],
            'client_id'            => $item['row']->account_uuid,
        ], $batch))));

        if ($response->status() === 400) {
            if (count($batch) > 1) {
                // One bad entry refuses the whole batch. Each half is sent
                // apart, so that only the bad entry stays refused.
                $half = intdiv(count($batch), 2);
                $this->add(array_slice($batch, 0, $half), $result, true);
                $this->add(array_slice($batch, $half), $result, true);

                return;
            }

            foreach ($batch as $item) {
                $this->mark($item, SepaFinventiVopEntry::FAILED, $item['hash'], $this->problem($response));
                $result['failed']++;
            }

            return;
        }

        if (! $response->successful() || (! is_array($response->json('imported_entries')) && ! is_array($response->json('failed_entries')))) {
            // Not an answer of the import service, for example a wrong
            // address. Nothing more is sent until an operator looks.
            throw new FinventiVopStopped('The Finventi account import gave an answer it does not know: ' . $this->problem($response) . '. Check SEPA_FINVENTI_VOP_API_URL.', true);
        }

        foreach ($this->list($response->json('imported_entries')) as $entry) {
            $item = $byIban[$entry['iban'] ?? ''] ?? null;
            if ($item !== null) {
                $this->mark($item, SepaFinventiVopEntry::LISTED, $item['hash']);
                $result['listed']++;
            }
        }

        foreach ($this->list($response->json('failed_entries')) as $entry) {
            $item = $byIban[$entry['iban'] ?? ''] ?? null;
            if ($item === null) {
                continue;
            }
            $reason = $this->reason($entry['reasons'] ?? null);
            if (str_contains(mb_strtolower($reason), 'already exists')) {
                // Added earlier, maybe by a run whose answer was lost: the
                // import keeps the old name, so the current one is sent.
                $this->update($item, $result, false);

                continue;
            }
            $this->mark($item, SepaFinventiVopEntry::FAILED, $item['hash'], $reason);
            $result['failed']++;
        }
    }

    /**
     * @param array{row: SepaAccountIban, name: string|null, hash: string|null} $item
     * @param array{listed: int, removed: int, failed: int, stopped: string|null, refused: bool} $result
     *
     * @throws FinventiVopStopped
     */
    private function update(array $item, array &$result, bool $addWhenUnknown = true): void
    {
        // Recorded before the call: if the answer is lost, Finventi may hold
        // either name, so the next run sends the name again.
        $this->mark($item, SepaFinventiVopEntry::PENDING, null);

        $response = $this->call(fn (): Response => $this->client->updateAccount((string) $item['row']->iban, (string) $item['name']));

        if ($response->successful()) {
            $this->mark($item, SepaFinventiVopEntry::LISTED, $item['hash']);
            $result['listed']++;

            return;
        }

        if ($response->status() === 404) {
            if ($addWhenUnknown) {
                // Finventi no longer has the IBAN, so it is added again.
                $this->add([$item], $result);

                return;
            }

            $this->mark($item, SepaFinventiVopEntry::FAILED, $item['hash'], $this->problem($response));
            $result['failed']++;

            return;
        }

        // Refused: Finventi keeps the IBAN under the old name and answers
        // other banks with it. No name is kept as sent, and the new name is
        // sent again after a pause that doubles each time. After the last
        // attempt an operator gets a case, and the name is not sent again
        // until it changes.
        $entry = SepaFinventiVopEntry::query()->where('sepa_account_iban_id', $item['row']->id)->first();
        $attempts = $entry instanceof SepaFinventiVopEntry && $entry->refused_name_hash !== null && $entry->refused_name_hash === $item['hash']
            ? $entry->update_attempts + 1
            : 1;
        $lastAttempt = $attempts >= self::NAME_UPDATE_ATTEMPTS;
        $problem = 'Finventi refused the new name and still answers with the old name. ' . $this->problem($response);

        $this->mark($item, SepaFinventiVopEntry::FAILED, null, $problem, [
            'update_attempts'   => $attempts,
            'refused_name_hash' => $item['hash'],
            'retry_at'          => $lastAttempt ? null : now()->addMinutes(self::NAME_RETRY_MINUTES * 2 ** ($attempts - 1)),
        ]);
        $result['failed']++;

        if ($lastAttempt) {
            $this->exceptions->openOnceFor('finventi_vop_name_refused', 'vop_refusal', FinventiTenant::key() . ':' . $item['row']->id . ':' . substr((string) $item['hash'], 0, 16), [
                'iban'                 => (string) $item['row']->iban,
                'sepa_account_iban_id' => $item['row']->id,
                'attempts'             => $attempts,
                'error'                => mb_substr($problem, 0, 300),
                'note'                 => 'Finventi refused the new holder name of this IBAN ' . $attempts . ' times and still answers other banks with the old name. It is not sent again until the name changes or an operator runs sepa:finventi-vop-directory --retry-failed. Check the name, or ask Finventi why it refuses it.',
            ]);
        }
    }

    /**
     * @param list<array{row: SepaAccountIban, name: string|null, hash: string|null}> $batch
     * @param array{listed: int, removed: int, failed: int, stopped: string|null, refused: bool} $result
     *
     * @throws FinventiVopStopped
     */
    private function remove(array $batch, array &$result): void
    {
        $byIban = [];
        foreach ($batch as $item) {
            $byIban[(string) $item['row']->iban] = $item;
        }

        $response = $this->call(fn (): Response => $this->client->deleteAccounts(array_keys($byIban)));
        if (! $response->successful()) {
            foreach ($batch as $item) {
                $this->mark($item, SepaFinventiVopEntry::FAILED, null, $this->problem($response));
                $result['failed']++;
            }

            return;
        }

        $gone = $response->json('deleted_ibans');
        foreach (is_array($gone) ? $gone : [] as $iban) {
            if (is_string($iban) && isset($byIban[$iban])) {
                $this->mark($byIban[$iban], SepaFinventiVopEntry::REMOVED, null);
                $result['removed']++;
            }
        }

        foreach ($this->list($response->json('failed_entries')) as $entry) {
            $item = $byIban[$entry['iban'] ?? ''] ?? null;
            if ($item === null) {
                continue;
            }
            $reason = $this->reason($entry['reason'] ?? null);
            if (str_contains(mb_strtolower($reason), 'not found')) {
                // Finventi does not have it, which is what we wanted.
                $this->mark($item, SepaFinventiVopEntry::REMOVED, null);
                $result['removed']++;

                continue;
            }
            $this->mark($item, SepaFinventiVopEntry::FAILED, null, $reason);
            $result['failed']++;
        }
    }

    /**
     * Make one call. An unreachable service or auth server, a server error
     * or a refusal of our credentials stops the run; any other answer is
     * returned.
     *
     * @param callable(): Response $call
     *
     * @throws FinventiVopStopped
     */
    private function call(callable $call): Response
    {
        try {
            $response = $call();
        } catch (ConnectionException $e) {
            throw new FinventiVopStopped('Finventi could not be reached: ' . mb_substr($e->getMessage(), 0, 150), false);
        } catch (FinventiAuthFailed $e) {
            // An auth server that cannot give a token now is an outage like
            // any other; missing or refused credentials need an operator.
            throw new FinventiVopStopped($e->getMessage(), ! $e->temporary);
        }

        if ($response->status() === 401 || $response->status() === 403) {
            throw new FinventiVopStopped("Finventi refused our payee check client with HTTP {$response->status()}.", true);
        }
        if ($response->serverError() || $response->status() === 429) {
            throw new FinventiVopStopped("Finventi answered HTTP {$response->status()}.", false);
        }

        return $response;
    }

    /**
     * What to send, oldest IBAN first, at most $max items in all.
     *
     * @return array{add: list<array{row: SepaAccountIban, name: string|null, hash: string|null}>, update: list<array{row: SepaAccountIban, name: string|null, hash: string|null}>, remove: list<array{row: SepaAccountIban, name: string|null, hash: string|null}>}
     */
    private function work(int $max): array
    {
        $work = ['add' => [], 'update' => [], 'remove' => []];
        $count = 0;

        SepaAccountIban::query()->whereNotNull('iban')->orderBy('id')->chunkById(500, function (Collection $rows) use (&$work, &$count, $max): bool {
            /** @var Collection<int, SepaAccountIban> $rows */
            $holders = Account::query()->withoutGlobalScopes()->whereIn('uuid', $rows->pluck('account_uuid')->all())->pluck('user_uuid', 'uuid');
            // The verified legal name from the holder's identity check, never
            // the display name the customer chose (legal review 2026-12-18).
            $holderUsers = User::query()->whereIn('uuid', $holders->values()->filter()->all())->get(['id', 'uuid', 'email'])
                ->reject(fn (User $user): bool => str_ends_with(mb_strtolower((string) $user->email), self::ERASED_EMAIL_SUFFIX));
            $names = collect($this->verifiedNames->forUsers($holderUsers));
            $entries = SepaFinventiVopEntry::query()->whereIn('sepa_account_iban_id', $rows->pluck('id')->all())->get()->keyBy('sepa_account_iban_id');

            foreach ($rows as $row) {
                $userUuid = $holders->get($row->account_uuid);
                $name = $this->holderName(is_string($userUuid) ? $names->get($userUuid) : null);
                $item = ['row' => $row, 'name' => $name, 'hash' => $name === null ? null : $this->hash($name)];
                $action = $this->action($entries->get($row->id), $item['hash']);
                if ($action === null) {
                    continue;
                }
                match ($action) {
                    'add'    => $work['add'][] = $item,
                    'update' => $work['update'][] = $item,
                    default  => $work['remove'][] = $item,
                };
                if (++$count >= $max) {
                    return false;
                }
            }

            return true;
        });

        return $work;
    }

    /**
     * add, update, remove, or null when nothing is to be done.
     */
    private function action(?SepaFinventiVopEntry $entry, ?string $hash): ?string
    {
        if ($entry === null || $entry->status === SepaFinventiVopEntry::REMOVED) {
            return $hash === null ? null : 'add';
        }

        if ($hash === null) {
            return 'remove';
        }

        if ($entry->status === SepaFinventiVopEntry::PENDING) {
            // Finventi may have it under an older name: adding it again
            // either adds it or, when it is there, sends the current name.
            return 'add';
        }

        if ($entry->status === SepaFinventiVopEntry::FAILED && $entry->refused_name_hash !== null && $entry->refused_name_hash === $hash) {
            // A new name Finventi refused: sent again once its pause is
            // over, and not after the last attempt until the name changes.
            return $entry->retry_at !== null && $entry->retry_at->lessThanOrEqualTo(now()) ? 'add' : null;
        }

        if ($entry->name_hash === $hash) {
            return null;
        }

        // A refused IBAN is added again with the new name, a listed one
        // gets the new name.
        return $entry->status === SepaFinventiVopEntry::FAILED ? 'add' : 'update';
    }

    private function holderName(mixed $name): ?string
    {
        $name = is_string($name) ? trim(preg_replace('/\s+/u', ' ', $name) ?? '') : '';
        if ($name === '' || $name === PrivyAccountLinker::PLACEHOLDER_NAME) {
            // No name of the holder's own: better no answer for this IBAN
            // than a match for a made-up name.
            return null;
        }

        return mb_substr($name, 0, self::NAME_LENGTH);
    }

    private function hash(string $name): string
    {
        return hash_hmac('sha256', $name, (string) config('app.key'));
    }

    /**
     * Record an entry. A pending entry keeps its refusal count; any other
     * status ends it, unless $retry gives the new count.
     *
     * @param array{row: SepaAccountIban, name: string|null, hash: string|null} $item
     * @param array{update_attempts: int, refused_name_hash: string|null, retry_at: \Illuminate\Support\Carbon|null}|null $retry
     */
    private function mark(array $item, string $status, ?string $hash, ?string $error = null, ?array $retry = null): void
    {
        $values = [
            'iban'       => (string) $item['row']->iban,
            'status'     => $status,
            'name_hash'  => $hash,
            'last_error' => $error === null ? null : mb_substr($error, 0, 300),
        ];
        if ($status !== SepaFinventiVopEntry::PENDING) {
            $values += $retry ?? ['update_attempts' => 0, 'refused_name_hash' => null, 'retry_at' => null];
        }

        SepaFinventiVopEntry::query()->updateOrCreate(['sepa_account_iban_id' => $item['row']->id], $values);

        if ($status === SepaFinventiVopEntry::FAILED) {
            Log::warning('SEPA: Finventi refused an IBAN on the payee check list.', ['iban_id' => $item['row']->id, 'error' => mb_substr((string) $error, 0, 200)]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function list(mixed $entries): array
    {
        return array_values(array_filter(is_array($entries) ? $entries : [], 'is_array'));
    }

    private function reason(mixed $reason): string
    {
        if (is_array($reason)) {
            $reason = implode('; ', array_filter($reason, 'is_string'));
        }

        return is_string($reason) && trim($reason) !== '' ? trim($reason) : 'No reason given';
    }

    private function problem(Response $response): string
    {
        $detail = $response->json('detail') ?? $response->json('title') ?? $response->json('message');

        return "HTTP {$response->status()}" . (is_string($detail) && $detail !== '' ? ': ' . mb_substr($detail, 0, 200) : '');
    }

    /**
     * @return int<1, 1000>
     */
    private function batchSize(): int
    {
        return max(1, min(1000, (int) config('sepa.finventi.vop.directory_batch_size', 100)));
    }

    private function maxPerRun(): int
    {
        return max(1, (int) config('sepa.finventi.vop.directory_max_per_run', 2000));
    }
}
