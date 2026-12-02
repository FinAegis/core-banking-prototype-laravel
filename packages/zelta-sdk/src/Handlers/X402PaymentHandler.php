<?php

declare(strict_types=1);

namespace Zelta\Handlers;

use Psr\Http\Message\ResponseInterface;
use Zelta\Contracts\PolicyAwarePaymentHandlerInterface;
use Zelta\Contracts\SignerInterface;
use Zelta\DataObjects\PaymentPolicy;
use Zelta\Exceptions\PaymentPolicyViolationException;

/**
 * Handles x402 Payment Required responses.
 *
 * Parses the PAYMENT-REQUIRED header, selects the best payment option,
 * signs a transfer authorization, and returns a PAYMENT-SIGNATURE header.
 */
class X402PaymentHandler implements PolicyAwarePaymentHandlerInterface
{
    /** @var list<string> */
    private array $preferredNetworks;

    private ?PaymentPolicy $policy = null;

    /**
     * @param list<string> $preferredNetworks CAIP-2 network preference order
     */
    public function __construct(
        private readonly SignerInterface $signer,
        array $preferredNetworks = ['eip155:8453', 'solana:mainnet', 'eip155:1'],
    ) {
        $this->preferredNetworks = $preferredNetworks;
    }

    public function withPolicy(PaymentPolicy $policy): static
    {
        $copy = clone $this;
        $copy->policy = $policy;

        return $copy;
    }

    public function canHandle(ResponseInterface $response): bool
    {
        if ($response->getStatusCode() !== 402) {
            return false;
        }

        return $response->hasHeader('X-Payment-Protocol')
            && strtolower($response->getHeaderLine('X-Payment-Protocol')) === 'x402';
    }

    public function handlePaymentRequired(ResponseInterface $response, string $url): array
    {
        $encoded = $response->getHeaderLine('PAYMENT-REQUIRED');
        if ($encoded === '') {
            return [];
        }

        $decoded = json_decode(base64_decode($encoded, true) ?: '', true);
        if (! is_array($decoded)) {
            return [];
        }

        $accepts = is_array($decoded['accepts'] ?? null) ? $decoded['accepts'] : [];
        $selected = $this->selectOption($accepts, $url, $decoded);
        if ($selected === null) {
            return [];
        }

        $signed = $this->signer->sign(
            network: $selected['network'] ?? '',
            to: $selected['payTo'] ?? '',
            amount: (string) ($selected['amount'] ?? '0'),
            asset: $selected['asset'] ?? '',
            timeout: $this->policy?->validitySeconds((int) ($selected['maxTimeoutSeconds'] ?? 60)) ?? (int) ($selected['maxTimeoutSeconds'] ?? 60),
            extra: $selected['extra'] ?? [],
        );

        $payload = [
            'x402Version' => $decoded['x402Version'] ?? 2,
            'resource'    => $decoded['resource'] ?? ['url' => $url],
            'accepted'    => $selected,
            'payload'     => $signed,
        ];

        return [
            'PAYMENT-SIGNATURE' => base64_encode((string) json_encode($payload)),
        ];
    }

    /**
     * Select the best payment option: preferred networks first, then any EVM
     * or Solana option. With a policy, the best option that fits it; when
     * none fits, the refusal names the option that would have been paid.
     *
     * @param array<int|string, mixed> $accepts
     * @param array<string, mixed> $requirements
     * @return array<string, mixed>|null
     *
     * @throws PaymentPolicyViolationException
     */
    private function selectOption(array $accepts, string $url, array $requirements): ?array
    {
        $candidates = $this->rankOptions($accepts);
        if ($candidates === [] || $this->policy === null) {
            return $candidates[0] ?? null;
        }

        $firstReason = null;
        foreach ($candidates as $option) {
            $reason = $this->policy->violation(
                PaymentPolicy::X402,
                (string) ($option['amount'] ?? ''),
                (string) ($option['network'] ?? ''),
                (string) ($option['payTo'] ?? ''),
                (string) ($option['asset'] ?? ''),
            );
            if ($reason === null) {
                return $option;
            }
            $firstReason ??= $reason;
        }

        $best = $candidates[0];
        throw new PaymentPolicyViolationException(
            url: $url,
            reason: (string) $firstReason,
            amount: (string) ($best['amount'] ?? ''),
            network: (string) ($best['network'] ?? ''),
            payTo: (string) ($best['payTo'] ?? ''),
            requirements: $requirements,
            asset: (string) ($best['asset'] ?? ''),
        );
    }

    /**
     * @param array<int|string, mixed> $accepts
     * @return list<array<string, mixed>>
     */
    private function rankOptions(array $accepts): array
    {
        $options = array_values(array_filter($accepts, 'is_array'));
        $ranked = [];

        foreach ($this->preferredNetworks as $network) {
            foreach ($options as $option) {
                if (($option['network'] ?? '') === $network) {
                    $ranked[] = $option;
                }
            }
        }

        foreach ($options as $option) {
            $net = (string) ($option['network'] ?? '');
            if ((str_starts_with($net, 'eip155:') || str_starts_with($net, 'solana:')) && ! in_array($option, $ranked, true)) {
                $ranked[] = $option;
            }
        }

        return $ranked;
    }
}
