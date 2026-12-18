<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Compliance\Models\KycVerification;
use App\Domain\Sepa\Finventi\FinventiVopDirectory;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaFinventiVopEntry;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;

/*
 * When another bank checks the name of one of our customers, Finventi answers
 * from the list of our IBANs and holder names that we give it through its
 * account data import service. With SEPA_FINVENTI_VOP_DIRECTORY on,
 * sepa:finventi-vop-directory adds each SEPA IBAN with its holder's name,
 * sends a changed name, and takes an IBAN off once its holder is gone.
 * Import, update and delete are each safe to repeat, so an unclear answer is
 * simply tried again by the next run.
 */

beforeEach(function (): void {
    FinventiTestKit::enable();
    config(['sepa.finventi.vop.directory' => true]);
    Http::preventStrayRequests();
    $this->user = vopHolder('Display Name Only');
    vopVerifiedName($this->user, 'Ona Onaite');
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    $this->iban = app(IbanAllocator::class)->forAccount($this->account)->value();
});

/** A new completed identity check, so the holder's verified name is $name. */
function vopVerifiedName(User $user, string $name): void
{
    $words = explode(' ', $name);
    $last = (string) array_pop($words);
    KycVerification::create([
        'user_id'            => $user->id,
        'type'               => KycVerification::TYPE_IDENTITY,
        'status'             => KycVerification::STATUS_COMPLETED,
        'provider'           => 'ondato',
        'provider_reference' => 'idv-' . Illuminate\Support\Str::random(10),
        'target_level'       => 'verified',
        'verification_data'  => [],
        'first_name'         => implode(' ', $words),
        'last_name'          => $last,
        'completed_at'       => now(),
    ]);
}

/** A customer whose verified name is $name and whose display name is not. */
function vopHolder(string $name): User
{
    $user = User::factory()->create(['name' => 'Display Name Only']);
    vopVerifiedName($user, $name);

    return $user;
}

/** @return list<Request> */
function vopDirectoryCalls(?string $method = null): array
{
    return array_values(Http::recorded(fn (Request $request): bool => str_starts_with($request->url(), FinventiTestKit::VOP . '/v1/accounts')
        && ($method === null || $request->method() === $method))
        ->map(fn (array $pair): Request => $pair[0])
        ->all());
}

/**
 * @param list<string> $imported
 * @param array<string, string> $failed IBAN => reason
 *
 * @return array<string, mixed>
 */
function vopImportAnswer(array $imported, array $failed = []): array
{
    return [
        'total_count'      => count($imported) + count($failed),
        'imported_count'   => count($imported),
        'failed_count'     => count($failed),
        'imported_entries' => array_map(fn (string $iban): array => ['iban' => $iban, 'account_holder_names' => ['x'], 'aliases' => []], $imported),
        'failed_entries'   => array_map(fn (string $iban, string $reason): array => ['iban' => $iban, 'account_holder_names' => ['x'], 'aliases' => [], 'reasons' => [$reason]], array_keys($failed), array_values($failed)),
    ];
}

function vopEntry(string $iban): ?SepaFinventiVopEntry
{
    return SepaFinventiVopEntry::query()->where('iban', $iban)->first();
}

it('is off by default and then calls nobody', function (): void {
    config(['sepa.finventi.vop.directory' => false]);

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    Http::assertNothingSent();
    expect(SepaFinventiVopEntry::query()->count())->toBe(0);
});

it('needs SEPA to be on', function (): void {
    config(['sepa.enabled' => false]);

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    Http::assertNothingSent();
});

