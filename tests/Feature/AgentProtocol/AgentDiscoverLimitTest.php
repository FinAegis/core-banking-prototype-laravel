<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;

beforeEach(function (): void {
    config(['cache.default' => 'array']);
    Cache::flush();
});

// A query-string limit arrives as text. It used to reach discoverAgents(int $limit)
// unchanged and answered with a server error.
it('accepts a limit given in the query string', function (): void {
    $this->getJson('/api/agent-protocol/agents/discover?limit=5')
        ->assertOk();
});

it('refuses a limit that is not a whole number', function (): void {
    $this->getJson('/api/agent-protocol/agents/discover?limit=abc')
        ->assertStatus(422);
});

it('accepts a leaderboard limit given in the query string', function (): void {
    $this->getJson('/api/agent-protocol/reputation/leaderboard?limit=5')
        ->assertOk();
});
