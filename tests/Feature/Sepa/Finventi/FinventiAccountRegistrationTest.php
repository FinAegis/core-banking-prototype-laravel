<?php

declare(strict_types=1);

use App\Domain\Account\Models\Account;
use App\Domain\Sepa\Models\SepaException;
use App\Domain\Sepa\Models\SepaFinventiAccount;
use App\Domain\Sepa\Services\IbanAllocator;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FinventiTestKit;

/*
 * Finventi processes payments only for accounts registered in its platform.
 * When switched on, each new SEPA IBAN of ours is registered once, with an
 * idempotency key, by the minute sync; existing ones are registered by an
 * operator command, which only lists them unless --apply is given.
 */

beforeEach(function (): void {
    FinventiTestKit::enable();
    config(['sepa.finventi.register_accounts' => true]);
    Http::preventStrayRequests();
    $this->freezeTime();
    $this->user = User::factory()->create(['name' => 'Ona Onaite']);
    $this->account = Account::factory()->create(['user_uuid' => $this->user->uuid]);
    $this->iban = app(IbanAllocator::class)->forAccount($this->account)->value();
    Http::fake([
        FinventiTestKit::TOKEN_URL                                => FinventiTestKit::token(),
        FinventiTestKit::API . '/v3/payments?*direction=INBOUND*' => Http::response(['data' => [], 'meta' => ['nextPageToken' => null]]),
    ]);
});

/**
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function registeredAccount(string $iban, string $clientAccountId, array $overrides = []): array
{
    return array_replace([
        'id'                         => 9001,
        'clientAccountId'            => $clientAccountId,
        'iban'                       => $iban,
        'ibanMetadata'               => null,
        'accountType'                => 'PRIVATE',
        'accountHolderName'          => 'Ona Onaite',
        'accountHolderNameAliases'   => [],
        'status'                     => 'OPEN',
        'organisationIdentification' => null,
        'createdAt'                  => '2026-12-14T10:00:00Z',
        'updatedAt'                  => '2026-12-14T10:00:00Z',
    ], $overrides);
}

/** @return list<Request> */
function accountCreateCalls(): array
{
    return array_values(Http::recorded(fn (Request $request): bool => $request->method() === 'POST' && $request->url() === FinventiTestKit::API . '/account-service/v2/accounts')
        ->map(fn (array $pair): Request => $pair[0])
        ->all());
}

it('registers a new SEPA IBAN with Finventi once', function (): void {
    Http::fake([FinventiTestKit::API . '/account-service/v2/accounts' => Http::response(registeredAccount($this->iban, $this->account->uuid), 201)]);

    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    $calls = accountCreateCalls();
    expect($calls)->toHaveCount(1)
        ->and($calls[0]->data())->toBe([
            'accountType'       => 'PRIVATE',
            'accountHolderName' => 'Ona Onaite',
            'clientAccountId'   => $this->account->uuid,
            'iban'              => $this->iban,
        ])
        ->and($calls[0]->header('Idempotency-Key')[0] ?? '')->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');

    $row = SepaFinventiAccount::query()->firstOrFail();
    expect($row->status)->toBe('registered')
        ->and($row->finventi_account_id)->toBe(9001)
        ->and($row->iban)->toBe($this->iban);
});

it('registers the account under the verified name, not the display name', function (): void {
    $this->user->forceFill(['name' => 'Onutė the Great'])->save();
    App\Domain\Compliance\Models\KycVerification::create([
        'user_id'            => $this->user->id,
        'type'               => App\Domain\Compliance\Models\KycVerification::TYPE_IDENTITY,
        'status'             => App\Domain\Compliance\Models\KycVerification::STATUS_COMPLETED,
        'provider'           => 'ondato',
        'provider_reference' => 'idv-registry-name',
        'target_level'       => 'verified',
        'verification_data'  => [],
        'first_name'         => 'Ona',
        'last_name'          => 'Onaitė',
        'completed_at'       => now(),
    ]);
    Http::fake([FinventiTestKit::API . '/account-service/v2/accounts' => Http::response(registeredAccount($this->iban, $this->account->uuid), 201)]);

    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    expect(accountCreateCalls()[0]->data()['accountHolderName'])->toBe('Ona Onaitė');
});

it('registers nothing while it is switched off', function (): void {
    config(['sepa.finventi.register_accounts' => false]);

    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    expect(accountCreateCalls())->toBe([])
        ->and(SepaFinventiAccount::query()->count())->toBe(0);
});

