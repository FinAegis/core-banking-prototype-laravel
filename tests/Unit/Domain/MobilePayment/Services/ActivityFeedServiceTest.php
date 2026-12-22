<?php

declare(strict_types=1);

use App\Domain\MobilePayment\Enums\ActivityItemType;
use App\Domain\MobilePayment\Models\ActivityFeedItem;
use App\Domain\MobilePayment\Services\ActivityFeedService;
use Tests\UnitTestCase;

uses(UnitTestCase::class);

beforeEach(function (): void {
    Illuminate\Support\Facades\Event::fake();
});

describe('ActivityFeedService', function (): void {
    it('can be instantiated', function (): void {
        $service = new ActivityFeedService();

        expect($service)->toBeInstanceOf(ActivityFeedService::class);
    });

    it('decodes invalid cursor gracefully', function (): void {
        $service = new ActivityFeedService();

        // Use reflection to test private decodeCursor
        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('decodeCursor');

        // Invalid base64
        expect($method->invoke($service, 'not-valid-base64!!!'))->toBeNull();

        // Valid base64 but invalid JSON structure
        expect($method->invoke($service, base64_encode('{}')))->toBeNull();
        expect($method->invoke($service, base64_encode('{"x":1}')))->toBeNull();
    });

    it('encodes and decodes cursor correctly', function (): void {
        $service = new ActivityFeedService();
        $reflection = new ReflectionClass($service);

        $encodeMethod = $reflection->getMethod('encodeCursor');

        $decodeMethod = $reflection->getMethod('decodeCursor');

        $item = new ActivityFeedItem();
        $item->id = '0b1c5f0e-7f0a-4c53-9d0b-3a5b8f7f2a11';
        $item->occurred_at = Carbon\Carbon::parse('2026-02-07T10:00:00Z');

        $cursor = $encodeMethod->invoke($service, $item);
        expect($cursor)->toBeString();

        $decoded = $decodeMethod->invoke($service, $cursor);
        expect($decoded)->toBeArray();
        expect($decoded['id'])->toBe('0b1c5f0e-7f0a-4c53-9d0b-3a5b8f7f2a11');
        expect($decoded['occurred_at'])->toContain('2026-02-07');
    });

    it('refuses a cursor with an id that is not a UUID', function (): void {
        $decode = new ReflectionMethod(ActivityFeedService::class, 'decodeCursor');
        $cursor = base64_encode((string) json_encode(['t' => '2026-02-07T10:00:00Z', 'id' => 'abc']));

        expect($decode->invoke(app(ActivityFeedService::class), $cursor))->toBeNull();
    });
});

describe('ActivityItemType Enum', function (): void {
    it('correctly identifies outflow types', function (): void {
        expect(ActivityItemType::MERCHANT_PAYMENT->isOutflow())->toBeTrue();
        expect(ActivityItemType::TRANSFER_OUT->isOutflow())->toBeTrue();
        expect(ActivityItemType::SHIELD->isOutflow())->toBeTrue();
        expect(ActivityItemType::TRANSFER_IN->isOutflow())->toBeFalse();
        expect(ActivityItemType::UNSHIELD->isOutflow())->toBeFalse();
    });

    it('correctly identifies inflow types', function (): void {
        expect(ActivityItemType::TRANSFER_IN->isInflow())->toBeTrue();
        expect(ActivityItemType::UNSHIELD->isInflow())->toBeTrue();
        expect(ActivityItemType::MERCHANT_PAYMENT->isInflow())->toBeFalse();
    });

    it('returns correct filter groups', function (): void {
        expect(ActivityItemType::MERCHANT_PAYMENT->filterGroup())->toBe('expenses');
        expect(ActivityItemType::TRANSFER_OUT->filterGroup())->toBe('expenses');
        expect(ActivityItemType::TRANSFER_IN->filterGroup())->toBe('income');
        expect(ActivityItemType::UNSHIELD->filterGroup())->toBe('income');
    });
});
