<?php

/**
 * card.transaction webhooks: the card's balance is read again from Lepo and
 * the app gets the transaction on the user's channel, in the same shape as
 * the transaction list. Rows are our own minimal fixtures.
 */

declare(strict_types=1);

use App\Domain\CardIssuance\Events\Broadcast\CardStateChanged;
use App\Domain\CardIssuance\Events\Broadcast\CardTransactionUpdated;
use App\Domain\CardIssuance\Models\Card;
use App\Domain\CardIssuance\Models\Cardholder;
use App\Domain\CardIssuance\Webhooks\LepoWebhookRouter;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'cardissuance.issuers.lepo.base_url' => 'https://lepo.test/api/v2',
        'cardissuance.issuers.lepo.api_key'  => 'test-key',
    ]);
    Event::fake([CardStateChanged::class, CardTransactionUpdated::class]);
});

function txWebhookCard(?string $token = '777', string $provider = 'lepo'): Card
{
    $user = User::factory()->create();
    $cardholder = new Cardholder();
    $cardholder->forceFill([
        'user_id' => $user->id, 'provider' => $provider, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'kyc_status' => 'verified', 'issuer_cardholder_id' => '12345',
    ]);
    $cardholder->save();

    return Card::create([
        'user_id'           => $user->id, 'cardholder_id' => $cardholder->id, 'issuer' => $provider, 'status' => 'active',
        'issuer_card_token' => $token, 'last4' => '1234', 'network' => 'visa', 'balance_cents' => 1000,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function txWebhookData(array $overrides = []): array
{
    return array_merge([
        'transactionId'     => 1, 'userId' => 12345, 'cardId' => 777, 'transactionType' => 'card_payment', 'type' => 1,
        'amount'            => 8.2, 'currency' => 'USD', 'fee' => 0.16, 'status' => 'pending', 'transactionDate' => '2026-12-01T10:00:00Z',
        'merchantName'      => 'Test Grocery', 'merchantCountry' => 'SRB', 'transactionCurrency' => 'RSD', 'transactionAmount' => '960',
        'cardTransactionId' => 'ctx-1', 'relatedCardTransactionId' => null, 'remark' => '',
    ], $overrides);
}

/**
 * @return array<string, mixed>
 */
function lepoCardRead(string $available = '3.37', string $status = 'ACTIVE'): array
{
    return ['id'  => 777, 'userId' => 12345, 'cardNumber' => '****-****-****-1234', 'cardNetwork' => 'Visa', 'status' => $status,
        'balance' => ['available' => $available, 'pending' => '0', 'frozen' => '0']];
}

it('reads the new balance and sends the payment to the app', function (): void {
    $card = txWebhookCard();
    Http::fake(['lepo.test/api/v2/cards/777*' => Http::response(lepoCardRead('3.37'))]);

    app(LepoWebhookRouter::class)->route('card.transaction', txWebhookData(), 'evt_t1');

    expect($card->fresh()?->balance_cents)->toBe(337);
    Event::assertDispatched(CardTransactionUpdated::class, function (CardTransactionUpdated $e) use ($card): bool {
        return $e->userId === (int) $card->user_id && $e->cardId === $card->id && $e->balanceCents === 337
            && $e->transaction['id'] === 'ctx-1' && $e->transaction['type'] === 'payment' && $e->transaction['status'] === 'pending'
            && $e->transaction['local_amount'] === '960.00' && $e->transaction['merchant_country'] === 'RS';
    });
});

it('finds the card by our card id', function (): void {
    $card = txWebhookCard();
    Http::fake(['lepo.test/api/v2/cards/777*' => Http::response(lepoCardRead())]);

    app(LepoWebhookRouter::class)->route('card.transaction', txWebhookData(['cardId' => 999, 'externalCardId' => $card->id]), 'evt_t2');

    Event::assertDispatched(CardTransactionUpdated::class, fn (CardTransactionUpdated $e): bool => $e->cardId === $card->id);
});

it('still sends the transaction when Lepo cannot be read', function (): void {
    $card = txWebhookCard();
    Http::fake(['lepo.test/*' => Http::response(['success' => false], 500)]);

    app(LepoWebhookRouter::class)->route('card.transaction', txWebhookData(['status' => 'fail', 'remark' => 'Insufficient balance']), 'evt_t3');

    expect($card->fresh()?->balance_cents)->toBe(1000);
    Event::assertDispatched(CardTransactionUpdated::class, fn (CardTransactionUpdated $e): bool => $e->balanceCents === 1000
        && $e->transaction['status'] === 'failed' && $e->transaction['decline_reason'] === 'Insufficient balance');
});

it('ignores a transaction for an unknown card or a FinCard card', function (): void {
    txWebhookCard('777', 'fincard');
    Http::fake();

    app(LepoWebhookRouter::class)->route('card.transaction', txWebhookData(), 'evt_t4');

    Http::assertNothingSent();
    Event::assertNotDispatched(CardTransactionUpdated::class);
});

it('refreshes the card on a freeze record without announcing a payment', function (): void {
    $card = txWebhookCard();
    Http::fake(['lepo.test/api/v2/cards/777*' => Http::response(lepoCardRead('10.00', 'FROZEN'))]);

    app(LepoWebhookRouter::class)->route('card.transaction', txWebhookData(['transactionType' => 'card_freeze', 'type' => 'Freeze', 'amount' => 0]), 'evt_t5');

    expect($card->fresh()?->status)->toBe('frozen');
    Event::assertNotDispatched(CardTransactionUpdated::class);
});

it('is delivered on the user channel as card.transaction.updated', function (): void {
    $event = new CardTransactionUpdated(7, 'card-uuid', ['id' => 'ctx-1', 'type' => 'payment'], 337);

    expect($event->broadcastAs())->toBe('card.transaction.updated')
        ->and($event->broadcastOn()[0])->toBeInstanceOf(PrivateChannel::class)
        ->and($event->broadcastOn()[0]->name)->toBe('private-user.7')
        ->and($event->broadcastWith())->toBe(['card_id' => 'card-uuid', 'balance_cents' => 337, 'transaction' => ['id' => 'ctx-1', 'type' => 'payment']]);
});
