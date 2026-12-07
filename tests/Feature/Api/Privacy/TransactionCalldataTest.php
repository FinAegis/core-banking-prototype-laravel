<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Privacy;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class TransactionCalldataTest extends TestCase
{
    protected User $user;

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->user = User::factory()->create();
        $this->token = $this->user->createToken('test-token', ['read', 'write', 'delete'])->plainTextToken;
    }

    public function test_transaction_calldata_requires_auth(): void
    {
        $response = $this->getJson('/api/v1/privacy/transaction-calldata/0xabc123');

        $response->assertUnauthorized();
    }

    public function test_transaction_calldata_returns_data_in_demo_mode(): void
    {
        $response = $this->withToken($this->token)
            ->getJson('/api/v1/privacy/transaction-calldata/0xabc123');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'id',
                    'tx_hash',
                    'operation',
                    'token',
                    'amount',
                    'network',
                    'to_address',
                    'calldata',
                    'value',
                    'gas_estimate',
                    'status',
                    'recipient',
                    'created_at',
                ],
            ]);
    }

    public function test_transaction_calldata_route_exists(): void
    {
        $response = $this->withToken($this->token)
            ->getJson('/api/v1/privacy/transaction-calldata/0x1234567890abcdef');

        $this->assertNotEquals(404, $response->status());
        $response->assertOk();
    }

    public function test_update_transaction_hash_requires_auth(): void
    {
        $response = $this->putJson('/api/v1/privacy/transactions/some-uuid/tx-hash', [
            'tx_hash' => '0x' . str_repeat('11', 32),
        ]);

        $response->assertUnauthorized();
    }

    public function test_update_transaction_hash_in_demo_mode(): void
    {
        $response = $this->withToken($this->token)
            ->putJson('/api/v1/privacy/transactions/some-uuid/tx-hash', [
                'tx_hash' => '0x' . str_repeat('11', 32),
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Transaction hash updated.');
    }

    public function test_update_transaction_hash_validates_input(): void
    {
        $response = $this->withToken($this->token)
            ->putJson('/api/v1/privacy/transactions/some-uuid/tx-hash', []);

        $response->assertUnprocessable();
    }
}
