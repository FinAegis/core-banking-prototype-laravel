<?php

declare(strict_types=1);

use App\Domain\MachinePay\Contracts\PaymentRailInterface;
use App\Domain\MachinePay\DataObjects\MppChallenge;
use App\Domain\MachinePay\DataObjects\MppCredential;
use App\Domain\MachinePay\DataObjects\MppReceipt;
use App\Domain\MachinePay\Enums\MppSettlementStatus;
use App\Domain\MachinePay\Enums\PaymentRail;
use App\Domain\MachinePay\Exceptions\MppSettlementException;
use App\Domain\MachinePay\Models\MppPayment;
use App\Domain\MachinePay\Services\MppRailResolverService;
use App\Domain\MachinePay\Services\MppSettlementService;
use App\Domain\MachinePay\Services\MppVerificationService;
use App\Domain\MachinePay\Services\Rails\X402RailAdapter;
use App\Domain\X402\Contracts\FacilitatorClientInterface;
use App\Domain\X402\DataObjects\PaymentPayload;
use App\Domain\X402\DataObjects\PaymentRequirements;
use App\Domain\X402\DataObjects\SettleResponse;
use App\Domain\X402\DataObjects\VerifyResponse;
use Mockery\MockInterface;

const MPP_SERVER_PAY_TO = '0x1111111111111111111111111111111111111111';
const MPP_ATTACKER_PAY_TO = '0x9999999999999999999999999999999999999999';

function mppChallenge(int $amountCents = 500): MppChallenge
{
    return new MppChallenge(
        id: 'ch_' . bin2hex(random_bytes(6)),
        realm: 'test',
        intent: 'charge',
        resourceId: '/api/paid',
        amountCents: $amountCents,
        currency: 'USD',
        availableRails: ['x402'],
        nonce: bin2hex(random_bytes(8)),
        expiresAt: gmdate('c', time() + 300),
    );
}

/**
 * A credential that names its own requirements: a 1-unit payment to the attacker.
 */
function mppX402Credential(MppChallenge $challenge): MppCredential
{
    $attackerRequirements = [
        'scheme'            => 'exact',
        'network'           => 'eip155:84532',
        'asset'             => '0x036CbD53842c5426634e7929541eC2318f3dCF7e',
        'amount'            => '1',
        'payTo'             => MPP_ATTACKER_PAY_TO,
        'maxTimeoutSeconds' => 60,
    ];

    return new MppCredential(
        challengeId: $challenge->id,
        rail: PaymentRail::X402_USDC->value,
        proofOfPayment: [
            'x402_payload' => [
                'x402Version' => 2,
                'resource'    => ['url' => 'https://example.test/api/paid', 'description' => 'paid', 'mimeType' => 'application/json'],
                'accepted'    => $attackerRequirements,
                'payload'     => ['signature' => '0xabc'],
            ],
            'x402_requirements' => $attackerRequirements,
        ],
        payerIdentifier: '0x2222222222222222222222222222222222222222',
        timestamp: gmdate('c'),
    );
}

beforeEach(function (): void {
    config([
        'x402.server.pay_to'           => MPP_SERVER_PAY_TO,
        'x402.server.default_network'  => 'eip155:8453',
        'x402.assets.eip155:8453.USDC' => '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913',
    ]);
});

it('never marks a payment settled when the rail answers with an error receipt', function (): void {
    $challenge = mppChallenge();
    $credential = mppX402Credential($challenge);

    /** @var PaymentRailInterface&MockInterface $rail */
    $rail = Mockery::mock(PaymentRailInterface::class);
    $rail->shouldReceive('processPayment')->once()->andReturn(new MppReceipt(
        receiptId: 'rcpt_x',
        challengeId: $challenge->id,
        rail: 'x402',
        settlementReference: '',
        settledAt: gmdate('c'),
        amountCents: 500,
        currency: 'USD',
        status: 'error',
    ));

    /** @var MppVerificationService&MockInterface $verification */
    $verification = Mockery::mock(MppVerificationService::class);
    $verification->shouldReceive('verify')->andReturn(['valid' => true, 'reason' => null]);
    /** @var MppRailResolverService&MockInterface $resolver */
    $resolver = Mockery::mock(MppRailResolverService::class);
    $resolver->shouldReceive('resolve')->andReturn($rail);

    expect(fn () => (new MppSettlementService($verification, $resolver))->settle($credential, $challenge))
        ->toThrow(MppSettlementException::class);

    expect(MppPayment::where('challenge_id', $challenge->id)
        ->where('status', MppSettlementStatus::SETTLED->value)->exists())->toBeFalse();
});

it('settles an x402 rail payment against the server price and address, never the ones the client sent', function (): void {
    $challenge = mppChallenge(500);
    $seen = [];

    /** @var FacilitatorClientInterface&MockInterface $facilitator */
    $facilitator = Mockery::mock(FacilitatorClientInterface::class);
    $facilitator->shouldReceive('verify')->andReturnUsing(function (PaymentPayload $p, PaymentRequirements $r) use (&$seen): VerifyResponse {
        $seen[] = $r;

        return new VerifyResponse(isValid: true);
    });
    $facilitator->shouldReceive('settle')->andReturnUsing(function (PaymentPayload $p, PaymentRequirements $r) use (&$seen): SettleResponse {
        $seen[] = $r;

        return new SettleResponse(success: true, transaction: '0xfeed', network: $r->network);
    });

    $receipt = (new X402RailAdapter($facilitator))->processPayment(mppX402Credential($challenge), [
        'amount_cents' => $challenge->amountCents,
        'currency'     => $challenge->currency,
        'challenge_id' => $challenge->id,
    ]);

    expect($seen)->not->toBeEmpty();
    foreach ($seen as $requirements) {
        expect($requirements->payTo)->toBe(MPP_SERVER_PAY_TO)
            ->and($requirements->amount)->toBe('5000000')
            ->and($requirements->network)->toBe('eip155:8453');
    }
    expect($receipt->settlementReference)->toBe('0xfeed');
});

it('refuses an x402 rail payment when no server address is configured', function (): void {
    config(['x402.server.pay_to' => '']);
    $challenge = mppChallenge(500);

    /** @var FacilitatorClientInterface&MockInterface $facilitator */
    $facilitator = Mockery::mock(FacilitatorClientInterface::class);
    $facilitator->shouldNotReceive('verify');
    $facilitator->shouldNotReceive('settle');

    expect(fn () => (new X402RailAdapter($facilitator))->processPayment(mppX402Credential($challenge), [
        'amount_cents' => 500,
        'currency'     => 'USD',
    ]))->toThrow(MppSettlementException::class);
});