it('adds a SEPA IBAN with its holder name once', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL            => FinventiTestKit::token('vop-token'),
        FinventiTestKit::VOP . '/v1/accounts' => Http::response(vopImportAnswer([$this->iban])),
    ]);

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    $calls = vopDirectoryCalls();
    expect($calls)->toHaveCount(1)
        ->and($calls[0]->method())->toBe('POST')
        ->and($calls[0]->data())->toBe(['accounts' => [[
            'iban'                 => $this->iban,
            'account_holder_names' => ['Ona Onaite'],
            'client_id'            => $this->account->uuid,
        ]]])
        ->and($calls[0]->header('Authorization')[0])->toBe('Bearer vop-token')
        ->and($calls[0]->header('Idempotency-Key')[0] ?? '')->not->toBe('')
        ->and(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::LISTED);
    Http::assertSent(fn (Request $request): bool => $request->url() === FinventiTestKit::TOKEN_URL && $request['client_id'] === 'api-vop-client');
});

it('never keeps the holder name itself', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL            => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => Http::response(vopImportAnswer([$this->iban])),
    ]);

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    expect(json_encode(vopEntry($this->iban)?->getAttributes()))->not->toContain('Ona');
});

it('sends the new name when the holder name changes', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                                => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts'                     => Http::response(vopImportAnswer([$this->iban])),
        FinventiTestKit::VOP . '/v1/accounts/iban/' . $this->iban => Http::response(['iban' => $this->iban, 'account_holder_names' => ['Ona Petraitiene'], 'aliases' => []]),
    ]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    vopVerifiedName($this->user, 'Ona Petraitiene');
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    $updates = vopDirectoryCalls('PUT');
    expect($updates)->toHaveCount(1)
        ->and($updates[0]->url())->toBe(FinventiTestKit::VOP . '/v1/accounts/iban/' . $this->iban)
        ->and($updates[0]->data())->toBe(['account_holder_names' => ['Ona Petraitiene']])
        ->and($updates[0]->header('Idempotency-Key')[0] ?? '')->not->toBe('')
        ->and(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::LISTED);
});

/** What GdprService does when a customer deletes their account. */
function vopEraseHolder(User $user): void
{
    $user->update(['name' => 'ANONYMIZED_' . substr($user->uuid, 0, 8), 'email' => 'deleted-' . $user->uuid . '@anonymized.local']);
}

it('takes the IBAN off the list once its holder deleted their account', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                  => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts'       => Http::response(vopImportAnswer([$this->iban])),
        FinventiTestKit::VOP . '/v1/accounts/ibans' => Http::response(['total_count' => 1, 'deleted_count' => 1, 'deleted_ibans' => [$this->iban], 'failed_count' => 0, 'failed_entries' => []]),
    ]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    vopEraseHolder($this->user);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    expect(vopDirectoryCalls('PUT'))->toBe([]);
    $deletes = vopDirectoryCalls('DELETE');
    expect($deletes)->toHaveCount(1)
        ->and($deletes[0]->data())->toBe(['ibans' => [$this->iban]])
        ->and(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::REMOVED);
});

it('takes the IBAN off the list once its account is gone', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                  => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts'       => Http::response(vopImportAnswer([$this->iban])),
        FinventiTestKit::VOP . '/v1/accounts/ibans' => Http::response(['total_count' => 1, 'deleted_count' => 1, 'deleted_ibans' => [$this->iban], 'failed_count' => 0, 'failed_entries' => []]),
    ]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    Account::query()->withoutGlobalScopes()->where('uuid', $this->account->uuid)->delete();
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    expect(vopDirectoryCalls('DELETE'))->toHaveCount(1)
        ->and(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::REMOVED);
});

it('never adds the IBAN of a holder who deleted their account', function (): void {
    vopEraseHolder($this->user);

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    Http::assertNothingSent();
});

it('counts an IBAN Finventi no longer has as taken off', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                  => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts'       => Http::response(vopImportAnswer([$this->iban])),
        FinventiTestKit::VOP . '/v1/accounts/ibans' => Http::response(['total_count' => 1, 'deleted_count' => 0, 'deleted_ibans' => [], 'failed_count' => 1, 'failed_entries' => [['iban' => $this->iban, 'reason' => 'Account for iban not found']]]),
    ]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    vopEraseHolder($this->user);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    expect(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::REMOVED);
});

