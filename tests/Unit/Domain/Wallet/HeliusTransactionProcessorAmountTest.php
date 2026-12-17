<?php

declare(strict_types=1);

use App\Domain\Wallet\Services\HeliusTransactionProcessor;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Helius sends tokenAmount as a JSON number. A tiny amount (often an
 * address-poisoning dust transfer) decodes as a float such as 1.0E-6, and
 * bcmath refuses scientific notation.
 *
 * @return array<string, mixed>
 */
function heliusAmountTx(mixed $tokenAmount): array
{
    return ['tokenTransfers' => [['tokenAmount' => $tokenAmount, 'mint' => 'm']], 'nativeTransfers' => []];
}

it('reads a tiny token amount that arrives in scientific notation', function (): void {
    $processor = app(HeliusTransactionProcessor::class);

    expect($processor->resolveAmount(heliusAmountTx(1.0E-6)))->toBe('0.00000100')
        ->and($processor->resolveAmount(heliusAmountTx('2.5e-7')))->toBe('0.00000025')
        ->and($processor->resolveAmount(heliusAmountTx(1.0E-12)))->toBe('0.00000000');
});

it('keeps every digit of a plain decimal token amount', function (): void {
    $processor = app(HeliusTransactionProcessor::class);

    expect($processor->resolveAmount(heliusAmountTx('123456789.12345678')))->toBe('123456789.12345678')
        ->and($processor->resolveAmount(heliusAmountTx(25.5)))->toBe('25.50000000')
        ->and($processor->resolveAmount(heliusAmountTx(7)))->toBe('7.00000000')
        ->and($processor->resolveAmount(heliusAmountTx('abc')))->toBe('0.00000000');
});

it('reads a lamport amount that arrives as a large float', function (): void {
    $processor = app(HeliusTransactionProcessor::class);
    $tx = ['tokenTransfers' => [], 'nativeTransfers' => [['amount' => 1.0E+19]]];

    expect($processor->resolveAmount($tx))->toBe('10000000000.000000000');
});

it('keeps an integer lamport amount exact', function (): void {
    $processor = app(HeliusTransactionProcessor::class);
    $tx = ['tokenTransfers' => [], 'nativeTransfers' => [['amount' => 9007199254740993]]];

    expect($processor->resolveAmount($tx))->toBe('9007199.254740993');
});
