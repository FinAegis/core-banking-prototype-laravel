<?php

declare(strict_types=1);

use App\Domain\CrossChain\Models\BridgeTransaction;
use App\Models\User;

uses(Tests\TestCase::class);
uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

describe('GraphQL CrossChain API', function () {
    it('returns unauthorized without authentication', function () {
        $response = $this->postJson('/graphql', [
            'query' => '{ bridgeTransaction(id: "test") { id status } }',
        ]);

        $response->assertOk();
        expect($response->json())->toHaveKey('errors');
    });

    it('queries bridge transaction by id with authentication', function () {
        $user = User::factory()->create();
        $tx = BridgeTransaction::create([
            'user_id'           => $user->id,
            'source_chain'      => 'ethereum',
            'dest_chain'        => 'polygon',
            'token'             => 'USDC',
            'amount'            => '1000.000000000000000000',
            'provider'          => 'wormhole',
            'status'            => 'initiated',
            'sender_address'    => '0xaabbccddee1234567890abcdef1234567890abcd',
            'recipient_address' => '0x1234567890abcdef1234567890abcdef12345678',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/graphql', [
                'query' => '
                    query ($id: ID!) {
                        bridgeTransaction(id: $id) {
                            id
                            source_chain
                            dest_chain
                            token
                            status
                        }
                    }
                ',
                'variables' => ['id' => $tx->id],
            ]);

        $response->assertOk()
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.bridgeTransaction.source_chain', 'ethereum')
            ->assertJsonPath('data.bridgeTransaction.dest_chain', 'polygon')
            ->assertJsonPath('data.bridgeTransaction.token', 'USDC')
            ->assertJsonPath('data.bridgeTransaction.status', 'initiated');
    });

    it('paginates bridge transactions', function () {
        $user = User::factory()->create();
        for ($i = 0; $i < 3; $i++) {
            BridgeTransaction::create([
                'user_id'           => $user->id,
                'source_chain'      => 'ethereum',
                'dest_chain'        => 'polygon',
                'token'             => 'ETH',
                'amount'            => (string) (1 + $i),
                'provider'          => 'wormhole',
                'status'            => 'initiated',
                'sender_address'    => '0xaabbccddee1234567890abcdef1234567890abcd',
                'recipient_address' => '0xabcdef',
            ]);
        }

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/graphql', [
                'query' => '
                    {
                        bridgeTransactions(first: 10, page: 1) {
                            data {
                                id
                                source_chain
                                dest_chain
                                status
                            }
                            paginatorInfo {
                                total
                            }
                        }
                    }
                ',
            ]);

        $response->assertOk()
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.bridgeTransactions.paginatorInfo.total', 3)
            ->assertJsonPath('data.bridgeTransactions.data.0.status', 'initiated');
    });

    it('initiates bridge transfer via mutation', function () {
        $user = User::factory()->create();
        $sender = '0x1111111111111111111111111111111111111111';
        App\Domain\Account\Models\BlockchainAddress::create([
            'public_key' => 'test',
            'user_uuid'  => $user->uuid,
            'chain'      => 'ethereum',
            'address'    => $sender,
            'is_active'  => true,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/graphql', bridgeTransferMutation($sender))
            ->assertOk()
            ->assertJsonMissingPath('errors')
            ->assertJsonPath('data.initiateBridgeTransfer.token', 'USDC')
            ->assertJsonPath('data.initiateBridgeTransfer.status', 'initiated');

        $this->assertDatabaseHas('bridge_transactions', ['user_id' => $user->id, 'sender_address' => $sender]);
    });

    it('records nothing when the bridge refuses the transfer', function () {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/graphql', bridgeTransferMutation('0x2222222222222222222222222222222222222222'))
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('errors.0.message', 'The bridge transfer was not started: Sender address is not registered to this user');

        $this->assertDatabaseMissing('bridge_transactions', ['user_id' => $user->id]);
    });
});

/** @return array<string, mixed> */
function bridgeTransferMutation(string $sender): array
{
    return [
        'query' => '
            mutation ($input: InitiateBridgeTransferInput!) {
                initiateBridgeTransfer(input: $input) {
                    id
                    source_chain
                    dest_chain
                    token
                    status
                }
            }
        ',
        'variables' => [
            'input' => [
                'source_chain'      => 'ethereum',
                'dest_chain'        => 'arbitrum',
                'token'             => 'USDC',
                'amount'            => 5000.0,
                'sender_address'    => $sender,
                'recipient_address' => '0xabcdef1234567890abcdef1234567890abcdef12',
            ],
        ],
    ];
}
