<?php

declare(strict_types=1);

use App\Domain\ISO20022\Services\MessageParser;
use App\Domain\ISO20022\ValueObjects\Camt053;

uses(Tests\TestCase::class);

/**
 * @param array<int, array<string, string>> $entries
 */
function camt053Statement(array $entries, string $opening = '1000.00', string $closing = '990.00'): Camt053
{
    /** @var array<int, array{amount: string, credit_debit: string, booking_date: string, reference: string, description: string}> $entries */
    return new Camt053(
        messageId: 'STMT-1',
        creationDateTime: new DateTimeImmutable('2026-12-10T00:15:00Z'),
        accountIban: 'LT601010000000000000',
        fromDate: new DateTimeImmutable('2026-12-09'),
        toDate: new DateTimeImmutable('2026-12-09'),
        openingBalance: $opening,
        closingBalance: $closing,
        currency: 'EUR',
        entries: $entries,
    );
}

it('round-trips a statement with end-to-end ids and transaction codes', function (): void {
    $xml = camt053Statement([
        [
            'amount'                => '25.00',
            'credit_debit'          => 'DBIT',
            'booking_date'          => '2026-12-09',
            'reference'             => 'R1',
            'description'           => 'Rent',
            'end_to_end_id'         => 'E2E-OUT-1',
            'bank_transaction_code' => 'ESCT',
        ],
        [
            'amount'                => '15.00',
            'credit_debit'          => 'CRDT',
            'booking_date'          => '2026-12-09',
            'reference'             => 'R2',
            'description'           => 'Return & refund <AC04>',
            'end_to_end_id'         => 'E2E-OUT-2',
            'bank_transaction_code' => 'RRTN',
        ],
    ])->toXml();

    $parsed = app(MessageParser::class)->parseXml($xml);
    assert($parsed instanceof Camt053);

    expect($parsed->messageId)->toBe('STMT-1')
        ->and($parsed->accountIban)->toBe('LT601010000000000000')
        ->and($parsed->fromDate->format('Y-m-d'))->toBe('2026-12-09')
        ->and($parsed->openingBalance)->toBe('1000.00')
        ->and($parsed->closingBalance)->toBe('990.00')
        ->and($parsed->currency)->toBe('EUR')
        ->and($parsed->entries)->toHaveCount(2)
        ->and($parsed->entries[0]['credit_debit'])->toBe('DBIT')
        ->and($parsed->entries[0]['amount'])->toBe('25.00')
        ->and($parsed->entries[0]['end_to_end_id'] ?? null)->toBe('E2E-OUT-1')
        ->and($parsed->entries[0]['bank_transaction_code'] ?? null)->toBe('ESCT')
        ->and($parsed->entries[1]['credit_debit'])->toBe('CRDT')
        ->and($parsed->entries[1]['bank_transaction_code'] ?? null)->toBe('RRTN')
        ->and($parsed->entries[1]['description'])->toBe('Return & refund <AC04>');
});

it('writes a negative balance as DBIT and parses it back signed', function (): void {
    $xml = camt053Statement([], '0.00', '-125.50')->toXml();

    expect($xml)->toContain('<Cd>CLBD</Cd></CdOrPrtry></Tp><Amt Ccy="EUR">125.50</Amt><CdtDbtInd>DBIT</CdtDbtInd>')
        ->and($xml)->toContain('<Cd>OPBD</Cd></CdOrPrtry></Tp><Amt Ccy="EUR">0.00</Amt><CdtDbtInd>CRDT</CdtDbtInd>');

    $parsed = app(MessageParser::class)->parseXml($xml);
    assert($parsed instanceof Camt053);

    expect($parsed->closingBalance)->toBe('-125.50')
        ->and($parsed->openingBalance)->toBe('0.00');
});

it('writes an entry without the new keys as before', function (): void {
    $xml = camt053Statement([[
        'amount'       => '5.00',
        'credit_debit' => 'CRDT',
        'booking_date' => '2026-12-09',
        'reference'    => 'R9',
        'description'  => 'Interest',
    ]])->toXml();

    expect($xml)->toContain(
        '<Ntry><Amt Ccy="EUR">5.00</Amt><CdtDbtInd>CRDT</CdtDbtInd><BookgDt><Dt>2026-12-09</Dt></BookgDt>'
        . '<NtryRef>R9</NtryRef><NtryDtls><TxDtls><RmtInf><Ustrd>Interest</Ustrd></RmtInf></TxDtls></NtryDtls></Ntry>'
    );
});
