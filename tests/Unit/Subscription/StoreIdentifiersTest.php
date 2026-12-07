<?php

declare(strict_types=1);

uses(Tests\TestCase::class);

/*
 * The app is com.zelta.wallet on both stores (Apple team V6JGV96RCA, the
 * same id the AASA and assetlinks files serve). A wrong default makes every
 * store receipt fail the bundle or package check.
 */
it('expects the store identifiers the app is published under', function (): void {
    expect(config('subscription.iap.apple.bundle_id'))->toBe('com.zelta.wallet')
        ->and(config('subscription.iap.google.package_name'))->toBe('com.zelta.wallet');
});
