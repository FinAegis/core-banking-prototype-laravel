<?php

/**
 * One shape for a Lepo card transaction, whether it comes from the card
 * transaction list or from a card.transaction webhook. Lepo sends the same
 * field as a number in one delivery and as a string in the next, so every
 * case below uses our own minimal rows, never Lepo's samples.
 */

declare(strict_types=1);

use App\Domain\CardIssuance\Providers\Lepo\LepoCardTransactionParser;

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function txRow(array $overrides = []): array
{
    return array_merge([
        'cardTransactionId' => 'ctx-1', 'transactionType' => 'card_payment', 'type' => 'Consumption', 'amount' => 8.2, 'currency' => 'USD',
        'fee'               => 0.16, 'status' => 'pending', 'merchantName' => 'Test Grocery', 'merchantCountry' => 'RS',
        'transactionDate'   => '2026-12-01T10:00:00Z', 'transactionCurrency' => 'RSD', 'transactionAmount' => 960, 'relatedCardTransactionId' => null,
        'remark'            => '',
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $row
 * @return array<string, mixed>
 */
function parseTx(array $row): array
{
    return app(LepoCardTransactionParser::class)->parse($row);
}

it('reads a webhook payment into the list shape', function (): void {
    expect(parseTx(txRow()))->toBe([
        'id'            => 'ctx-1', 'type' => 'payment', 'direction' => 'debit', 'amount' => '8.20', 'currency' => 'USD', 'fee' => '0.16',
        'status'        => 'pending', 'merchant' => 'Test Grocery', 'merchant_country' => 'RS', 'occurred_at' => '2026-12-01T10:00:00Z',
        'provider_type' => 'card_payment', 'related_id' => null, 'local_amount' => '960.00', 'local_currency' => 'RSD', 'decline_reason' => null, 'decline_code' => null,
    ]);
});

it('accepts the type as a number and the local amount as a string', function (): void {
    $tx = parseTx(txRow(['type' => 1, 'transactionAmount' => '1210.5', 'merchantCountry' => 'SRB']));

    expect($tx['type'])->toBe('payment')
        ->and($tx['provider_type'])->toBe('card_payment')
        ->and($tx['local_amount'])->toBe('1210.50')
        ->and($tx['merchant_country'])->toBe('RS');
});

it('falls back to "other" when only a numeric type is known', function (): void {
    $tx = parseTx(txRow(['transactionType' => null, 'type' => 7, 'amount' => '-2.00']));

    expect($tx['type'])->toBe('other')
        ->and($tx['direction'])->toBe('debit')
        ->and($tx['amount'])->toBe('2.00')
        ->and($tx['provider_type'])->toBeNull();
});

it('links a payment fee to its payment', function (): void {
    $tx = parseTx(txRow([
        'cardTransactionId'        => 'ctx-2', 'transactionType' => 'card_payment_fee', 'type' => 'Fee_Consumption', 'amount' => 0.4, 'fee' => 0.4,
        'status'                   => 'closed', 'merchantName' => '', 'merchantCountry' => '', 'transactionCurrency' => 'USD', 'transactionAmount' => 0,
        'relatedCardTransactionId' => 'ctx-1',
    ]));

    expect($tx)->toMatchArray([
        'type'     => 'fee', 'direction' => 'debit', 'amount' => '0.40', 'status' => 'completed', 'related_id' => 'ctx-1',
        'merchant' => null, 'merchant_country' => null, 'local_amount' => null, 'local_currency' => null,
    ]);
});

it('reads a provider-only fee type', function (): void {
    expect(parseTx(txRow(['transactionType' => null, 'type' => 'Fee_Consumption']))['type'])->toBe('fee');
});

it('links a reversal to the payment it returns', function (): void {
    $tx = parseTx(txRow(['cardTransactionId' => 'ctx-3', 'transactionType' => 'card_payment_reversal', 'type' => 'Credit', 'status' => 'closed', 'relatedCardTransactionId' => 'ctx-1']));

    expect($tx)->toMatchArray(['type' => 'refund', 'direction' => 'credit', 'status' => 'completed', 'related_id' => 'ctx-1']);
});

it('treats a credit tied to an earlier payment as a refund', function (): void {
    expect(parseTx(txRow(['transactionType' => null, 'type' => 'Credit', 'relatedCardTransactionId' => 'ctx-1']))['type'])->toBe('refund')
        ->and(parseTx(txRow(['transactionType' => null, 'type' => 'Credit']))['type'])->toBe('top_up');
});

it('gives the reason of a declined payment', function (): void {
    $tx = parseTx(txRow(['status' => 'fail', 'remark' => 'Insufficient balance']));

    expect($tx['status'])->toBe('failed')->and($tx['decline_reason'])->toBe('Insufficient balance');
});

it('gives a stable decline code the app can word itself', function (string $remark, string $code): void {
    expect(parseTx(txRow(['status' => 'fail', 'remark' => $remark]))['decline_code'])->toBe($code);
})->with([
    'insufficient balance' => ['Insufficient balance', 'insufficient_funds'],
    'not enough funds'     => ['NOT ENOUGH FUNDS on card', 'insufficient_funds'],
    'expired card'         => ['Card expired', 'expired'],
    'frozen card'          => ['Card is frozen', 'card_frozen'],
    'blocked card'         => ['Card blocked by issuer', 'card_frozen'],
    'limit'                => ['Daily limit exceeded', 'limit_exceeded'],
    'merchant'             => ['Merchant category not allowed', 'merchant_blocked'],
    'unknown text'         => ['Do not honour', 'other'],
    'no text'              => ['', 'other'],
]);

it('gives no decline code to a payment that went through', function (): void {
    expect(parseTx(txRow(['status' => 'closed', 'remark' => 'Insufficient balance']))['decline_code'])->toBeNull();
});

it('keeps the remark of a completed payment out of the decline reason', function (): void {
    expect(parseTx(txRow(['status' => 'closed', 'remark' => 'Order ID: 123']))['decline_reason'])->toBeNull();
});

it('trims merchant fields and normalises the country', function (): void {
    $tx = parseTx(txRow(['merchantName' => '  Test Kiosk  ', 'merchantCountry' => ' lva ']));

    expect($tx['merchant'])->toBe('Test Kiosk')->and($tx['merchant_country'])->toBe('LV');
});

it('keeps a country code it cannot map', function (): void {
    expect(parseTx(txRow(['merchantCountry' => 'XQZ']))['merchant_country'])->toBe('XQZ');
});

it('reads the list fields: id, transaction time and a canonical type', function (): void {
    $tx = parseTx(['id' => 't1', 'type' => 'card_payment', 'amount' => '42.5', 'currency' => 'USD', 'status' => 'completed', 'transactionTime' => '2026-11-22T10:00:00Z']);

    expect($tx)->toMatchArray(['id' => 't1', 'type' => 'payment', 'occurred_at' => '2026-11-22T10:00:00Z', 'provider_type' => 'card_payment', 'local_amount' => null]);
});

it('never fails on missing or odd fields', function (): void {
    expect(parseTx(['amount' => ['x'], 'status' => 5, 'merchantCountry' => 12]))->toMatchArray([
        'id' => '', 'type' => 'other', 'amount' => '0.00', 'currency' => 'USD', 'status' => 'unknown', 'merchant_country' => null,
    ]);
});
