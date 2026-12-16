<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;

/*
 * The public pages of the demo site share one design. Each page opens with the
 * shared hero component, has exactly one h1, and shows its content without
 * waiting for a scroll script. The home page keeps its own hero and ends with
 * the shared call to action.
 */

dataset('public pages with the shared hero', [
    'a feature page'      => ['/features/x402-protocol'],
    'the features index'  => ['/features'],
    'the developer index' => ['/developers'],
    'the API reference'   => ['/developers/api-docs'],
    'the FAQ'             => ['/support/faq'],
    'the pricing page'    => ['/pricing'],
    'the about page'      => ['/about'],
    'the marketplace'     => ['/marketplace'],
]);

it('opens the page with the shared hero and one h1', function (string $path): void {
    $html = (string) $this->get($path)->assertOk()->getContent();

    expect($html)->toMatch('/<section[^>]*class="[^"]*\bsite-hero\b/')
        ->and($html)->toMatch('/<h1 class="site-h1(-compact)?">/')
        ->and(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->not->toMatch('/class="[^"]*\banimate-on-scroll\b/');
})->with('public pages with the shared hero');

it('ends the feature pages with the shared call to action', function (string $path): void {
    $html = (string) $this->get($path)->assertOk()->getContent();

    // The navigation has a btn-primary link of its own, so look inside the closing band only.
    expect(preg_match('/<section[^>]*class="[^"]*\bsite-cta\b[^"]*"[^>]*>(.*?)<\/section>/s', $html, $cta))->toBe(1)
        ->and($cta[1] ?? '')->toMatch('/<a [^>]*class="btn-primary\b/');
})->with([
    'the home page'  => ['/'],
    'a feature page' => ['/features/x402-protocol'],
    'governance'     => ['/features/governance'],
]);

it('marks every public page so the shared focus outline applies', function (): void {
    $html = (string) $this->get('/about')->assertOk()->getContent();

    expect($html)->toMatch('/<body class="site\b/');
});

it('renders an ampersand in the hero title once, escaped', function (): void {
    $html = Blade::render('<x-site.hero title="Banks & Fintechs"><p>A short lead.</p></x-site.hero>');

    expect($html)->toContain('<h1 class="site-h1">Banks &amp; Fintechs</h1>')
        ->and($html)->not->toContain('&amp;amp;')
        ->and($html)->toContain('<div class="site-hero-lead mt-6 max-w-2xl"><p>A short lead.</p></div>');
});

it('renders the compact hero with a side column', function (): void {
    $html = Blade::render(
        '<x-site.hero title="API Reference" variant="compact">'
        . '<p>Every endpoint with a sample request.</p>'
        . '<x-slot:aside><pre>curl /api/v1/status</pre></x-slot:aside>'
        . '</x-site.hero>'
    );

    expect($html)->toMatch('/<section class="site-hero site-hero-compact">/')
        ->and($html)->toContain('<h1 class="site-h1-compact">API Reference</h1>')
        ->and($html)->toContain('grid lg:grid-cols-12')
        ->and($html)->toContain('<div class="lg:col-span-5 min-w-0"><pre>curl /api/v1/status</pre></div>')
        ->and(substr_count($html, '<h1'))->toBe(1);
});