it('sends the current name when Finventi already has the IBAN', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                                => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts'                     => Http::response(vopImportAnswer([], [$this->iban => 'Account already exists'])),
        FinventiTestKit::VOP . '/v1/accounts/iban/' . $this->iban => Http::response(['iban' => $this->iban, 'account_holder_names' => ['Ona Onaite'], 'aliases' => []]),
    ]);

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    expect(vopDirectoryCalls('PUT'))->toHaveCount(1)
        ->and(vopDirectoryCalls('PUT')[0]->data())->toBe(['account_holder_names' => ['Ona Onaite']])
        ->and(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::LISTED);
});

it('adds the IBAN again when Finventi does not know it at an update', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                                => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts'                     => Http::response(vopImportAnswer([$this->iban])),
        FinventiTestKit::VOP . '/v1/accounts/iban/' . $this->iban => Http::response(['title' => 'Account not found'], 404),
    ]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    vopVerifiedName($this->user, 'Ona Petraitiene');
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    $imports = vopDirectoryCalls('POST');
    expect($imports)->toHaveCount(2)
        ->and($imports[1]->data()['accounts'][0]['account_holder_names'])->toBe(['Ona Petraitiene'])
        ->and(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::LISTED);
});

it('tries again on the next run after an unclear answer', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL            => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => Http::sequence()
            ->pushFailedConnection()
            ->push([], 503)
            ->push(vopImportAnswer([$this->iban])),
    ]);

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    expect(vopEntry($this->iban)?->status)->not->toBe(SepaFinventiVopEntry::LISTED);

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    expect(vopEntry($this->iban)?->status)->not->toBe(SepaFinventiVopEntry::LISTED);

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    expect(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::LISTED)
        ->and(vopDirectoryCalls('POST'))->toHaveCount(3);
});

it('keeps a refused IBAN aside until its name changes or an operator retries it', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL            => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => Http::sequence()
            ->push(vopImportAnswer([], [$this->iban => 'Invalid IBAN']))
            ->push(vopImportAnswer([], [$this->iban => 'Invalid IBAN']))
            ->push(vopImportAnswer([$this->iban])),
    ]);

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    expect(vopDirectoryCalls('POST'))->toHaveCount(1)
        ->and(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::FAILED)
        ->and(vopEntry($this->iban)?->last_error)->toBe('Invalid IBAN');

    vopVerifiedName($this->user, 'Ona Petraitiene');
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    expect(vopDirectoryCalls('POST'))->toHaveCount(2);

    $this->artisan('sepa:finventi-vop-directory', ['--retry-failed' => true])->assertSuccessful();
    expect(vopDirectoryCalls('POST'))->toHaveCount(3)
        ->and(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::LISTED);
});

it('stops the run when Finventi refuses the tenant', function (): void {
    $second = Account::factory()->create(['user_uuid' => vopHolder('Jonas Jonaitis')->uuid]);
    app(IbanAllocator::class)->forAccount($second);
    config(['sepa.finventi.vop.directory_batch_size' => 1]);
    Http::fake([
        FinventiTestKit::TOKEN_URL            => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => Http::response(['title' => 'Forbidden'], 403),
    ]);

    $this->artisan('sepa:finventi-vop-directory')->assertFailed();

    expect(vopDirectoryCalls('POST'))->toHaveCount(1)
        ->and(SepaFinventiVopEntry::query()->where('status', SepaFinventiVopEntry::LISTED)->count())->toBe(0);
});

it('cuts a long name to the 70 characters Finventi takes', function (): void {
    vopVerifiedName($this->user, str_repeat('Ą', 40) . ' ' . str_repeat('Ą', 40));
    Http::fake([
        FinventiTestKit::TOKEN_URL            => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => Http::response(vopImportAnswer([$this->iban])),
    ]);

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    expect(vopDirectoryCalls('POST')[0]->data()['accounts'][0]['account_holder_names'][0])->toBe(str_repeat('Ą', 40) . ' ' . str_repeat('Ą', 29));
});

