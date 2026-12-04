<?php

/**
 * Phone notifications for cards: a top-up that landed, a top-up that did not
 * go through, and a declined card payment. Each is sent once per top-up or
 * transaction, never names the card provider and never carries its text.
 */

declare(strict_types=1);

use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\CardFundingAccount;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Models\CardTopUp;
use App\Domain\CardIssuance\Providers\Lepo\LepoTopUps;
use App\Domain\CardIssuance\Services\CardPushNotifications;
use App\Domain\CardIssuance\Webhooks\LepoWebhookRouter;
use App\Domain\Mobile\Models\MobilePushNotification;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'cache.default'                      => 'array',
        'cardissuance.issuers.lepo.base_url' => 'https://lepo.test/api/v2',
        'cardissuance.issuers.lepo.api_key'  => 'test-key',
    ]);
});

function pushCard(): Card
{
    $user = User::factory()->create();
    $holder = new Cardholder();
    $holder->forceFill(['user_id' => $user->id, 'provider' => 'lepo', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'kyc_status' => 'verified', 'issuer_cardholder_id' => '12345']);
    $holder->save();
    $account = CardFundingAccount::create(['user_id' => $user->id, 'cardholder_id' => $holder->id, 'provider' => 'lepo', 'status' => 'active']);

    return Card::create(['user_id' => $user->id, 'cardholder_id' => $holder->id, 'funding_account_id' => $account->id, 'issuer' => 'lepo', 'status' => 'active',
        'issuer_card_token'        => '777', 'last4' => '1234', 'network' => 'visa', 'balance_cents' => 500]);
}

function pushTopUp(Card $card, string $status, ?int $creditedCents = null): CardTopUp
{
    $topup = new CardTopUp();
    $topup->forceFill([
        'user_id'        => $card->user_id, 'card_id' => $card->id, 'funding_account_id' => $card->funding_account_id, 'provider' => 'lepo', 'source' => 'app',
        'asset'          => 'USDC', 'network' => 'arbitrum', 'amount' => '25.000000', 'deposit_address' => '0x' . str_repeat('b', 40), 'status' => $status,
        'credited_cents' => $creditedCents, 'expires_at' => now()->addHour(),
    ])->save();

    return $topup;
}

/**
 * @return array<int, MobilePushNotification>
 */
function cardPushes(Card $card): array
{
    return MobilePushNotification::query()->where('user_id', $card->user_id)->orderBy('id')->get()->all();
}

it('tells the owner when money landed on the card, once', function (): void {
    $card = pushCard();
    $topup = pushTopUp($card, 'completed', 2350);

    app(LepoTopUps::class)->announce($topup);
    app(LepoTopUps::class)->announce($topup);

    $pushes = cardPushes($card);
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]->notification_type)->toBe('card.topup.updated')
        ->and($pushes[0]->title)->toBe('Money added to your card')
        ->and($pushes[0]->body)->toBe('23.50 USD is now on your card.')
        ->and($pushes[0]->data)->toEqual(['type' => 'card.topup.updated', 'card_id' => $card->id, 'topup_id' => $topup->id, 'status' => 'completed']);
});

it('tells the owner when a top-up did not go through', function (string $status): void {
    $card = pushCard();
    $topup = pushTopUp($card, $status);

    app(LepoTopUps::class)->announce($topup);

    $pushes = cardPushes($card);
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]->title)->toBe('Your card top-up did not go through')
        ->and($pushes[0]->body)->toBe('Open Zelta to see what happened.')
        ->and($pushes[0]->data)->toEqual(['type' => 'card.topup.updated', 'card_id' => $card->id, 'topup_id' => $topup->id, 'status' => 'failed']);
})->with(['failed', 'expired']);

it('sends nothing while a top-up is still on its way or was cancelled by the owner', function (string $status): void {
    $card = pushCard();

    app(LepoTopUps::class)->announce(pushTopUp($card, $status));

    expect(cardPushes($card))->toBeEmpty();
})->with(['awaiting_deposit', 'deposit_received', 'converting', 'loading', 'needs_attention', 'cancelled']);

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function declinedTx(array $overrides = []): array
{
    return array_merge([
        'userId' => 12345, 'cardId' => 777, 'transactionType' => 'card_payment', 'type' => 'Consumption', 'amount' => 8.2, 'currency' => 'USD',
        'status' => 'fail', 'merchantName' => 'Test Grocery', 'merchantCountry' => 'LT', 'cardTransactionId' => '7d0c2a8e-3f1b-4c5d-9e6f-0a1b2c3d4e5f',
        'remark' => 'Insufficient balance', 'transactionDate' => '2026-12-02T10:00:00Z',
    ], $overrides);
}

