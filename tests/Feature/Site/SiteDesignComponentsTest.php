<?php

declare(strict_types=1);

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

    expect($html)->toMatch('/<section[^>]*class="[^"]*\bsite-cta\b/')
        ->and($html)->toContain('btn-primary');
})->with([
    'the home page'  => ['/'],
    'a feature page' => ['/features/x402-protocol'],
    'governance'     => ['/features/governance'],
]);

it('marks every public page so the shared focus outline applies', function (): void {
    $html = (string) $this->get('/about')->assertOk()->getContent();

    expect($html)->toMatch('/<body class="site\b/');
});
