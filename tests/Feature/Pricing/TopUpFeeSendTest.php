<?php

declare(strict_types=1);

use App\Domain\Account\Models\BlockchainAddress;
use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\CardFundingAccount;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Models\CardTopUp;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Domain\Wallet\Services\Send\EvmUserOpPreparer;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

const TFS_WALLET = '0x4444444444444444444444444444444444444444';
const TFS_DEPOSIT = '0x5555555555555555555555555555555555555555';
const TFS_SENDER = '0x6666666666666666666666666666666666666666';

beforeEach(function (): void {
    Cache::flush();
    config([
        'cache.default'              => 'array',
        'pricing.topup_fees.enabled' => true,
        // The global switch charges only after a noticed start (Terms 4.2).
        'pricing.price_list.notice_at'  => '2026-01-01T00:00:00Z',
        'pricing.price_list.starts_at'  => '2026-03-01T00:00:00Z',
        'pricing.topup_fees.fee_wallet' => TFS_WALLET,
    ]);
});

function tfsUser(): User
{
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read', 'write', 'delete']);
    BlockchainAddress::create([
        'user_uuid' => $user->uuid, 'chain' => 'polygon', 'address' => TFS_SENDER, 'public_key' => TFS_SENDER,
        'is_active' => true, 'metadata' => ['provider' => 'privy', 'type' => 'privy_smart_account', 'owner_address' => '0x7777777777777777777777777777777777777777'],
    ]);

    return $user;
}

/**
 * @param array<model-property<CardTopUp>, mixed> $attributes
 */
function tfsTopUp(User $user, array $attributes = []): CardTopUp
{
    $holder = new Cardholder();
    $holder->forceFill(['user_id' => $user->id, 'provider' => 'lepo', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'kyc_status' => 'verified', 'verified_at' => now(), 'issuer_cardholder_id' => (string) random_int(1000, 99999)]);
    $holder->save();
    $account = CardFundingAccount::create(['user_id' => $user->id, 'cardholder_id' => $holder->id, 'provider' => 'lepo', 'status' => 'active']);
    $card = Card::create(['user_id' => $user->id, 'cardholder_id' => $holder->id, 'funding_account_id' => $account->id, 'issuer' => 'lepo', 'status' => 'pending']);

    $topup = new CardTopUp();
    $topup->forceFill(array_merge([
        'user_id'         => $user->id, 'card_id' => $card->id, 'funding_account_id' => $account->id, 'provider' => 'lepo', 'source' => CardTopUp::SOURCE_APP,
        'asset'           => 'USDC', 'network' => 'polygon', 'amount' => '100.000000', 'deposit_address' => TFS_DEPOSIT,
        'status'          => CardTopUp::STATUS_AWAITING_DEPOSIT, 'expires_at' => now()->addHour(),
        'zelta_fee_cents' => 850, 'zelta_card_price_cents' => 800, 'zelta_fee_wallet' => TFS_WALLET,
    ], $attributes))->save();

    return $topup;
}

/**
 * @return array<string, string>
 */
function tfsHeaders(bool $capable = true): array
{
    return ($capable ? ['X-Client-Capabilities' => 'topup_fee_v1'] : []) + ['Idempotency-Key' => (string) Str::uuid()];
}

/**
 * @return array<string, string>
 */
function tfsQuoteBody(string $to = TFS_DEPOSIT, string $amount = '100.00'): array
{
    return ['to' => $to, 'network' => 'polygon', 'asset' => 'USDC', 'amount' => $amount];
}

/**
 * @return array<string, string>
 */
function tfsPrepareBody(string $to = TFS_DEPOSIT, string $amount = '100.00'): array
{
    return ['to' => $to, 'token' => 'USDC', 'network' => 'polygon', 'amount' => $amount, 'quote_id' => 'quote_test'];
}

/**
 * The preparer is faked: this test is about which fee reaches it.
 *
 * @param array{0: mixed}|null $captured
 */
function tfsFakePreparer(?array &$captured): void
{
    $preparer = Mockery::mock(EvmUserOpPreparer::class);
    $preparer->shouldReceive('prepare')->andReturnUsing(function (...$args) use (&$captured): array {
        $captured = [$args[8] ?? null];
        $record = new WalletSendRecord();
        $record->forceFill(['id' => (string) Str::uuid(), 'public_id' => 'pi_send_' . Str::random(10), 'user_id' => 1, 'network' => 'polygon', 'asset' => 'USDC', 'amount' => '100', 'sender_address' => TFS_SENDER, 'recipient_address' => TFS_DEPOSIT, 'status' => WalletSendRecord::STATUS_PENDING, 'created_at' => now(), 'updated_at' => now()]);

        return ['record' => $record, 'payload' => ['kind' => 'userop']];
    });
    app()->instance(EvmUserOpPreparer::class, $preparer);
}

