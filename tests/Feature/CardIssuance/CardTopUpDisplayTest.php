<?php

declare(strict_types=1);

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\CardFundingAccount;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Models\CardTopUp;
use App\Domain\MobilePayment\Enums\ActivityItemType;
use App\Domain\MobilePayment\Models\ActivityFeedItem;
use App\Domain\Wallet\Models\WalletSendRecord;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

const DISPLAY_DEPOSIT = '0xAbCdEf0000000000000000000000000000738aFc';

beforeEach(function (): void {
    config([
        'cache.default'                                  => 'array',
        'cardissuance.issuers.lepo.base_url'             => 'https://lepo.test/api/v2',
        'cardissuance.issuers.lepo.api_key'              => 'test-key',
        'cardissuance.issuers.lepo.card_type_id_virtual' => '145',
        'cardissuance.providers.enabled'                 => 'lepo',
        'cardissuance.providers.default'                 => 'lepo',
        'cardissuance.providers.lepo_pilot_only'         => true,
    ]);
    Carbon::setTestNow('2026-12-04 12:20:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function displayUser(): User
{
    $user = User::factory()->create();
    config(['cardissuance.providers.lepo_pilot_users' => $user->uuid]);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    return $user;
}

function displayCard(User $user, ?string $token = '672', ?string $last4 = '6129'): Card
{
    $cardholder = new Cardholder();
    $cardholder->forceFill([
        'user_id'    => $user->id, 'provider' => 'lepo', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'phone' => '+37060000000',
        'kyc_status' => 'verified', 'issuer_cardholder_id' => '12345', 'verified_at' => now(),
    ])->save();
    $account = CardFundingAccount::create(['user_id' => $user->id, 'cardholder_id' => $cardholder->id, 'provider' => 'lepo', 'status' => 'active']);
    $account->depositAddresses()->create(['provider' => 'lepo', 'network' => 'polygon', 'asset' => 'USDC', 'address' => DISPLAY_DEPOSIT, 'is_active' => true]);

    return Card::create([
        'user_id' => $user->id, 'cardholder_id' => $cardholder->id, 'funding_account_id' => $account->id, 'issuer' => 'lepo',
        'status'  => $token === null ? 'pending' : 'active', 'issuer_card_token' => $token, 'last4' => $last4, 'network' => 'visa', 'currency' => 'USD',
    ]);
}

function displayTopUp(Card $card, string $status, string $createdAt, string $amount = '10.000000'): CardTopUp
{
    $topup = new CardTopUp();
    $topup->forceFill([
        'user_id'    => $card->user_id, 'card_id' => $card->id, 'funding_account_id' => $card->funding_account_id, 'provider' => 'lepo', 'source' => 'app',
        'asset'      => 'USDC', 'network' => 'polygon', 'amount' => $amount, 'deposit_address' => DISPLAY_DEPOSIT, 'status' => $status,
        'expires_at' => Carbon::parse($createdAt)->addHour(), 'created_at' => $createdAt, 'updated_at' => $createdAt,
    ])->save();

    return $topup;
}

function displaySend(User $user, string $to, string $at, string $amount = '10.00000000', string $status = 'confirmed'): ActivityFeedItem
{
    $record = new WalletSendRecord();
    $record->forceFill([
        'public_id'       => (string) Str::uuid(), 'user_id' => $user->id, 'network' => 'polygon', 'asset' => 'USDC', 'amount' => $amount,
        'sender_address'  => '0x3b6ae1638c11540f7b86d75b0843506fa9942ea5', 'recipient_address' => strtolower($to), 'status' => $status,
        'idempotency_key' => (string) Str::uuid(), 'created_at' => $at, 'updated_at' => $at,
    ])->save();

    return ActivityFeedItem::query()->where('reference_type', WalletSendRecord::class)->where('reference_id', $record->id)->firstOrFail();
}

/**
 * @return array<string, mixed>
 */
function walletItem(mixed $test, string $id): array
{
    $items = $test->getJson('/api/v1/wallet/transactions')->assertOk()->json('data.items');
    $item = collect($items)->firstWhere('id', $id);
    expect($item)->toBeArray();

    return $item;
}

it('names a wallet send that topped up a card', function (): void {
    $user = displayUser();
    $card = displayCard($user);
    displayTopUp($card, CardTopUp::STATUS_COMPLETED, '2026-12-04 12:11:32');
    $send = displaySend($user, DISPLAY_DEPOSIT, '2026-12-04 12:11:34');

    $item = walletItem($this, $send->id);

    expect($item['type'])->toBe(ActivityItemType::TRANSFER_OUT->value)
        ->and((string) $item['amount'])->toStartWith('-10')
        ->and($item['note'])->toBe('Added to card ending 6129')
        ->and($item['metadata'])->toBe(['card_id' => $card->id]);
});

it('says "your card" while the card has no number yet', function (): void {
    $user = displayUser();
    $card = displayCard($user, null, null);
    displayTopUp($card, CardTopUp::STATUS_CONVERTING, '2026-12-04 12:11:32');
    $send = displaySend($user, DISPLAY_DEPOSIT, '2026-12-04 12:11:34');

    $item = walletItem($this, $send->id);

    expect($item['note'])->toBe('Added to your card')
        ->and($item['metadata'])->toBe(['card_id' => $card->id]);
});

it('picks the top-up of the same amount when two cards were topped up', function (): void {
    $user = displayUser();
    $first = displayCard($user);
    $second = Card::create([
        'user_id' => $user->id, 'cardholder_id' => $first->cardholder_id, 'funding_account_id' => $first->funding_account_id, 'issuer' => 'lepo',
        'status'  => 'active', 'issuer_card_token' => '667', 'last4' => '4410', 'network' => 'visa', 'currency' => 'USD',
    ]);
    displayTopUp($first, CardTopUp::STATUS_COMPLETED, '2026-12-04 12:10:00', '25.000000');
    displayTopUp($second, CardTopUp::STATUS_COMPLETED, '2026-12-04 12:09:00', '10.000000');
    $send = displaySend($user, DISPLAY_DEPOSIT, '2026-12-04 12:11:34');

    expect(walletItem($this, $send->id)['note'])->toBe('Added to card ending 4410');
});

it('says "your card" for a send to the card address with no top-up nearby', function (): void {
    $user = displayUser();
    $card = displayCard($user);
    displayTopUp($card, CardTopUp::STATUS_COMPLETED, '2026-12-01 09:00:00');
    $send = displaySend($user, DISPLAY_DEPOSIT, '2026-12-04 12:11:34');

    $item = walletItem($this, $send->id);

    expect($item['note'])->toBe('Added to your card')
        ->and($item)->not->toHaveKey('metadata');
});

it('leaves other sends as they are', function (): void {
    $user = displayUser();
    $card = displayCard($user);
    displayTopUp($card, CardTopUp::STATUS_COMPLETED, '2026-12-04 12:11:32');
    $send = displaySend($user, '0x' . str_repeat('9', 40), '2026-12-04 12:11:34');

    $item = walletItem($this, $send->id);

    expect($item)->not->toHaveKey('note')
        ->and($item)->not->toHaveKey('metadata');
});

it('never names another user\'s card', function (): void {
    $owner = User::factory()->create();
    $card = displayCard($owner);
    displayTopUp($card, CardTopUp::STATUS_COMPLETED, '2026-12-04 12:11:32');
    $user = displayUser();
    $send = displaySend($user, DISPLAY_DEPOSIT, '2026-12-04 12:11:34');

    $item = walletItem($this, $send->id);

    expect($item)->not->toHaveKey('note')
        ->and($item)->not->toHaveKey('metadata');
});

/**
 * Lepo's card list with one finished top-up row.
 */
function fakeLepoCardList(): void
{
    Http::fake(['lepo.test/*' => Http::response(['transactions' => [[
        'id'              => 9001, 'type' => 'card_topup', 'status' => 'CLOSED', 'amount' => 8.86, 'fee' => 0.13, 'currency' => 'USD',
        'transactionTime' => '2026-12-02T20:51:19.476Z', 'transactionAmount' => 8.86, 'transactionCurrency' => 'USD',
    ]], 'total' => 1, 'pageTotal' => 1, 'currentPage' => 0, 'hasMorePages' => false], 200)]);
}

it('shows a top-up that is still moving money first in card activity', function (string $status): void {
    $user = displayUser();
    $card = displayCard($user);
    $topup = displayTopUp($card, $status, '2026-12-04 12:11:32');
    fakeLepoCardList();

    $items = $this->getJson("/api/v1/cards/issued/{$card->id}/transactions")->assertOk()->json('data.items');

    expect($items)->toHaveCount(2)
        ->and($items[0])->toBe([
            'id'            => "topup:{$topup->id}", 'type' => 'top_up', 'direction' => 'credit', 'amount' => '10.00', 'currency' => 'USDC', 'fee' => '0.00',
            'status'        => 'pending', 'merchant' => null, 'merchant_country' => null, 'occurred_at' => '2026-12-04T12:11:32+00:00',
            'provider_type' => null, 'related_id' => null, 'local_amount' => null, 'local_currency' => null, 'decline_reason' => null, 'decline_code' => null,
        ])
        ->and($items[1]['type'])->toBe('top_up')
        ->and($items[1]['status'])->toBe('completed');
})->with([CardTopUp::STATUS_DEPOSIT_RECEIVED, CardTopUp::STATUS_CONVERTING, CardTopUp::STATUS_LOADING]);

it('shows a top-up that waits for its deposit only after the money was sent', function (): void {
    $user = displayUser();
    $card = displayCard($user);
    $topup = displayTopUp($card, CardTopUp::STATUS_AWAITING_DEPOSIT, '2026-12-04 12:11:32');
    fakeLepoCardList();

    $before = $this->getJson("/api/v1/cards/issued/{$card->id}/transactions")->assertOk()->json('data.items');
    expect(collect($before)->pluck('id')->all())->not->toContain("topup:{$topup->id}");

    displaySend($user, DISPLAY_DEPOSIT, '2026-12-04 12:11:34', '10.00000000', 'submitted');

    $after = $this->getJson("/api/v1/cards/issued/{$card->id}/transactions")->assertOk()->json('data.items');
    expect($after[0]['id'])->toBe("topup:{$topup->id}");
});

it('does not count a failed send as money on the way', function (): void {
    $user = displayUser();
    $card = displayCard($user);
    $topup = displayTopUp($card, CardTopUp::STATUS_AWAITING_DEPOSIT, '2026-12-04 12:11:32');
    displaySend($user, DISPLAY_DEPOSIT, '2026-12-04 12:11:34', '10.00000000', 'failed');
    fakeLepoCardList();

    $items = $this->getJson("/api/v1/cards/issued/{$card->id}/transactions")->assertOk()->json('data.items');

    expect(collect($items)->pluck('id')->all())->not->toContain("topup:{$topup->id}");
});

it('drops a top-up once it has ended', function (string $status): void {
    $user = displayUser();
    $card = displayCard($user);
    $topup = displayTopUp($card, $status, '2026-12-04 12:11:32');
    displaySend($user, DISPLAY_DEPOSIT, '2026-12-04 12:11:34');
    fakeLepoCardList();

    $items = $this->getJson("/api/v1/cards/issued/{$card->id}/transactions")->assertOk()->json('data.items');

    expect(collect($items)->pluck('id')->all())->not->toContain("topup:{$topup->id}");
})->with([CardTopUp::STATUS_COMPLETED, CardTopUp::STATUS_FAILED, CardTopUp::STATUS_EXPIRED, CardTopUp::STATUS_CANCELLED, CardTopUp::STATUS_NEEDS_ATTENTION]);

it('shows the pending top-up only on the first page', function (): void {
    $user = displayUser();
    $card = displayCard($user);
    displayTopUp($card, CardTopUp::STATUS_CONVERTING, '2026-12-04 12:11:32');
    fakeLepoCardList();

    $items = $this->getJson("/api/v1/cards/issued/{$card->id}/transactions?page=1")->assertOk()->json('data.items');

    expect(collect($items)->pluck('type')->all())->toBe(['top_up'])
        ->and($items[0]['status'])->toBe('completed');
});

it('shows the pending top-up of a card the partner has not opened yet', function (): void {
    $user = displayUser();
    $card = displayCard($user, null, null);
    $topup = displayTopUp($card, CardTopUp::STATUS_CONVERTING, '2026-12-04 12:11:32');
    Http::fake();

    $this->getJson("/api/v1/cards/issued/{$card->id}/transactions")
        ->assertOk()
        ->assertJsonPath('data.items.0.id', "topup:{$topup->id}")
        ->assertJsonPath('data.items.0.status', 'pending')
        ->assertJsonCount(1, 'data.items');

    Http::assertNothingSent();
});

it('names the top-up send in the transaction detail too', function (): void {
    $user = displayUser();
    $card = displayCard($user);
    displayTopUp($card, CardTopUp::STATUS_COMPLETED, '2026-12-04 12:11:32');
    $send = displaySend($user, DISPLAY_DEPOSIT, '2026-12-04 12:11:34');
    $other = displaySend($user, '0x' . str_repeat('9', 40), '2026-12-04 12:12:00');

    $this->getJson("/api/v1/wallet/transactions/{$send->id}")
        ->assertOk()
        ->assertJsonPath('data.type', ActivityItemType::TRANSFER_OUT->value)
        ->assertJsonPath('data.note', 'Added to card ending 6129')
        ->assertJsonPath('data.metadata', ['card_id' => $card->id]);

    $detail = $this->getJson("/api/v1/wallet/transactions/{$other->id}")->assertOk()->json('data');
    expect($detail)->not->toHaveKey('note')
        ->and($detail)->not->toHaveKey('metadata');
});