it('sends several IBANs in batches', function (): void {
    $ibans = [$this->iban];
    foreach (['Jonas Jonaitis', 'Petras Petraitis'] as $name) {
        $account = Account::factory()->create(['user_uuid' => vopHolder($name)->uuid]);
        $ibans[] = app(IbanAllocator::class)->forAccount($account)->value();
    }
    config(['sepa.finventi.vop.directory_batch_size' => 2]);
    Http::fake([
        FinventiTestKit::TOKEN_URL            => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => Http::sequence()
            ->push(vopImportAnswer([$ibans[0], $ibans[1]]))
            ->push(vopImportAnswer([$ibans[2]])),
    ]);

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    $imports = vopDirectoryCalls('POST');
    expect($imports)->toHaveCount(2)
        ->and(count($imports[0]->data()['accounts']))->toBe(2)
        ->and(count($imports[1]->data()['accounts']))->toBe(1)
        ->and(SepaFinventiVopEntry::query()->where('status', SepaFinventiVopEntry::LISTED)->count())->toBe(3);
});

it('only counts the work in a dry run', function (): void {
    $this->artisan('sepa:finventi-vop-directory', ['--dry-run' => true])
        ->expectsOutputToContain('1 to add, 0 to update, 0 to take off')
        ->assertSuccessful();

    Http::assertNothingSent();
    expect(SepaFinventiVopEntry::query()->count())->toBe(0);
});

it('is scheduled every fifteen minutes', function (): void {
    $event = collect(app(Illuminate\Console\Scheduling\Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'sepa:finventi-vop-directory'));

    expect($event)->toBeInstanceOf(Illuminate\Console\Scheduling\Event::class);
    assert($event instanceof Illuminate\Console\Scheduling\Event);
    expect($event->expression)->toBe('*/15 * * * *');
});

it('does not let one tenant see the list of another', function (): void {
    Http::fake([
        FinventiTestKit::AUTH . '/realms/*'   => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => Http::response(vopImportAnswer([$this->iban])),
    ]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    config(['sepa.finventi.tenant_id' => 'tenant2']);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    expect(vopDirectoryCalls('POST'))->toHaveCount(2)
        ->and(SepaFinventiVopEntry::query()->withoutGlobalScopes()->count())->toBe(2);
});

it('never sends an unclear connection error to the log as a refusal', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL            => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => fn () => throw new ConnectionException('timed out'),
    ]);

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    expect(SepaFinventiVopEntry::query()->where('status', SepaFinventiVopEntry::FAILED)->count())->toBe(0);
});

it('takes the IBAN off when the add answer was lost and the holder is then gone', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                  => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts'       => fn () => throw new ConnectionException('timed out after the import was saved'),
        FinventiTestKit::VOP . '/v1/accounts/ibans' => Http::response(['total_count' => 1, 'deleted_count' => 1, 'deleted_ibans' => [$this->iban], 'failed_count' => 0, 'failed_entries' => []]),
    ]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    vopEraseHolder($this->user);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    expect(vopDirectoryCalls('DELETE'))->toHaveCount(1)
        ->and(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::REMOVED);
});

it('sends the name again when an update answer was lost and the name went back', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL            => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => Http::sequence()
            ->push(vopImportAnswer([$this->iban]))
            ->push(vopImportAnswer([], [$this->iban => 'Account already exists'])),
        FinventiTestKit::VOP . '/v1/accounts/iban/' . $this->iban => Http::sequence()
            ->pushFailedConnection()
            ->push(['iban' => $this->iban, 'account_holder_names' => ['Ona Onaite'], 'aliases' => []]),
    ]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    vopVerifiedName($this->user, 'Ona Petraitiene');
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    vopVerifiedName($this->user, 'Ona Onaite');
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    $updates = vopDirectoryCalls('PUT');
    expect($updates)->toHaveCount(2)
        ->and($updates[1]->data())->toBe(['account_holder_names' => ['Ona Onaite']])
        ->and(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::LISTED);
});

