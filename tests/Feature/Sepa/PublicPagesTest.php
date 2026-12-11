<?php

declare(strict_types=1);

/*
 * The public pages describe the SEPA connector honestly: each part says what
 * it was tested against, direct debits stay message only, and no page claims
 * a certification, production readiness or tests with the Bank of Lithuania.
 */

/**
 * @param view-string $view
 */
function sepaPublicPage(string $view): string
{
    return view($view)->render();
}

/**
 * @return array<int, view-string>
 */
function sepaPublicViews(): array
{
    return ['features.payment-rails', 'features.iso20022', 'features.index', 'about', 'developers.index'];
}

it('shows a status for each part of the SEPA connector', function () {
    $html = sepaPublicPage('features.payment-rails');

    $parts = [
        'Ordinary credit transfers',
        'Instant credit transfers',
        'Returns',
        'Recalls',
        'Daily reconciliation',
        'Payee name check',
        'Sanctions screening',
    ];

    foreach ($parts as $part) {
        expect($html)->toContain($part);
    }

    expect(substr_count($html, 'Tested against the simulator'))->toBeGreaterThanOrEqual(7)
        ->and($html)->toContain('Direct debits')
        ->and($html)->toContain('Message only')
        ->and($html)->toContain('Connection to the Bank of Lithuania')
        ->and($html)->toContain('Not included');
});

it('lists what a company needs besides FinAegis', function () {
    $html = sepaPublicPage('features.payment-rails');

    expect($html)->toContain('licence')
        ->and($html)->toContain('participant agreement with the Bank of Lithuania')
        ->and($html)->toContain('European Payments Council')
        ->and($html)->toContain('technical connection')
        ->and($html)->toContain('reporting it to the authorities');
});

it('no longer names the old instant payment limit', function () {
    expect(sepaPublicPage('features.payment-rails'))->not->toContain('100,000');
});

it('links to the demo wallet only while SEPA is switched on', function () {
    config(['sepa.enabled' => true]);
    expect(sepaPublicPage('features.payment-rails'))->toContain(route('wallet.sepa.index'));

    config(['sepa.enabled' => false]);
    expect(sepaPublicPage('features.payment-rails'))->not->toContain(route('wallet.sepa.index'));
});

it('points the ISO 20022 page to the SEPA connector', function () {
    $html = sepaPublicPage('features.iso20022');

    expect($html)->toContain('SEPA connector')
        ->and($html)->toContain(route('features.show', 'payment-rails'));
});

it('describes the connector on the feature list', function () {
    expect(sepaPublicPage('features.index'))->toContain('simulator of the Bank of Lithuania payment system');
});

it('never claims a certification or a live connection for SEPA', function () {
    foreach (sepaPublicViews() as $view) {
        $text = strtolower(html_entity_decode(strip_tags(sepaPublicPage($view))));
        $sentences = preg_split('/(?<=[.!?])\s+/', (string) preg_replace('/\s+/', ' ', $text)) ?: [];
        $about = array_filter(
            $sentences,
            fn (string $s): bool => str_contains($s, 'sepa')
                || str_contains($s, 'centrolink')
                || str_contains($s, 'bank of lithuania'),
        );

        expect($about)->not->toBeEmpty("{$view} says nothing about SEPA");

        foreach ($about as $sentence) {
            expect($sentence)->not->toContain('certified')
                ->and($sentence)->not->toContain('production-ready')
                ->and($sentence)->not->toContain('production ready')
                ->and($sentence)->not->toContain('tested with the bank of lithuania');
        }
    }
});
