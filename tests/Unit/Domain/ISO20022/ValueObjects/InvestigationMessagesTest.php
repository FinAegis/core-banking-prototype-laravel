<?php

declare(strict_types=1);

use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\Services\MessageRegistry;
use App\Domain\ISO20022\ValueObjects\Camt029;
use App\Domain\ISO20022\ValueObjects\Camt056;
use App\Domain\ISO20022\ValueObjects\Pacs004;
use App\Domain\ISO20022\ValueObjects\Pacs028;

function investigationParser(): MessageParser
{
    return new MessageParser(new MessageRegistry());
}

it('round-trips a pacs.028 status request', function (): void {
    $msg = new Pacs028(
        messageId: 'INQ-1&<"',
        creationDateTime: new DateTimeImmutable('2026-12-10T10:00:00+00:00'),
        originalMessageId: 'MSG-1&',
        originalMessageType: 'pacs.008.001.08',
        originalEndToEndId: 'E2E-<1>',
        originalUetr: '3f1c2b4a-0d5e-4f6a-9b7c-8d9e0f1a2b3c',
    );

    expect((new MessageRegistry())->detectMessageType($msg->toXml()))->toBe('pacs.028');

    $parsed = investigationParser()->parseXml($msg->toXml());
    expect($parsed)->toBeInstanceOf(Pacs028::class);
    assert($parsed instanceof Pacs028);
    expect($parsed->messageId)->toBe('INQ-1&<"')
        ->and($parsed->originalMessageId)->toBe('MSG-1&')
        ->and($parsed->originalMessageType)->toBe('pacs.008.001.08')
        ->and($parsed->originalEndToEndId)->toBe('E2E-<1>')
        ->and($parsed->originalUetr)->toBe('3f1c2b4a-0d5e-4f6a-9b7c-8d9e0f1a2b3c');
});

it('round-trips a camt.056 recall request', function (): void {
    $msg = new Camt056(
        messageId: 'RCL-1',
        creationDateTime: new DateTimeImmutable('2026-12-10T10:00:00+00:00'),
        caseId: 'FAE-RCL-1&2',
        originalMessageId: 'MSG-1',
        originalMessageType: 'pacs.008.001.08',
        originalEndToEndId: 'E2E-1',
        originalUetr: '3f1c2b4a-0d5e-4f6a-9b7c-8d9e0f1a2b3c',
        amount: '25.00',
        currency: 'EUR',
        reasonCode: 'DUPL',
        reasonInfo: 'Sent twice & by mistake <oops>',
    );

    expect((new MessageRegistry())->detectMessageType($msg->toXml()))->toBe('camt.056');

    $parsed = investigationParser()->parseXml($msg->toXml());
    assert($parsed instanceof Camt056);
    expect($parsed->caseId)->toBe('FAE-RCL-1&2')
        ->and($parsed->originalMessageId)->toBe('MSG-1')
        ->and($parsed->originalEndToEndId)->toBe('E2E-1')
        ->and($parsed->amount)->toBe('25.00')
        ->and($parsed->currency)->toBe('EUR')
        ->and($parsed->reasonCode)->toBe('DUPL')
        ->and($parsed->reasonInfo)->toBe('Sent twice & by mistake <oops>');
});

it('round-trips a camt.056 without extra information', function (): void {
    $msg = new Camt056('RCL-2', new DateTimeImmutable('2026-12-10T10:00:00+00:00'), 'C2', 'M', 'pacs.008.001.08', 'E', '', '1.00', 'EUR', 'TECH', null);

    $parsed = investigationParser()->parseXml($msg->toXml());
    assert($parsed instanceof Camt056);
    expect($parsed->reasonInfo)->toBeNull()->and($parsed->reasonCode)->toBe('TECH');
});

it('round-trips a camt.029 answer', function (): void {
    $msg = new Camt029(
        messageId: 'ANS-1',
        creationDateTime: new DateTimeImmutable('2026-12-10T10:00:00+00:00'),
        caseId: 'FAE-RCL-1&2',
        originalMessageId: 'MSG-<1>',
        originalEndToEndId: 'E2E-1',
        status: 'RJCR',
        reasonCode: 'NOOR',
    );

    expect((new MessageRegistry())->detectMessageType($msg->toXml()))->toBe('camt.029');

    $parsed = investigationParser()->parseXml($msg->toXml());
    assert($parsed instanceof Camt029);
    expect($parsed->caseId)->toBe('FAE-RCL-1&2')
        ->and($parsed->originalMessageId)->toBe('MSG-<1>')
        ->and($parsed->originalEndToEndId)->toBe('E2E-1')
        ->and($parsed->status)->toBe('RJCR')
        ->and($parsed->reasonCode)->toBe('NOOR');

    $accepted = investigationParser()->parseXml((new Camt029('ANS-2', new DateTimeImmutable(), 'C', 'M', 'E', 'CNCL', null))->toXml());
    assert($accepted instanceof Camt029);
    expect($accepted->status)->toBe('CNCL')->and($accepted->reasonCode)->toBeNull();
});

it('round-trips a pacs.004 return with special characters', function (): void {
    $msg = new Pacs004(
        messageId: 'RTR-1',
        creationDateTime: new DateTimeImmutable('2026-12-10T10:00:00+00:00'),
        originalMessageId: 'MSG-1',
        originalMessageType: 'pacs.008.001.08',
        originalEndToEndId: 'E2E-1',
        returnedAmount: '25.00',
        returnedCurrency: 'EUR',
        returnReasonCode: 'AC04',
        returnReasonInfo: 'Closed & gone',
    );

    $parsed = investigationParser()->parseXml($msg->toXml());
    assert($parsed instanceof Pacs004);
    expect($parsed->returnReasonInfo)->toBe('Closed & gone')
        ->and($parsed->originalMessageId)->toBe('MSG-1')
        ->and($parsed->originalEndToEndId)->toBe('E2E-1')
        ->and($parsed->returnedAmount)->toBe('25.00')
        ->and($parsed->returnReasonCode)->toBe('AC04');
});