it('never lists a holder without a completed identity check', function (): void {
    KycVerification::query()->where('user_id', $this->user->id)->delete();

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    Http::assertNothingSent();
});

it('takes the IBAN off when the identity check is no longer valid', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                  => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts'       => Http::response(vopImportAnswer([$this->iban])),
        FinventiTestKit::VOP . '/v1/accounts/ibans' => Http::response(['total_count' => 1, 'deleted_count' => 1, 'deleted_ibans' => [$this->iban], 'failed_count' => 0, 'failed_entries' => []]),
    ]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    KycVerification::query()->where('user_id', $this->user->id)->update(['status' => KycVerification::STATUS_EXPIRED]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    expect(vopDirectoryCalls('PUT'))->toBe([])
        ->and(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::REMOVED);
});

it('stops with a failure when the add answer is not one it knows', function (int $status, array $body): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL            => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => Http::response($body, $status),
    ]);

    $this->artisan('sepa:finventi-vop-directory')->assertFailed();

    expect(SepaFinventiVopEntry::query()->where('status', SepaFinventiVopEntry::LISTED)->count())->toBe(0);
})->with([
    'not found'      => [404, ['title' => 'Not Found']],
    'wrong method'   => [405, []],
    'an empty reply' => [200, ['status' => 'ok']],
]);

it('tries a refused name update again, because Finventi still answers with the old name', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL            => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => Http::sequence()
            ->push(vopImportAnswer([$this->iban]))
            ->push(vopImportAnswer([], [$this->iban => 'Account already exists'])),
        FinventiTestKit::VOP . '/v1/accounts/iban/' . $this->iban => Http::sequence()
            ->push(['title' => 'Invalid holder name'], 400)
            ->push(['iban' => $this->iban, 'account_holder_names' => ['Ona Petraitiene'], 'aliases' => []]),
    ]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    vopVerifiedName($this->user, 'Ona Petraitiene');
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    $entry = vopEntry($this->iban);
    expect($entry?->status)->toBe(SepaFinventiVopEntry::FAILED)
        ->and($entry?->name_hash)->toBeNull()
        ->and($entry?->last_error)->toContain('still answers with the old name')
        ->and($entry?->last_error)->toContain('HTTP 400: Invalid holder name');

    // Sent again after a pause.
    $this->travel(15)->minutes();
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    expect(vopDirectoryCalls('PUT'))->toHaveCount(2)
        ->and(vopDirectoryCalls('PUT')[1]->data())->toBe(['account_holder_names' => ['Ona Petraitiene']])
        ->and(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::LISTED);
});

it('refuses only the IBAN that made Finventi refuse a whole batch', function (): void {
    $ibans = [$this->iban];
    foreach (['Jonas Jonaitis', 'Petras Petraitis', 'Rasa Rasaite'] as $name) {
        $account = Account::factory()->create(['user_uuid' => vopHolder($name)->uuid]);
        $ibans[] = app(IbanAllocator::class)->forAccount($account)->value();
    }
    $bad = $ibans[2];
    Http::fake([
        FinventiTestKit::TOKEN_URL            => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => function (Request $request) use ($bad) {
            $sent = array_column($request->data()['accounts'], 'iban');

            return in_array($bad, $sent, true)
                ? Http::response(['title' => 'Bad Request', 'detail' => 'Invalid account holder name'], 400)
                : Http::response(vopImportAnswer($sent));
        },
    ]);

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    expect(vopEntry($bad)?->status)->toBe(SepaFinventiVopEntry::FAILED)
        ->and(vopEntry($bad)?->last_error)->toBe('HTTP 400: Invalid account holder name')
        ->and(SepaFinventiVopEntry::query()->where('status', SepaFinventiVopEntry::LISTED)->pluck('iban')->sort()->values()->all())
        ->toBe(collect($ibans)->reject(fn (string $iban): bool => $iban === $bad)->sort()->values()->all());
});

