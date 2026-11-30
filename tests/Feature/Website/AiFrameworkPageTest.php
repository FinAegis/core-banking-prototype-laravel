<?php

declare(strict_types=1);

use function Pest\Laravel\get;

describe('AI Framework Feature Page', function (): void {
    it('renders the AI framework page', function (): void {
        $response = get('/features/ai-framework');

        $response->assertOk();
        $response->assertSee('AI Framework');
    });

    it('displays MCP tool count', function (): void {
        $response = get('/features/ai-framework');

        // Derive the count from config so the page is forced to stay in sync
        // with the real catalog (CLAUDE.md: stale tool counts in public views).
        $response->assertOk();
        $response->assertSee(count((array) config('mcp.tools')) . ' MCP Tools');
    });

    it('displays all six agents', function (): void {
        $response = get('/features/ai-framework');

        $response->assertOk();
        $response->assertSee('General Agent');
        $response->assertSee('Compliance Agent');
        $response->assertSee('Financial Agent');
        $response->assertSee('Trading Agent');
        $response->assertSee('Transfer Agent');
        $response->assertSee('Orchestrator');
    });

    it('displays ML detection models', function (): void {
        $response = get('/features/ai-framework');

        $response->assertOk();
        $response->assertSee('Five detection models run together.');
        $response->assertSee('One counts how often payments happen.');
        $response->assertSee('One spots travel that is physically impossible.');
        $response->assertSee('The last one combines their scores into one result.');
    });

    it('links to agent protocol page', function (): void {
        $response = get('/features/ai-framework');

        $response->assertOk();
        $response->assertSee('agent-protocol');
    });

    it('includes SEO meta tags', function (): void {
        $response = get('/features/ai-framework');

        $response->assertOk();
        $response->assertSee('Multi-Agent Intelligence', false);
    });
});
