<?php

declare(strict_types=1);

use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\ValueObjects\Pacs002;
use App\Domain\ISO20022\ValueObjects\Pacs008;

uses(Tests\TestCase::class);

it('keeps names and remittance with XML characters intact', function (): void {
    $xml = (new Pacs008(
        messageId: 'FAE1',
        creationDateTime: new DateTimeImmutable(),
        numberOfTransactions: 1,
        settlementMethod: 'CLRG',
        instructingAgentBic: 'FINALT21XXX',
        instructedAgentBic: 'COBADEFFXXX',
        endToEndId: 'E2E-1',
        uetr: '3f1c2b4a-1d2e-4f5a-8b6c-7d8e9f0a1b2c',
        amount: '10.00',
        currency: 'EUR',
        debtorName: 'Tom & Jerry <Ltd>',
        debtorIban: 'LT121000011101001000',
        creditorName: 'Müller "Söhne"',
        creditorIban: 'DE89370400440532013000',
        remittanceInfo: 'Invoice 7 & 8',
    ))->toXml();

    $parsed = app(MessageParser::class)->parseXml($xml);
    assert($parsed instanceof Pacs008);

    expect($parsed->debtorName)->toBe('Tom & Jerry <Ltd>')
        ->and($parsed->creditorName)->toBe('Müller "Söhne"')
        ->and($parsed->remittanceInfo)->toBe('Invoice 7 & 8');
});

it('keeps the reason text of a status report intact', function (): void {
    $xml = (new Pacs002(
        messageId: 'S1',
        creationDateTime: new DateTimeImmutable(),
        originalMessageId: 'FAE1',
        originalMessageType: 'pacs.008.001.08',
        groupStatus: 'RJCT',
        transactionStatuses: [['original_end_to_end_id' => 'E2E-1', 'status' => 'RJCT', 'reason_code' => 'AC04', 'reason_info' => 'Closed & gone']],
    ))->toXml();

    $parsed = app(MessageParser::class)->parseXml($xml);
    assert($parsed instanceof Pacs002);

    expect($parsed->transactionStatuses[0]['reason_info'] ?? null)->toBe('Closed & gone');
});