it('tells the owner a card payment was declined, in our own words, once', function (): void {
    $card = pushCard();
    Http::fake(['lepo.test/api/v2/cards/777*' => Http::response(['id' => 777, 'status' => 'ACTIVE', 'cardNumber' => '****1234', 'balance' => ['available' => '5.00']])]);

    app(LepoWebhookRouter::class)->route('card.transaction', declinedTx(), 'evt_d1');
    app(LepoWebhookRouter::class)->route('card.transaction', declinedTx(), 'evt_d1_retry');

    $pushes = cardPushes($card);
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]->notification_type)->toBe('card.transaction.declined')
        ->and($pushes[0]->title)->toBe('Card payment declined')
        ->and($pushes[0]->body)->toBe('There was not enough money on your card for Test Grocery.')
        ->and($pushes[0]->data)->toEqual(['type' => 'card.transaction.declined', 'card_id' => $card->id, 'transaction_id' => '7d0c2a8e-3f1b-4c5d-9e6f-0a1b2c3d4e5f', 'decline_code' => 'insufficient_funds'])
        ->and((string) json_encode($pushes[0]->toArray()))->not->toContain('Insufficient balance')->not->toContain('Lepo');
});

it('words each decline code', function (string $remark, string $body): void {
    $card = pushCard();

    app(CardPushNotifications::class)->transactionDeclined($card, app(App\Domain\CardIssuance\Providers\Lepo\LepoCardTransactionParser::class)->parse(declinedTx(['remark' => $remark])));

    expect(cardPushes($card)[0]->body ?? null)->toBe($body);
})->with([
    ['Card expired', 'Your card has expired.'],
    ['Card is frozen', 'Your card is frozen. Unfreeze it in Zelta to pay.'],
    ['Daily limit exceeded', 'This payment is over your card limit.'],
    ['Merchant not allowed', 'This shop does not accept your card.'],
    ['Do not honour', 'Your payment at Test Grocery was declined.'],
]);

it('words a decline without a merchant name', function (): void {
    $card = pushCard();
    $parser = app(App\Domain\CardIssuance\Providers\Lepo\LepoCardTransactionParser::class);

    app(CardPushNotifications::class)->transactionDeclined($card, $parser->parse(declinedTx(['merchantName' => '', 'remark' => 'Do not honour'])));

    expect(cardPushes($card)[0]->body ?? null)->toBe('Your card payment was declined.');
});

it('sends no decline push for a payment that went through or a fee', function (): void {
    $card = pushCard();
    $parser = app(App\Domain\CardIssuance\Providers\Lepo\LepoCardTransactionParser::class);

    app(CardPushNotifications::class)->transactionDeclined($card, $parser->parse(declinedTx(['status' => 'closed'])));
    app(CardPushNotifications::class)->transactionDeclined($card, $parser->parse(declinedTx(['transactionType' => 'card_payment_fee', 'cardTransactionId' => 'f-1'])));

    expect(cardPushes($card))->toBeEmpty();
});

it('cleans and shortens the merchant name before it goes to the lock screen', function (): void {
    $card = pushCard();
    $parser = app(App\Domain\CardIssuance\Providers\Lepo\LepoCardTransactionParser::class);
    $merchant = "Very\tLong\nMerchant\u{0007} Name " . str_repeat('X', 80);

    app(CardPushNotifications::class)->transactionDeclined($card, $parser->parse(declinedTx(['merchantName' => $merchant, 'remark' => 'Do not honour'])));

    $body = cardPushes($card)[0]->body ?? '';
    expect($body)->toStartWith('Your payment at Very Long Merchant Name ')
        ->and(mb_strlen($body))->toBeLessThanOrEqual(80)
        ->and($body)->not->toMatch('/[\x00-\x1F\x7F]/');
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function paidTx(array $overrides = []): array
{
    return array_merge(declinedTx(['status' => 'processing', 'remark' => null]), $overrides);
}

function pushCardRead(): void
{
    Http::fake(['lepo.test/api/v2/cards/777*' => Http::response(['id' => 777, 'status' => 'ACTIVE', 'cardNumber' => '****1234', 'balance' => ['available' => '5.00']])]);
}

it('tells the owner about a card payment once, and stays quiet when it settles', function (): void {
    $card = pushCard();
    pushCardRead();

    app(LepoWebhookRouter::class)->route('card.transaction', paidTx(), 'evt_p1');
    app(LepoWebhookRouter::class)->route('card.transaction', paidTx(['status' => 'closed']), 'evt_p1_settled');

    $pushes = cardPushes($card);
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]->notification_type)->toBe('card.transaction.paid')
        ->and($pushes[0]->title)->toBe('Card payment')
        ->and($pushes[0]->body)->toBe('You paid 8.20 USD at Test Grocery.')
        ->and($pushes[0]->data)->toEqual(['type' => 'card.transaction.paid', 'card_id' => $card->id, 'transaction_id' => '7d0c2a8e-3f1b-4c5d-9e6f-0a1b2c3d4e5f'])
        ->and((string) json_encode($pushes[0]->toArray()))->not->toContain('Lepo');
});

