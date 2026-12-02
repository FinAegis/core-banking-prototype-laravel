<?php

declare(strict_types=1);

use App\Domain\CardIssuance\Events\Broadcast\CardTopUpUpdated;
use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\CardFundingAccount;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Models\CardTopUp;
use App\Domain\CardIssuance\Providers\Lepo\LepoDepositMatcher;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

const DM_ADDRESS = '0xAaAaAaAaAaAaAaAaAaAaAaAaAaAaAaAaAaAaAaAa';

beforeEach(function (): void {
    config(['cardissuance.issuers.lepo.base_url' => 'https://lepo.test/api/v2', 'cardissuance.issuers.lepo.api_key' => 'test-key']);
    Event::fake([CardTopUpUpdated::class]);
});

function dmCard(): Card
{
    $user = User::factory()->create();
    $holder = new Cardholder();
    $holder->forceFill(['user_id' => $user->id, 'provider' => 'lepo', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'kyc_status' => 'verified', 'issuer_cardholder_id' => '12345']);
    $holder->save();
    $account = CardFundingAccount::create(['user_id' => $user->id, 'cardholder_id' => $holder->id, 'provider' => 'lepo', 'status' => 'active']);
    $account->depositAddresses()->create(['provider' => 'lepo', 'network' => 'arbitrum', 'asset' => 'USDC', 'address' => DM_ADDRESS, 'is_active' => true]);

    return Card::create(['user_id' => $user->id, 'cardholder_id' => $holder->id, 'funding_account_id' => $account->id, 'issuer' => 'lepo', 'status' => 'pending']);
}

/**
 * @param  array<model-property<CardTopUp>, mixed>  $overrides
 */
function dmTopUp(Card $card, array $overrides = []): CardTopUp
{
    $topup = new CardTopUp();
    $topup->forceFill(array_merge([
        'user_id' => $card->user_id, 'card_id' => $card->id, 'funding_account_id' => $card->funding_account_id, 'provider' => 'lepo', 'source' => 'app',
        'asset'   => 'USDC', 'network' => 'arbitrum', 'amount' => '25.000000', 'deposit_address' => DM_ADDRESS,
        'status'  => 'awaiting_deposit', 'expires_at' => now()->addHour(),
    ], $overrides))->save();

    return $topup;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function dmDeposit(array $overrides = []): array
{
    return array_replace_recursive([
        'id'          => 'dep-1', 'accountId' => 'acc-1', 'status' => 'COMPLETED',
        'source'      => ['type' => 'EXTERNAL_WALLET', 'chain' => 'ARBITRUM', 'address' => '0xsender'],
        'destination' => ['type' => 'CRYPTO_ASSETS', 'chain' => 'ARBITRUM', 'address' => strtolower(DM_ADDRESS)],
        'amount'      => ['amount' => 25.0, 'currency' => 'USDC'], 'createTime' => now()->toIso8601String(),
    ], $overrides);
}

it('matches a deposit by transaction hash', function (): void {
    // The row carries the same hash, so a different amount is still this deposit.
    $topup = dmTopUp(dmCard(), ['tx_hash' => '0x' . str_repeat('b', 64), 'amount' => '30.000000']);
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [dmDeposit(['amount' => ['amount' => 24.5], 'transactionHash' => '0x' . str_repeat('B', 64)])], 'total' => 1])]);

    expect(app(LepoDepositMatcher::class)->detect($topup))->toBeTrue();

    $fresh = $topup->fresh();
    expect($fresh?->status)->toBe('deposit_received')
        ->and($fresh?->provider_deposit_id)->toBe('dep-1')
        ->and($fresh?->received_amount)->toBe('24.500000');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'transactionHash=0x' . str_repeat('b', 64)) && str_contains($r->url(), 'userId=12345'));
    Event::assertDispatched(CardTopUpUpdated::class, fn (CardTopUpUpdated $e): bool => $e->status === 'deposit_received');
});

it('does not trust the hash filter alone when the row has no hash', function (): void {
    // If Lepo ignored the filter, the first completed deposit to the address
    // would be taken whatever its amount. Without a hash the amount must fit.
    $topup = dmTopUp(dmCard(), ['tx_hash' => '0x' . str_repeat('c', 64)]);
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [dmDeposit(['id' => 'dep-other', 'amount' => ['amount' => 90.0]])]])]);

    expect(app(LepoDepositMatcher::class)->detect($topup))->toBeFalse()
        ->and($topup->fresh()?->provider_deposit_id)->toBeNull();
});

it('refuses a row that names a different transaction', function (): void {
    $topup = dmTopUp(dmCard(), ['tx_hash' => '0x' . str_repeat('e', 64), 'amount' => '30.000000']);
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [dmDeposit(['amount' => ['amount' => 24.5], 'transactionHash' => '0x' . str_repeat('f', 64)])]])]);

    expect(app(LepoDepositMatcher::class)->detect($topup))->toBeFalse();
});

