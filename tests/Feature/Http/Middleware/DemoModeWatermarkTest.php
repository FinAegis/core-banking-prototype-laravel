<?php

declare(strict_types=1);

use App\Http\Middleware\DemoMode;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/*
 * The watermark follows demo.ui.show_watermark (DEMO_SHOW_WATERMARK). The
 * middleware used to read demo.indicators.watermark, a key that does not
 * exist, so the watermark never showed.
 */

function demoModePage(): SymfonyResponse
{
    $request = Request::create('/dashboard', 'GET');

    return app(DemoMode::class)->handle(
        $request,
        fn () => new Response('<html><head><title>Page</title></head><body>Hi</body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8'])
    );
}

it('adds the watermark when show_watermark is on', function (): void {
    config(['demo.mode' => true, 'demo.ui.show_watermark' => true]);

    $html = (string) demoModePage()->getContent();

    expect($html)->toContain('body::before')
        // No corner badge: it covered the site menu buttons, and the demo bar already says it.
        ->and($html)->not->toContain('demo-indicator')
        ->and($html)->not->toContain('<div');
});

it('leaves the page alone when show_watermark is off', function (): void {
    config(['demo.mode' => true, 'demo.ui.show_watermark' => false]);

    $response = demoModePage();

    expect($response->getContent())->not->toContain('body::before')
        ->and($response->headers->get('X-Demo-Mode'))->toBe('true');
});
