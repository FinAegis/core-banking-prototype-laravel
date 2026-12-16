<?php

declare(strict_types=1);

use App\Domain\PaymentRails\Services\RtpService;
use Tests\TestCase;

uses(TestCase::class);

describe('RtpService structural tests', function (): void {
    it('class exists', function (): void {
        expect(class_exists(RtpService::class))->toBeTrue();
    });

    it('has a sendPayment method', function (): void {
        expect((new ReflectionClass(RtpService::class))->hasMethod('sendPayment'))->toBeTrue();
    });

    it('sendPayment has 7 parameters with last one nullable', function (): void {
        $reflection = new ReflectionMethod(RtpService::class, 'sendPayment');
        $params = $reflection->getParameters();

        expect($params)->toHaveCount(7);

        $lastParam = $params[6];
        expect($lastParam->allowsNull())->toBeTrue();
        expect($lastParam->isOptional())->toBeTrue();
        expect($lastParam->getDefaultValue())->toBeNull();
    });

    it('has a requestPayment method', function (): void {
        expect((new ReflectionClass(RtpService::class))->hasMethod('requestPayment'))->toBeTrue();
    });

    it('requestPayment has 6 parameters with last one nullable', function (): void {
        $reflection = new ReflectionMethod(RtpService::class, 'requestPayment');
        $params = $reflection->getParameters();

        expect($params)->toHaveCount(6);

        $lastParam = $params[5];
        expect($lastParam->allowsNull())->toBeTrue();
        expect($lastParam->isOptional())->toBeTrue();
        expect($lastParam->getDefaultValue())->toBeNull();
    });

    it('has a getPaymentStatus method', function (): void {
        expect((new ReflectionClass(RtpService::class))->hasMethod('getPaymentStatus'))->toBeTrue();
    });

    it('getPaymentStatus has 1 parameter', function (): void {
        $reflection = new ReflectionMethod(RtpService::class, 'getPaymentStatus');
        expect($reflection->getParameters())->toHaveCount(1);
    });
});

describe('RtpService amount limit', function (): void {
    it('compares the amount with the maximum exactly, not as a float', function (): void {
        // 0.285 * 100 is 28.499999999999996 as a float, which rounds to 28.
        config(['payment_rails.rtp.max_amount' => 28]);

        expect(fn () => (new RtpService())->sendPayment(1, '0.285', 'USD', 'Jane Doe', '123456789', '021000021'))
            ->toThrow(InvalidArgumentException::class, 'exceeds maximum');
    });

    it('refuses an amount that is not a plain decimal', function (): void {
        expect(fn () => (new RtpService())->sendPayment(1, '1e5', 'USD', 'Jane Doe', '123456789', '021000021'))
            ->toThrow(InvalidArgumentException::class, 'plain decimal');
    });
});