it('matches a deposit by amount within one percent', function (float $amount, bool $matches): void {
    $topup = dmTopUp(dmCard());
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [dmDeposit(['amount' => ['amount' => $amount]])]])]);

    expect(app(LepoDepositMatcher::class)->detect($topup))->toBe($matches);
})->with([[24.80, true], [25.24, true], [24.70, false], [26.0, false]]);

it('ignores a deposit that is not completed or not to this address', function (array $deposit): void {
    $topup = dmTopUp(dmCard());
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [dmDeposit($deposit)]])]);

    expect(app(LepoDepositMatcher::class)->detect($topup))->toBeFalse()
        ->and($topup->fresh()?->status)->toBe('awaiting_deposit');
})->with([
    'pending'       => [['status' => 'PENDING']],
    'running'       => [['status' => 'RUNNING']],
    'processing'    => [['status' => 'PROCESSING']],
    'on hold'       => [['status' => 'ONHOLD']],
    'other address' => [['destination' => ['address' => '0xsomeoneelse']]],
    'other network' => [['destination' => ['chain' => 'POLYGON']]],
    'not a deposit' => [['type' => 'crypto_withdrawal']],
]);

it('never lets a zero-value or dust row reach a top-up, even with the right hash', function (float $amount): void {
    $hash = '0x' . str_repeat('a', 64);
    $topup = dmTopUp(dmCard(), ['tx_hash' => $hash]);
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [dmDeposit(['amount' => ['amount' => $amount], 'transactionHash' => $hash])]])]);

    expect(app(LepoDepositMatcher::class)->detect($topup))->toBeFalse()
        ->and($topup->fresh()?->status)->toBe('awaiting_deposit');
    expect(app(LepoDepositMatcher::class)->findUnmatched($topup->card()->firstOrFail()->cardholder()->firstOrFail()))->toBe([]);
})->with([
    'zero'      => [0.0],
    'dust'      => [0.000001],
    'below one' => [0.99],
]);

it('sends a positive deposit in another currency to an operator instead of ignoring it', function (): void {
    $hash = '0x' . str_repeat('9', 64);
    $topup = dmTopUp(dmCard(), ['tx_hash' => $hash]);
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [dmDeposit(['amount' => ['currency' => 'USDT'], 'transactionHash' => $hash])]])]);

    expect(app(LepoDepositMatcher::class)->detect($topup))->toBeTrue();

    $fresh = $topup->fresh();
    expect($fresh?->status)->toBe('needs_attention')
        ->and($fresh?->last_error)->toBe('WRONG_CURRENCY')
        ->and($fresh?->asset)->toBe('USDT')
        ->and($fresh?->provider_deposit_id)->toBe('dep-1')
        ->and($fresh?->received_amount)->toBe('25.000000');
});

it('takes the whole amount that reached the wallet, with nothing subtracted for fees', function (): void {
    $topup = dmTopUp(dmCard());
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [
        dmDeposit(['fees' => [['amount' => 0.2, 'currency' => 'USDC', 'type' => 'network']]]),
    ]])]);

    expect(app(LepoDepositMatcher::class)->detect($topup))->toBeTrue()
        ->and($topup->fresh()?->received_amount)->toBe('25.000000');
});

it('never links one deposit to two top-ups', function (): void {
    $card = dmCard();
    dmTopUp($card, ['status' => 'completed', 'provider_deposit_id' => 'dep-1']);
    $topup = dmTopUp($card);
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [dmDeposit()]])]);

    expect(app(LepoDepositMatcher::class)->detect($topup))->toBeFalse();
});

it('re-opens an expired top-up when its deposit arrives late', function (): void {
    $topup = dmTopUp(dmCard(), ['status' => 'expired', 'expires_at' => now()->subHour()]);
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [dmDeposit()]])]);

    expect(app(LepoDepositMatcher::class)->detect($topup))->toBeTrue()
        ->and($topup->fresh()?->status)->toBe('deposit_received');
});

it('does not cancel a top-up whose deposit was just detected', function (): void {
    $topup = dmTopUp(dmCard());
    $stale = CardTopUp::query()->findOrFail($topup->id);
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [dmDeposit()]])]);

    expect(app(LepoDepositMatcher::class)->detect($topup))->toBeTrue();
    expect(fn () => app(App\Domain\CardIssuance\Providers\Lepo\LepoTopUps::class)->cancel($stale))
        ->toThrow(App\Domain\CardIssuance\Providers\CardProviderException::class);

    expect($topup->fresh()?->status)->toBe('deposit_received')->and($topup->fresh()?->provider_deposit_id)->toBe('dep-1');
});

it('does not link a deposit to a top-up that was just cancelled', function (): void {
    $topup = dmTopUp(dmCard());
    $stale = CardTopUp::query()->findOrFail($topup->id);
    app(App\Domain\CardIssuance\Providers\Lepo\LepoTopUps::class)->cancel($topup);
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [dmDeposit()]])]);

    expect(app(LepoDepositMatcher::class)->detect($stale))->toBeFalse()
        ->and($topup->fresh()?->status)->toBe('cancelled')
        ->and($topup->fresh()?->provider_deposit_id)->toBeNull();
});

