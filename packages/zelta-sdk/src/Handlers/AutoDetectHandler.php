<?php

declare(strict_types=1);

namespace Zelta\Handlers;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Zelta\Contracts\PaymentHandlerInterface;
use Zelta\Contracts\PolicyAwarePaymentHandlerInterface;
use Zelta\DataObjects\PaymentPolicy;

/**
 * Auto-detects the payment protocol from the 402 response headers
 * and delegates to the appropriate handler.
 */
class AutoDetectHandler implements PolicyAwarePaymentHandlerInterface
{
    /** @var list<PaymentHandlerInterface> */
    private array $handlers;

    public function __construct(PaymentHandlerInterface ...$handlers)
    {
        $this->handlers = array_values($handlers);
    }

    public function withPolicy(PaymentPolicy $policy): static
    {
        $copy = clone $this;
        $copy->handlers = array_map(static function (PaymentHandlerInterface $handler) use ($policy): PaymentHandlerInterface {
            if (! $handler instanceof PolicyAwarePaymentHandlerInterface) {
                throw new InvalidArgumentException($handler::class . ' cannot enforce a payment policy, so it cannot pay automatically.');
            }

            return $handler->withPolicy($policy);
        }, $this->handlers);

        return $copy;
    }

    public function canHandle(ResponseInterface $response): bool
    {
        foreach ($this->handlers as $handler) {
            if ($handler->canHandle($response)) {
                return true;
            }
        }

        return false;
    }

    public function handlePaymentRequired(ResponseInterface $response, string $url): array
    {
        foreach ($this->handlers as $handler) {
            if ($handler->canHandle($response)) {
                return $handler->handlePaymentRequired($response, $url);
            }
        }

        return [];
    }
}