it('treats an outage of the auth server as temporary, not as a refusal', function (Closure $tokenAnswer): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL            => $tokenAnswer,
        FinventiTestKit::VOP . '/v1/accounts' => Http::response(vopImportAnswer([$this->iban])),
    ]);

    $this->artisan('sepa:finventi-vop-directory')
        ->expectsOutputToContain('The run stopped early')
        ->assertSuccessful();

    expect(SepaFinventiVopEntry::query()->where('status', SepaFinventiVopEntry::FAILED)->count())->toBe(0)
        ->and(vopDirectoryCalls())->toBe([]);
})->with([
    'no answer'    => [fn () => throw new ConnectionException('timed out')],
    'server error' => [fn () => Http::response(['error' => 'unavailable'], 503)],
    'too busy'     => [fn () => Http::response([], 429)],
]);

it('still stops with a failure when the auth server refuses our credentials', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL => Http::response(['error' => 'invalid_client'], 401),
    ]);

    $this->artisan('sepa:finventi-vop-directory')->assertFailed();

    expect(vopDirectoryCalls())->toBe([]);
});

it('warns about IBANs still listed under a tenant that is no longer configured', function (): void {
    Http::fake([
        FinventiTestKit::AUTH . '/realms/*'   => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => Http::response(vopImportAnswer([$this->iban])),
    ]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    config(['sepa.finventi.tenant_id' => 'tenant2']);

    $this->artisan('sepa:finventi-vop-directory')
        ->expectsOutputToContain('1 IBAN is still on the payee check list of the Finventi tenant sandbox:tenant1')
        ->assertSuccessful();
});

it('takes every IBAN off the list of the configured tenant when leaving it', function (): void {
    Http::fake([
        FinventiTestKit::AUTH . '/realms/*'         => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts'       => Http::response(vopImportAnswer([$this->iban])),
        FinventiTestKit::VOP . '/v1/accounts/ibans' => Http::response(['total_count' => 1, 'deleted_count' => 1, 'deleted_ibans' => [$this->iban], 'failed_count' => 0, 'failed_entries' => []]),
    ]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    // While the list is on, the next run would add them all again.
    $this->artisan('sepa:finventi-vop-directory', ['--remove-all' => true])->assertFailed();
    expect(vopDirectoryCalls('DELETE'))->toBe([]);

    config(['sepa.finventi.vop.directory' => false]);
    $this->artisan('sepa:finventi-vop-directory', ['--remove-all' => true])
        ->expectsOutputToContain('Taken off 1')
        ->assertSuccessful();

    expect(vopDirectoryCalls('DELETE'))->toHaveCount(1)
        ->and(vopDirectoryCalls('DELETE')[0]->data())->toBe(['ibans' => [$this->iban]])
        ->and(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::REMOVED);

    config(['sepa.finventi.vop.directory' => true, 'sepa.finventi.tenant_id' => 'tenant2']);
    $this->artisan('sepa:finventi-vop-directory')
        ->doesntExpectOutputToContain('still on the payee check list')
        ->assertSuccessful();
});

it('only counts what --remove-all would take off in a dry run', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL                  => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts'       => Http::response(vopImportAnswer([$this->iban])),
        FinventiTestKit::VOP . '/v1/accounts/ibans' => Http::response(['deleted_ibans' => [$this->iban], 'failed_entries' => []]),
    ]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    config(['sepa.finventi.vop.directory' => false]);

    $this->artisan('sepa:finventi-vop-directory', ['--remove-all' => true, '--dry-run' => true])
        ->expectsOutputToContain('A dry run: 1 to take off.')
        ->assertSuccessful();

    expect(vopDirectoryCalls('DELETE'))->toBe([])
        ->and(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::LISTED);
});