it('puts Zelta\'s fee in the quote for the card deposit address', function (): void {
    $user = tfsUser();
    // Lepo may give the address in mixed case; the app may send it lower case.
    tfsTopUp($user, ['deposit_address' => '0xABCDEF5555555555555555555555555555555555']);

    $data = $this->withHeaders(tfsHeaders())->postJson('/api/v1/wallet/transactions/quote', tfsQuoteBody('0xabcdef5555555555555555555555555555555555'))->assertOk()->json('data');

    expect($data['fees'])->toBe([
        ['kind' => 'network', 'paid_by' => 'zelta'],
        ['kind' => 'service', 'amount' => '8.50', 'asset' => 'USDC', 'to' => TFS_WALLET, 'waived' => false],
    ])
        ->and($data['fee'])->toBe('8.500000')
        ->and($data['total'])->toBe('108.500000')
        ->and($data['amount'])->toBe('100.00');
});

it('quotes no service fee for any other send', function (array $body, array $headers, array $topup): void {
    $user = tfsUser();
    tfsTopUp($user, $topup);

    $data = $this->withHeaders($headers)->postJson('/api/v1/wallet/transactions/quote', $body)->assertOk()->json('data');

    expect($data['fees'])->toBe([['kind' => 'network', 'paid_by' => 'zelta']])
        ->and($data['fee'])->toBe('0.000000');
})->with([
    'another address'        => [tfsQuoteBody('0x8888888888888888888888888888888888888888'), tfsHeaders(), []],
    'another amount'         => [tfsQuoteBody(amount: '90.00'), tfsHeaders(), []],
    'an older build'         => [tfsQuoteBody(), tfsHeaders(false), []],
    'a top-up without a fee' => [tfsQuoteBody(), tfsHeaders(), ['zelta_fee_cents' => 0, 'zelta_card_price_cents' => 0, 'zelta_fee_wallet' => null]],
    'a cancelled top-up'     => [tfsQuoteBody(), tfsHeaders(), ['status' => CardTopUp::STATUS_CANCELLED]],
]);

it('never quotes a fee for another person\'s top-up address', function (): void {
    tfsTopUp(User::factory()->create());
    tfsUser();

    $data = $this->withHeaders(tfsHeaders())->postJson('/api/v1/wallet/transactions/quote', tfsQuoteBody())->assertOk()->json('data');

    expect($data['fees'])->toBe([['kind' => 'network', 'paid_by' => 'zelta']]);
});

it('hands the stored fee to the EVM preparer', function (): void {
    $user = tfsUser();
    $topup = tfsTopUp($user);
    $captured = null;
    tfsFakePreparer($captured);

    $this->withHeaders(tfsHeaders())->postJson('/api/v1/wallet/transactions/prepare', tfsPrepareBody())->assertCreated();

    expect($captured)->toBe([['wallet' => TFS_WALLET, 'cents' => 850, 'card_price_cents' => 800, 'card_topup_id' => $topup->id]]);
});

it('prepares a plain send without a fee row', function (): void {
    tfsUser();
    $captured = null;
    tfsFakePreparer($captured);

    $this->withHeaders(tfsHeaders())->postJson('/api/v1/wallet/transactions/prepare', tfsPrepareBody('0x8888888888888888888888888888888888888888'))->assertCreated();

    expect($captured)->toBe([null]);
});

it('refuses a build that cannot show the fee instead of sending without it', function (): void {
    $user = tfsUser();
    tfsTopUp($user);
    $captured = null;
    tfsFakePreparer($captured);

    $this->withHeaders(tfsHeaders(false))->postJson('/api/v1/wallet/transactions/prepare', tfsPrepareBody())
        ->assertStatus(422)->assertJsonPath('error.code', 'TOPUP_FEE_UNSUPPORTED_CLIENT');
    expect($captured)->toBeNull();
});

it('refuses while the fee wallet is removed instead of sending without the fee', function (): void {
    $user = tfsUser();
    tfsTopUp($user);
    config(['pricing.topup_fees.fee_wallet' => '']);
    $captured = null;
    tfsFakePreparer($captured);

    $this->withHeaders(tfsHeaders())->postJson('/api/v1/wallet/transactions/prepare', tfsPrepareBody())
        ->assertStatus(503)->assertJsonPath('error.code', 'FEE_WALLET_UNAVAILABLE');
    expect($captured)->toBeNull();
});

it('still builds the fee the person was shown after the switch is turned off', function (): void {
    $user = tfsUser();
    tfsTopUp($user);
    config(['pricing.topup_fees.enabled' => false]);
    $captured = null;
    tfsFakePreparer($captured);

    $this->withHeaders(tfsHeaders())->postJson('/api/v1/wallet/transactions/prepare', tfsPrepareBody())->assertCreated();

    expect($captured[0]['cents'] ?? null)->toBe(850);
});
