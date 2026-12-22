<?php

declare(strict_types=1);

namespace Tests\MultiConnection\MachinePay;

use App\Domain\MachinePay\Contracts\PaymentRailInterface;
use App\Domain\MachinePay\DataObjects\MppChallenge;
use App\Domain\MachinePay\DataObjects\MppCredential;
use App\Domain\MachinePay\DataObjects\MppReceipt;
use App\Domain\MachinePay\Exceptions\MppSettlementException;
use App\Domain\MachinePay\Models\MppPayment;
use App\Domain\MachinePay\Services\MppRailResolverService;
use App\Domain\MachinePay\Services\MppSettlementService;
use App\Domain\MachinePay\Services\MppVerificationService;
use App\Domain\VirtualsAgent\DataObjects\AgentOnboardingRequest;
use App\Domain\VirtualsAgent\Models\VirtualsAgentProfile;
use App\Domain\VirtualsAgent\Services\AgentOnboardingService;
use App\Models\User;
use Illuminate\Database\QueryException;
use Mockery;
use PDOException;
use RuntimeException;
use Tests\MultiConnection\MultiConnectionTestCase;

/** The error of MySQL and MariaDB when two requests hold the same gap and both insert into it. */
function deadlockError(): QueryException
{
    return new QueryException('mysql', 'insert', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
}

// MySQL and MariaDB make the second request wait here, PostgreSQL refuses it
// by the unique key.
it('answers a repeated settlement with the first receipt', function (): void {
    /** @var MultiConnectionTestCase $this */
    $challenge = new MppChallenge(
        id: 'ch_mc',
        realm: 'test',
        intent: 'charge',
        resourceId: '/api/paid',
        amountCents: 500,
        currency: 'USD',
        availableRails: ['stripe'],
        nonce: 'nonce',
        expiresAt: gmdate('c', time() + 300),
    );
    $credential = new MppCredential(challengeId: 'ch_mc', rail: 'stripe', proofOfPayment: ['id' => 'pi_1'], payerIdentifier: 'payer', timestamp: gmdate('c'));
    $rail = Mockery::mock(PaymentRailInterface::class);
    $rail->shouldReceive('processPayment')->once()->andReturn(new MppReceipt(
        receiptId: 'rcpt_1',
        challengeId: 'ch_mc',
        rail: 'stripe',
        settlementReference: 'settled-once',
        settledAt: gmdate('c'),
        amountCents: 500,
        currency: 'USD',
    ));
    $rails = Mockery::mock(MppRailResolverService::class);
    $rails->shouldReceive('resolve')->andReturn($rail);
    $verification = Mockery::mock(MppVerificationService::class);
    $verification->shouldReceive('verify')->andReturn(['valid' => true, 'reason' => null]);
    $settle = fn (): MppReceipt => (new MppSettlementService($verification, $rails))->settle($credential, $challenge);
    $armed = true;
    MppPayment::creating(function () use (&$armed, $settle): void {
        if ($armed) {
            $armed = false;
            $this->competeWith($settle);
        }
    });

    $first = $settle();
    $second = $settle();

    expect($first->settlementReference)->toBe('settled-once')
        ->and($second->settlementReference)->toBe('settled-once')
        ->and(MppPayment::query()->pluck('status')->all())->toBe(['settled']);
});

it('says that the agent is registered when it signs up twice at once', function (): void {
    /** @var MultiConnectionTestCase $this */
    $signUp = fn (): VirtualsAgentProfile => app(AgentOnboardingService::class)->onboardAgent(new AgentOnboardingRequest(
        virtualsAgentId: 'agent-mc',
        employerUserId: User::query()->firstOrFail()->id,
        agentName: 'Agent',
    ));
    User::factory()->createOne();
    $armed = true;
    VirtualsAgentProfile::creating(function () use (&$armed, $signUp): void {
        if ($armed) {
            $armed = false;
            $this->competeWith($signUp);
        }
    });

    $answers = [];
    foreach ([1, 2] as $try) {
        try {
            $signUp();
            $answers[] = 'registered';
        } catch (RuntimeException $e) {
            $answers[] = $e->getMessage();
        }
    }

    expect($answers[1])->toBe('Virtuals agent [agent-mc] is already registered.')
        ->and($answers[0])->toBeIn(['registered', 'Virtuals agent [agent-mc] is already registered.'])
        ->and(VirtualsAgentProfile::query()->count())->toBe(1);
});

it('says that the payment is being settled when the database ends a deadlock', function (): void {
    $challenge = new MppChallenge(
        id: 'ch_dl',
        realm: 'test',
        intent: 'charge',
        resourceId: '/api/paid',
        amountCents: 500,
        currency: 'USD',
        availableRails: ['stripe'],
        nonce: 'nonce',
        expiresAt: gmdate('c', time() + 300),
    );
    $credential = new MppCredential(challengeId: 'ch_dl', rail: 'stripe', proofOfPayment: ['id' => 'pi_2'], payerIdentifier: 'payer', timestamp: gmdate('c'));
    $rail = Mockery::mock(PaymentRailInterface::class);
    $rail->shouldNotReceive('processPayment');
    $rails = Mockery::mock(MppRailResolverService::class);
    $rails->shouldReceive('resolve')->andReturn($rail);
    $verification = Mockery::mock(MppVerificationService::class);
    $verification->shouldReceive('verify')->andReturn(['valid' => true, 'reason' => null]);
    MppPayment::creating(fn () => throw deadlockError());

    expect(fn () => (new MppSettlementService($verification, $rails))->settle($credential, $challenge))
        ->toThrow(MppSettlementException::class, 'already being settled');
});

it('signs the agent up again when the database ends a deadlock', function (): void {
    $owner = User::factory()->createOne();
    $failures = 1;
    VirtualsAgentProfile::creating(function () use (&$failures): void {
        if ($failures-- > 0) {
            throw deadlockError();
        }
    });

    $profile = app(AgentOnboardingService::class)->onboardAgent(new AgentOnboardingRequest(
        virtualsAgentId: 'agent-dl',
        employerUserId: $owner->id,
        agentName: 'Agent',
    ));

    expect($profile->virtuals_agent_id)->toBe('agent-dl')
        ->and(VirtualsAgentProfile::query()->count())->toBe(1);
});
