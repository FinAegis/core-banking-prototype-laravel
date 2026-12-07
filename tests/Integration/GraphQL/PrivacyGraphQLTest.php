<?php

declare(strict_types=1);

use App\Models\User;

uses(Tests\TestCase::class);
uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

describe('GraphQL Privacy API', function () {
    it('returns unauthorized without authentication', function () {
        $response = $this->postJson('/graphql', [
            'query' => '{ merkleSupportedNetworks }',
        ]);

        $response->assertOk();
        expect($response->json())->toHaveKey('errors');
    });

    it('lists the supported Merkle networks with authentication', function () {
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/graphql', [
                'query' => '{ merkleSupportedNetworks }',
            ]);

        $response->assertOk();
        expect($response->json('data.merkleSupportedNetworks'))->toBeArray();
    });

    it('no longer exposes the removed delegated proof queries', function () {
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/graphql', [
                'query' => '{ delegatedProofJobs(first: 10, page: 1) { data { id } } }',
            ]);

        $response->assertOk();
        expect($response->json())->toHaveKey('errors');
    });
});