it('fails --remove-all when it cannot take every IBAN off', function (Closure $situation, string $output): void {
    config(['cache.default' => 'array']);
    Http::fake([
        FinventiTestKit::TOKEN_URL            => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => Http::response(vopImportAnswer([$this->iban])),
    ]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    config(['sepa.finventi.vop.directory' => false]);
    $situation($this->iban);

    $this->artisan('sepa:finventi-vop-directory', ['--remove-all' => true])
        ->expectsOutputToContain($output)
        ->assertFailed();

    expect(vopEntry($this->iban)?->status)->not->toBe(SepaFinventiVopEntry::REMOVED);
})->with([
    'SEPA is off'          => [fn () => config(['sepa.enabled' => false]), 'SEPA is off'],
    'another run works'    => [fn () => Cache::lock('sepa:finventi:vop-directory', 900)->get(), 'Another run is still working on the list.'],
    'Finventi refuses one' => [fn (string $iban) => Http::fake([
        FinventiTestKit::VOP . '/v1/accounts/ibans' => Http::response(['deleted_ibans' => [], 'failed_entries' => [['iban' => $iban, 'reason' => 'Locked']]]),
    ]), 'Taken off 0, refused 1.'],
    'Finventi is down' => [fn () => Http::fake([
        FinventiTestKit::VOP . '/v1/accounts/ibans' => fn () => throw new ConnectionException('timed out'),
    ]), 'The run stopped early'],
]);

it('tries a refused name update again with growing pauses, then opens one operator case and stops', function (): void {
    Http::fake([
        FinventiTestKit::TOKEN_URL            => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => Http::sequence()
            ->push(vopImportAnswer([$this->iban]))
            ->whenEmpty(Http::response(vopImportAnswer([], [$this->iban => 'Account already exists']))),
        FinventiTestKit::VOP . '/v1/accounts/iban/' . $this->iban => Http::response(['title' => 'Invalid holder name'], 400),
    ]);
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    vopVerifiedName($this->user, 'Ona Petraitiene');
    $puts = fn (): int => count(vopDirectoryCalls('PUT'));

    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    expect($puts())->toBe(1);

    // Each refusal doubles the pause: 15, 30, 60 and 120 minutes.
    foreach ([15, 30, 60, 120] as $attempt => $minutes) {
        $this->travel($minutes - 1)->minutes();
        $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
        expect($puts())->toBe($attempt + 1);

        $this->travel(1)->minutes();
        $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
        expect($puts())->toBe($attempt + 2);
    }

    // After the fifth refusal an operator looks, and nothing more is sent.
    $this->travel(2)->days();
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();

    $cases = SepaException::query()->where('type', 'finventi_vop_name_refused')->get();
    expect($puts())->toBe(5)
        ->and($cases)->toHaveCount(1)
        ->and($cases->first()?->details)->toMatchArray(['iban' => $this->iban, 'attempts' => 5])
        ->and(vopEntry($this->iban)?->status)->toBe(SepaFinventiVopEntry::FAILED);

    // A new name is sent at once.
    vopVerifiedName($this->user, 'Ona Jonaitiene');
    $this->artisan('sepa:finventi-vop-directory')->assertSuccessful();
    expect($puts())->toBe(6);
});

it('stops splitting refused batches after a limited number of calls in one run', function (): void {
    for ($i = 0; $i < 40; $i++) {
        $account = Account::factory()->create(['user_uuid' => vopHolder("Holder {$i}")->uuid]);
        app(IbanAllocator::class)->forAccount($account);
    }
    Http::fake([
        FinventiTestKit::TOKEN_URL            => FinventiTestKit::token(),
        FinventiTestKit::VOP . '/v1/accounts' => Http::response(['title' => 'Bad Request', 'detail' => 'Unknown field'], 400),
    ]);

    $this->artisan('sepa:finventi-vop-directory')
        ->expectsOutputToContain('The run stopped early')
        ->assertFailed();

    // Splitting all 41 entries one by one would take 81 calls.
    expect(count(vopDirectoryCalls('POST')))->toBe(1 + FinventiVopDirectory::SPLIT_CALLS_PER_RUN);
});
