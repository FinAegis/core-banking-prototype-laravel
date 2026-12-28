<?php

declare(strict_types=1);

namespace App\Domain\CrossChain\Services\Adapters;

use App\Domain\CrossChain\Enums\BridgeStatus;
use App\Domain\CrossChain\Exceptions\BridgeOutcomeUnknownException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

trait StartsTransferAtRelayer
{
    /**
     * Only a clear refusal counts as failed. A lost answer, a server error and
     * an answer without an identifier leave the outcome open. The address of
     * the service can hold a key, so it never gets into a message.
     *
     * @param  array<string, mixed>  $transfer
     * @param  list<string>  $idFields
     * @return array{transaction_id: string, status: BridgeStatus, source_tx_hash: ?string}
     *
     * @throws BridgeOutcomeUnknownException
     */
    private function startAtRelayer(string $service, string $url, array $transfer, array $idFields, string $hashField): array
    {
        try {
            $response = Http::timeout(30)->asJson()->post($url, $transfer);
        } catch (HttpClientException) {
            Log::error("{$service}: No answer to a transfer request");

            throw BridgeOutcomeUnknownException::for($service);
        }

        if ($response->clientError()) {
            Log::error("{$service}: Transfer refused", ['status' => $response->status()]);

            return [
                'transaction_id' => Str::slug($service) . '-refused-' . Str::uuid()->toString(),
                'status'         => BridgeStatus::FAILED,
                'source_tx_hash' => null,
            ];
        }

        $ids = $response->successful()
            ? array_filter(array_map(fn (string $field): mixed => $response->json($field), $idFields), fn (mixed $id): bool => is_scalar($id) && (string) $id !== '')
            : [];

        if ($ids === []) {
            Log::error("{$service}: Unclear answer to a transfer request", ['status' => $response->status()]);

            throw BridgeOutcomeUnknownException::for($service);
        }

        $hash = $response->json($hashField);

        return [
            'transaction_id' => (string) reset($ids),
            'status'         => BridgeStatus::INITIATED,
            'source_tx_hash' => is_string($hash) && $hash !== '' ? $hash : null,
        ];
    }
}