it('words a card payment from what the transaction carries', function (array $overrides, string $body): void {
    $card = pushCard();
    $parser = app(App\Domain\CardIssuance\Providers\Lepo\LepoCardTransactionParser::class);

    app(CardPushNotifications::class)->transactionUpdated($card, $parser->parse(paidTx($overrides)));

    expect(cardPushes($card)[0]->body ?? null)->toBe($body);
})->with([
    'completed at once'          => [['status' => 'closed'], 'You paid 8.20 USD at Test Grocery.'],
    'no merchant'                => [['merchantName' => ''], 'You paid 8.20 USD with your card.'],
    'merchant in another money'  => [['transactionAmount' => '7.6', 'transactionCurrency' => 'EUR'], 'You paid 7.60 EUR (8.20 USD) at Test Grocery.'],
    'merchant in the same money' => [['transactionAmount' => 8.2, 'transactionCurrency' => 'USD'], 'You paid 8.20 USD at Test Grocery.'],
    'cash machine'               => [['transactionType' => 'atm_withdrawal', 'type' => 'ATM', 'amount' => 50, 'merchantName' => 'Bank ATM 12'], 'You took out 50.00 USD at a cash machine.'],
    'cash withdrawal'            => [['transactionType' => 'cash_withdrawal', 'amount' => '20'], 'You took out 20.00 USD at a cash machine.'],
]);

it('tells the owner when money comes back to the card, once', function (array $overrides, string $body): void {
    $card = pushCard();
    $parser = app(App\Domain\CardIssuance\Providers\Lepo\LepoCardTransactionParser::class);
    $refund = paidTx(array_merge(['transactionType' => 'card_payment_reversal', 'cardTransactionId' => 'r-1', 'relatedCardTransactionId' => 'p-0', 'status' => 'closed'], $overrides));

    app(CardPushNotifications::class)->transactionUpdated($card, $parser->parse($refund));
    app(CardPushNotifications::class)->transactionUpdated($card, $parser->parse($refund));

    $pushes = cardPushes($card);
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]->notification_type)->toBe('card.transaction.refunded')
        ->and($pushes[0]->title)->toBe('Refund')
        ->and($pushes[0]->body)->toBe($body)
        ->and($pushes[0]->data)->toEqual(['type' => 'card.transaction.refunded', 'card_id' => $card->id, 'transaction_id' => 'r-1']);
})->with([
    'with merchant'    => [[], '8.20 USD from Test Grocery is back on your card.'],
    'without merchant' => [['merchantName' => null], '8.20 USD is back on your card.'],
]);

it('sends no payment push for fees, top-ups, card unloads, zero amounts, cancelled or unknown records', function (array $overrides): void {
    $card = pushCard();
    $parser = app(App\Domain\CardIssuance\Providers\Lepo\LepoCardTransactionParser::class);

    app(CardPushNotifications::class)->transactionUpdated($card, $parser->parse(paidTx($overrides)));

    expect(cardPushes($card))->toBeEmpty();
})->with([
    'fee'               => [['transactionType' => 'card_payment_fee']],
    'top-up'            => [['transactionType' => 'card_topup', 'status' => 'closed']],
    'card unload'       => [['transactionType' => 'card_unload', 'status' => 'closed']],
    'zero amount check' => [['amount' => 0]],
    'cancelled'         => [['status' => 'cancelled']],
    'unknown status'    => [['status' => 'something_new']],
    'unknown type'      => [['transactionType' => 'something_new', 'type' => 'Other']],
    'freeze record'     => [['transactionType' => 'card_freeze']],
    'cashback credit'   => [['transactionType' => 'cashback', 'status' => 'closed']],
]);

it('stays quiet when a payment settles under its own id', function (): void {
    $card = pushCard();
    $parser = app(App\Domain\CardIssuance\Providers\Lepo\LepoCardTransactionParser::class);

    app(CardPushNotifications::class)->transactionUpdated($card, $parser->parse(paidTx(['cardTransactionId' => 'auth-1'])));
    app(CardPushNotifications::class)->transactionUpdated($card, $parser->parse(paidTx(['cardTransactionId' => 'settle-1', 'relatedCardTransactionId' => 'auth-1', 'status' => 'closed'])));

    expect(cardPushes($card))->toHaveCount(1);
});

it('still tells the owner about a declined payment through the same entry point', function (): void {
    $card = pushCard();
    $parser = app(App\Domain\CardIssuance\Providers\Lepo\LepoCardTransactionParser::class);

    app(CardPushNotifications::class)->transactionUpdated($card, $parser->parse(declinedTx()));

    expect(cardPushes($card)[0]->notification_type ?? null)->toBe('card.transaction.declined');
});

it('stays quiet when a pushed payment settles under a new id that does not name it', function (): void {
    $card = pushCard();
    $parser = app(App\Domain\CardIssuance\Providers\Lepo\LepoCardTransactionParser::class);
    $pushes = app(CardPushNotifications::class);

    $pushes->transactionUpdated($card, $parser->parse(paidTx(['cardTransactionId' => 'auth-2', 'transactionId' => 1])));
    $pushes->transactionUpdated($card, $parser->parse(paidTx(['cardTransactionId' => 'settle-2', 'transactionId' => 2, 'status' => 'closed'])));
    // The same amount at the same shop again is a new payment while it is pending.
    $pushes->transactionUpdated($card, $parser->parse(paidTx(['cardTransactionId' => 'auth-3', 'transactionId' => 3])));

    expect(cardPushes($card))->toHaveCount(2);
});
