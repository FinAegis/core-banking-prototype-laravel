<?php

declare(strict_types=1);

/*
 * The public pages state how many domain modules the platform has. The
 * number is counted from app/Domain, so adding a module (as SEPA did) can
 * no longer leave every page one behind.
 */

it('counts the domain modules from app/Domain', function (): void {
    $folders = glob(base_path('app/Domain/*'), GLOB_ONLYDIR) ?: [];

    expect(config('brand.domain_count'))->toBe(count($folders))
        ->and(config('brand.domain_count'))->toBeGreaterThan(60);
});

it('shows the counted number of modules on the public pages', function (string $path): void {
    config(['brand.show_promo_pages' => true]);
    $count = count(glob(base_path('app/Domain/*'), GLOB_ONLYDIR) ?: []);
    $html = (string) $this->get($path)->assertOk()->getContent();
    $text = (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html)));

    expect($text)->toContain((string) $count)
        ->and($text)->not->toMatch('/\b' . ($count - 1) . ' (domain |open-source )?(modules|domains)/i');
})->with(['/', '/features', '/about', '/platform', '/pricing', '/developers', '/support/faq']);
