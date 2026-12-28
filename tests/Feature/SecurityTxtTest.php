<?php

declare(strict_types=1);

it('tells researchers on the project site where to report a problem', function (): void {
    config(['brand.show_promo_pages' => true]);

    $response = $this->get('/.well-known/security.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=utf-8');

    expect($response->getContent())->toContain('Contact: mailto:info@finaegis.org');
    preg_match('/^Expires: (.+)$/m', (string) $response->getContent(), $expires);
    expect(now()->diffInDays($expires[1] ?? 'now'))->toBeGreaterThan(100)->toBeLessThan(365);
});

it('does not send the visitors of other sites to the project', function (): void {
    config(['brand.show_promo_pages' => false]);

    $this->get('/.well-known/security.txt')->assertNotFound();
});
