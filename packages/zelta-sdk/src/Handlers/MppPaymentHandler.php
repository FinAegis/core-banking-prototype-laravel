<?php

declare(strict_types=1);

namespace Zelta\Handlers;

use Psr\Http\Message\ResponseInterface;
use Zelta\Contracts\PolicyAwarePaymentHandlerInterface;
use Zelta\DataObjects\PaymentPolicy;
use Zelta\Exceptions\PaymentPolicyViolationException;

/**
 * Handles MPP (Machine Payments Protocol) 402 responses.
 *
 * Parses the WWW-Authenticate: Payment challenge header,
 * selects a rail, and returns an Authorization: Payment credential.
 */
class MppPaymentHandler implements PolicyAwarePaymentHandlerInterface
{
    /** @var list<string> */
    private array $preferredRails;

    private ?PaymentPolicy $policy = null;

    /**
     * @param list<string> $preferredRails Rail preference order
     */
    public function __construct(
        array $preferredRails = ['stripe', 'x402', 'tempo', 'lightning'],
    ) {
        $this->preferredRails = $preferredRails;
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

        $authenticate = $response->getHeaderLine('WWW-Authenticate');

        return str_starts_with($authenticate, 'Payment ');
    }

    public function handlePaymentRequired(ResponseInterface $response, string $url): array
    {
        $authenticate = $response->getHeaderLine('WWW-Authenticate');
        $encoded = substr($authenticate, strlen('Payment '));

        $decoded = json_decode(
            base64_decode(strtr($encoded, '-_', '+/'), true) ?: '',
            true,
        );

        if (! is_array($decoded)) {
            return [];
        }

        $availableRails = is_array($decoded['available_rails'] ?? null) ? array_values(array_filter($decoded['available_rails'], 'is_string')) : [];
        $selectedRail = $this->selectRail($availableRails);

        if ($selectedRail === null) {
            return [];
        }

        if ($this->policy !== null) {
            $selectedRail = $this->railWithinPolicy($availableRails, $selectedRail, $decoded, $url);
        }

        // Build a minimal credential — in production this would be signed
        $credential = [
            'challenge_id' => $decoded['id'] ?? '',
            'rail'         => $selectedRail,
            'proof'        => 'sdk-placeholder',
        ];

        $credentialEncoded = rtrim(strtr(
            base64_encode((string) json_encode($credential)),
            '+/',
            '-_',
        ), '=');

        return [
            'Authorization' => "Payment {$credentialEncoded}",
        ];
    }

    /**
     * @param list<string> $availableRails
     */
    private function selectRail(array $availableRails): ?string
    {
        foreach ($this->preferredRails as $rail) {
            if (in_array($rail, $availableRails, true)) {
                return $rail;
            }
        }

        return $availableRails[0] ?? null;
    }

    /**
     * The preferred rail that fits the policy, or a refusal that names the
     * rail that would have been used.
     *
     * @param list<string> $availableRails
     * @param array<string, mixed> $challenge
     *
     * @throws PaymentPolicyViolationException
     */
    private function railWithinPolicy(array $availableRails, string $preferred, array $challenge, string $url): string
    {
        $amount = is_int($challenge['amount_cents'] ?? null) ? (string) $challenge['amount_cents'] : '';
        $realm = (string) ($challenge['realm'] ?? '');
        $currency = (string) ($challenge['currency'] ?? '');
        $ordered = array_values(array_unique(array_merge([$preferred], $availableRails)));

        $firstReason = null;
        foreach ($ordered as $rail) {
            $reason = $this->policy?->violation(PaymentPolicy::MPP, $amount, $rail, $realm, $currency);
            if ($reason === null) {
                return $rail;
            }
            $firstReason ??= $reason;
        }

        throw new PaymentPolicyViolationException(
            url: $url,
            reason: (string) $firstReason,
            amount: $amount,
            network: $preferred,
            payTo: $realm,
            requirements: $challenge,
            asset: $currency,
        );
    }
}
