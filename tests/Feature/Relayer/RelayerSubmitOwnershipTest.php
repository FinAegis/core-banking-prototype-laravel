<?php

declare(strict_types=1);

use App\Domain\Relayer\Contracts\BundlerInterface;
use App\Domain\Account\Models\BlockchainAddress;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;

const RELAYER_OWN_SENDER = '0x1111111111111111111111111111111111111111';
const RELAYER_OTHER_SENDER = '0x2222222222222222222222222222222222222222';

/**
 * @return array<string, mixed>
 */
function relayerSubmitBody(string $network, string $sender): array
{
    return [
        'network' => $network,
        'user_op' => [
            'sender'               => $sender,
            'nonce'                => '0x0',
            'initCode'             => '0x',
            'callData'             => '0x',
            'callGasLimit'         => '0x30D40',
            'verificationGasLimit' => '0x186A0',
            'preVerificationGas'   => '0xC350',
            'maxFeePerGas'         => '0x6FC23AC00',
            'maxPriorityFeePerGas' => '0x59682F00',
            'paymasterAndData'     => '0x',
        ],
        'signature' => '0xsig',
    ];
}

beforeEach(function (): void {
    config(['wallet.evm.enabled_networks' => ['polygon', 'base', 'arbitrum']]);

    $this->user = User::factory()->create();
    BlockchainAddress::create([
        'user_uuid'  => $this->user->uuid,
        'chain'      => 'polygon',
        'address'    => RELAYER_OWN_SENDER,
        'public_key' => RELAYER_OWN_SENDER,
        'is_active'  => true,
    ]);
    Sanctum::actingAs($this->user, ['read', 'write', 'delete']);

    /** @var BundlerInterface&MockInterface $bundler */
    $bundler = Mockery::mock(BundlerInterface::class);
    $this->bundler = $bundler;
    app()->instance(BundlerInterface::class, $bundler);
});

it('refuses to submit an operation for a smart account that is not the caller\'s', function (): void {
    $this->bundler->shouldNotReceive('submitUserOperation');

    $this->postJson('/api/v1/relayer/submit', relayerSubmitBody('polygon', RELAYER_OTHER_SENDER))
        ->assertStatus(403)
        ->assertJsonPath('success', false);
});

it('refuses to submit on a network that is switched off for sends', function (): void {
    $this->bundler->shouldNotReceive('submitUserOperation');

    $this->postJson('/api/v1/relayer/submit', relayerSubmitBody('ethereum', RELAYER_OWN_SENDER))
        ->assertStatus(422)
        ->assertJsonPath('success', false);
});

it('submits an operation from the caller\'s own address on an enabled network', function (): void {
    $this->bundler->shouldReceive('submitUserOperation')->once()->andReturn('0xhash');

    $this->postJson('/api/v1/relayer/submit', relayerSubmitBody('polygon', RELAYER_OWN_SENDER))
        ->assertStatus(201)
        ->assertJsonPath('data.user_op_hash', '0xhash');
});
