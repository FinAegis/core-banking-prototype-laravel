<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Privacy;

use App\Domain\Privacy\Models\PrivacyTransaction;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class PrivacyShieldedEndpointsTest extends TestCase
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

    public function test_get_shielded_balances_requires_auth(): void
    {
        $response = $this->getJson('/api/v1/privacy/balances');

        $response->assertUnauthorized();
    }

    public function test_get_shielded_balances_returns_per_token_balances(): void
    {
        $response = $this->withToken($this->token)
            ->getJson('/api/v1/privacy/balances');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'data' => [
                    '*' => ['token', 'balance', 'network'],
                ],
            ]);
    }

    public function test_get_total_shielded_balance_requires_auth(): void
    {
        $response = $this->getJson('/api/v1/privacy/total-balance');

        $response->assertUnauthorized();
    }

    public function test_get_total_shielded_balance_returns_aggregate(): void
    {
        $response = $this->withToken($this->token)
            ->getJson('/api/v1/privacy/total-balance');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'data' => ['total_balance', 'currency'],
            ]);
    }

    public function test_get_privacy_transactions_requires_auth(): void
    {
        $response = $this->getJson('/api/v1/privacy/transactions');

        $response->assertUnauthorized();
    }

    public function test_get_privacy_transactions_returns_list(): void
    {
        $response = $this->withToken($this->token)
            ->getJson('/api/v1/privacy/transactions');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['success', 'data']);
    }

    public function test_privacy_transactions_lists_only_the_users_own_rows(): void
    {
        $other = User::factory()->create();

        PrivacyTransaction::create([
            'user_id'    => $this->user->id,
            'operation'  => 'shield',
            'token'      => 'USDC',
            'amount'     => '10.00',
            'network'    => 'polygon',
            'to_address' => '0x' . str_repeat('ab', 20),
            'calldata'   => '0x',
            'status'     => PrivacyTransaction::STATUS_SUBMITTED,
        ]);
        PrivacyTransaction::create([
            'user_id'    => $other->id,
            'operation'  => 'shield',
            'token'      => 'USDC',
            'amount'     => '20.00',
            'network'    => 'polygon',
            'to_address' => '0x' . str_repeat('ab', 20),
            'calldata'   => '0x',
            'status'     => PrivacyTransaction::STATUS_SUBMITTED,
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/api/v1/privacy/transactions');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.amount', '10.00');
    }
}
