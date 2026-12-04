<?php

declare(strict_types=1);

namespace App\Domain\Relayer\ValueObjects;

/**
 * Reads an ERC-4337 eth_getUserOperationReceipt answer. Pimlico and Alchemy
 * answer in the same shape.
 */
final class UserOperationReceipt
{
    /**
     * @param  array<string, mixed>  $receipt
     * @return array{status: string, tx_hash: ?string, receipt: array<string, mixed>}
     */
    public static function status(array $receipt): array
    {
        $success = ($receipt['success'] ?? false) === true
            || ($receipt['success'] ?? '') === 'true';

        /** @var array<string, mixed> $inner */
        $inner = is_array($receipt['receipt'] ?? null) ? $receipt['receipt'] : [];

        return [
            'status'  => $success ? 'confirmed' : 'failed',
            'tx_hash' => is_string($inner['transactionHash'] ?? null) ? $inner['transactionHash'] : null,
            'receipt' => [
                'success' => $success,
                'gasUsed' => isset($receipt['actualGasUsed'])
                    ? (int) hexdec((string) $receipt['actualGasUsed'])
                    : 0,
                'blockNumber' => isset($inner['blockNumber'])
                    ? (int) hexdec((string) $inner['blockNumber'])
                    : null,
                // Raw hex quantities for sponsorship cost accounting. Kept as
                // hex strings: 256-bit values overflow hexdec()/PHP ints, so
                // downstream converts via bcmath. `actualGasCost` is the exact
                // wei the paymaster was charged for this operation.
                'actualGasCost' => is_string($receipt['actualGasCost'] ?? null)
                    ? $receipt['actualGasCost']
                    : null,
                'txGasUsed' => is_string($inner['gasUsed'] ?? null)
                    ? $inner['gasUsed']
                    : null,
                'effectiveGasPrice' => is_string($inner['effectiveGasPrice'] ?? null)
                    ? $inner['effectiveGasPrice']
                    : null,
            ],
        ];
    }
}