it('lets the database refuse one deposit on two top-ups', function (): void {
    $card = dmCard();
    dmTopUp($card, ['status' => 'completed', 'provider_deposit_id' => 'dep-9']);

    expect(fn () => dmTopUp($card, ['status' => 'deposit_received', 'provider_deposit_id' => 'dep-9']))->toThrow(Illuminate\Database\QueryException::class);
});

it('falls back to the amount when the transaction hash finds nothing', function (): void {
    $topup = dmTopUp(dmCard(), ['tx_hash' => '0x' . str_repeat('d', 64)]);
    Http::fake(fn (Request $r) => str_contains($r->url(), 'transactionHash=')
        ? Http::response(['transfers' => []])
        : Http::response(['transfers' => [dmDeposit()]]));

    expect(app(LepoDepositMatcher::class)->detect($topup))->toBeTrue();
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'startTime='));
});

it('finds unmatched deposits to a retired address and before the last week', function (): void {
    $card = dmCard();
    $holder = $card->cardholder()->firstOrFail();
    $account = CardFundingAccount::query()->where('cardholder_id', $holder->id)->firstOrFail();
    $account->forceFill(['created_at' => now()->subDays(30)])->save();
    $account->depositAddresses()->create(['provider' => 'lepo', 'network' => 'polygon', 'asset' => 'USDC', 'address' => '0xRetired000000000000000000000000000000001', 'is_active' => false]);
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [
        dmDeposit(['id' => 'dep-old', 'destination' => ['chain' => 'POLYGON', 'address' => '0xretired000000000000000000000000000000001']]),
    ]])]);

    expect(array_column(app(LepoDepositMatcher::class)->findUnmatched($holder), 'id'))->toBe(['dep-old']);
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'startTime=' . $account->created_at?->copy()->subDay()->getTimestampMs()));
});

it('reads every page of transfers when looking for unmatched deposits', function (): void {
    $card = dmCard();
    $holder = $card->cardholder()->firstOrFail();
    $first = array_map(fn (int $i): array => dmDeposit(['id' => "dep-p1-{$i}", 'status' => 'PENDING']), range(1, 100));
    Http::fake(fn (Request $r) => str_contains($r->url(), 'page=2')
        ? Http::response(['transfers' => [dmDeposit(['id' => 'dep-page-2'])]])
        : Http::response(['transfers' => $first]));

    expect(array_column(app(LepoDepositMatcher::class)->findUnmatched($holder), 'id'))->toBe(['dep-page-2']);
});

it('lists deposits that belong to no top-up', function (): void {
    $card = dmCard();
    dmTopUp($card, ['status' => 'completed', 'provider_deposit_id' => 'dep-1']);
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [
        dmDeposit(),
        dmDeposit(['id' => 'dep-2', 'amount' => ['amount' => 40.123456]]),
        dmDeposit(['id' => 'dep-3', 'status' => 'PENDING']),
    ]])]);

    $holder = $card->cardholder()->firstOrFail();
    expect(app(LepoDepositMatcher::class)->findUnmatched($holder))->toBe([
        ['id' => 'dep-2', 'amount' => '40.123456', 'currency' => 'USDC', 'network' => 'arbitrum', 'address' => DM_ADDRESS],
    ]);
});

it('reads the network from the source chain when the destination has none, as Lepo sends a wallet deposit', function (): void {
    // Lepo's crypto transfer for a deposit into the wallet names the chain
    // only on the sending side and leaves destination.chain empty; the
    // amount is a whole number and the status is COMPLETE.
    $topup = dmTopUp(dmCard(), ['network' => 'polygon', 'amount' => '10.000000', 'status' => 'expired', 'expires_at' => now()->subHour()]);
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [dmDeposit([
        'status'      => 'COMPLETE',
        'source'      => ['type' => 'BLOCKCHAIN', 'chain' => 'MATIC', 'address' => '0xsender'],
        'destination' => ['type' => 'WALLET', 'chain' => null],
        'amount'      => ['amount' => 10, 'currency' => 'USDC'],
    ])]])]);

    expect(app(LepoDepositMatcher::class)->detect($topup))->toBeTrue()
        ->and($topup->fresh()?->status)->toBe('deposit_received')
        ->and((string) $topup->fresh()?->received_amount)->toBe('10.000000');
});

it('still refuses a deposit whose source chain is another network', function (): void {
    $topup = dmTopUp(dmCard(), ['network' => 'polygon', 'amount' => '10.000000']);
    Http::fake(['lepo.test/api/v2/transfers/crypto-transactions*' => Http::response(['transfers' => [dmDeposit([
        'source'      => ['chain' => 'ARBITRUM'],
        'destination' => ['chain' => null],
        'amount'      => ['amount' => 10, 'currency' => 'USDC'],
    ])]])]);

    expect(app(LepoDepositMatcher::class)->detect($topup))->toBeFalse();
});
