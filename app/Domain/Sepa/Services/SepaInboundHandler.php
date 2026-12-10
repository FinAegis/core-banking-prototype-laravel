<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Services;

use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\ValueObjects\Pacs002;
use App\Domain\Sepa\Contracts\InboundMessageSink;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Takes the messages the payment system sends us: status reports (pacs.002)
 * for the transfers we sent.
 */
final class SepaInboundHandler implements InboundMessageSink
{
    public function __construct(
        private readonly MessageParser $parser,
        private readonly SepaPaymentService $payments,
    ) {
    }

    public function handle(string $xml): void
    {
        try {
            $message = $this->parser->parseXml($xml);
        } catch (Throwable $e) {
            Log::warning('SEPA: an incoming message could not be read.', ['error' => $e->getMessage()]);

            return;
        }

        if ($message instanceof Pacs002) {
            foreach ($message->transactionStatuses as $status) {
                $this->payments->applyStatus(
                    $message->originalMessageId,
                    (string) $status['original_end_to_end_id'],
                    (string) $status['status'],
                    isset($status['reason_code']) ? (string) $status['reason_code'] : null,
                );
            }
        }
    }
}