it('tries an unclear answer again with the same idempotency key', function (): void {
    Http::fake([FinventiTestKit::API . '/account-service/v2/accounts' => Http::sequence()
        ->push(['code' => 'UNAVAILABLE', 'message' => 'try again'], 503)
        ->push(registeredAccount($this->iban, $this->account->uuid), 201)]);

    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    expect(SepaFinventiAccount::query()->value('status'))->toBe('pending');

    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    $calls = accountCreateCalls();
    expect($calls)->toHaveCount(2)
        ->and($calls[0]->header('Idempotency-Key'))->toBe($calls[1]->header('Idempotency-Key'))
        ->and(SepaFinventiAccount::query()->value('status'))->toBe('registered');
});

it('takes an IBAN Finventi already has as registered', function (): void {
    Http::fake([
        FinventiTestKit::API . '/account-service/v2/accounts?*' => Http::response(['meta' => ['nextPageToken' => null], 'accounts' => [registeredAccount($this->iban, $this->account->uuid, ['id' => 9002])]]),
        FinventiTestKit::API . '/account-service/v2/accounts'   => Http::response(['code' => 'DUPLICATE_IBAN', 'message' => 'The IBAN is already registered'], 400),
    ]);

    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    $row = SepaFinventiAccount::query()->firstOrFail();
    expect($row->status)->toBe('registered')
        ->and($row->finventi_account_id)->toBe(9002);
});

it('stops and tells the operator when the free account limit is reached', function (): void {
    $other = Account::factory()->create(['user_uuid' => User::factory()->create(['name' => 'Jonas Jonaitis'])->uuid]);
    app(IbanAllocator::class)->forAccount($other);
    Http::fake([FinventiTestKit::API . '/account-service/v2/accounts' => Http::response(['code' => 'FREE_ACCOUNT_CREATION_LIMIT_EXCEEDED', 'message' => 'Limit reached'], 403)]);

    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    expect(accountCreateCalls())->toHaveCount(1)
        ->and(SepaFinventiAccount::query()->where('status', 'failed')->count())->toBe(1)
        ->and(SepaException::query()->where('type', 'finventi_account_limit')->count())->toBe(1);
});

it('leaves older accounts to the operator command, which only lists them without --apply', function (): void {
    $this->travel(3)->days();
    Http::fake([FinventiTestKit::API . '/account-service/v2/accounts' => Http::response(registeredAccount($this->iban, $this->account->uuid), 201)]);

    $this->artisan('sepa:finventi-sync')->assertSuccessful();
    expect(accountCreateCalls())->toBe([]);

    $this->artisan('sepa:finventi-register-accounts')->expectsOutputToContain($this->iban)->assertSuccessful();
    expect(accountCreateCalls())->toBe([]);

    $this->artisan('sepa:finventi-register-accounts', ['--apply' => true])->assertSuccessful();
    expect(accountCreateCalls())->toHaveCount(1)
        ->and(SepaFinventiAccount::query()->value('status'))->toBe('registered');
});

it('tries refused registrations again when the operator asks', function (): void {
    Http::fake([FinventiTestKit::API . '/account-service/v2/accounts' => Http::sequence()
        ->push(['code' => 'FREE_ACCOUNT_CREATION_LIMIT_EXCEEDED', 'message' => 'Limit reached'], 403)
        ->push(registeredAccount($this->iban, $this->account->uuid), 201)]);
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    $this->artisan('sepa:finventi-register-accounts', ['--retry-failed' => true])->assertSuccessful();
    expect(SepaFinventiAccount::query()->value('status'))->toBe('failed');

    $this->artisan('sepa:finventi-register-accounts', ['--retry-failed' => true, '--apply' => true])->assertSuccessful();
    SepaException::query()->where('type', 'finventi_account_limit')->update(['status' => SepaException::RESOLVED, 'open_marker' => null]);
    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    expect(SepaFinventiAccount::query()->value('status'))->toBe('registered');
});

it('waits with the registration until the holder has a verified name, and never sends the display name', function (): void {
    config(['sepa.identity_check_required' => true, 'demo.mode' => false]);
    Http::fake([FinventiTestKit::API . '/account-service/v2/accounts' => Http::response(registeredAccount($this->iban, $this->account->uuid), 201)]);

    $this->artisan('sepa:finventi-sync')->assertSuccessful();

    expect(accountCreateCalls())->toBe([])
        ->and(SepaFinventiAccount::query()->firstOrFail()->status)->toBe(SepaFinventiAccount::PENDING)
        ->and(SepaException::query()->count())->toBe(0);
});
