<?php

declare(strict_types=1);

namespace App\Domain\ISO20022\ValueObjects;

use DateTimeImmutable;

final readonly class Camt053
{
    /**
     * @param array<int, array{
     *   amount: string,
     *   credit_debit: string,
     *   booking_date: string,
     *   reference: string,
     *   description: string,
     *   end_to_end_id?: string,
     *   bank_transaction_code?: string,
     * }> $entries
     */
    public function __construct(
        public string $messageId,
        public DateTimeImmutable $creationDateTime,
        public string $accountIban,
        public DateTimeImmutable $fromDate,
        public DateTimeImmutable $toDate,
        public string $openingBalance,
        public string $closingBalance,
        public string $currency,
        public array $entries,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            messageId: $data['message_id'],
            creationDateTime: new DateTimeImmutable($data['creation_date_time']),
            accountIban: $data['account_iban'],
            fromDate: new DateTimeImmutable($data['from_date']),
            toDate: new DateTimeImmutable($data['to_date']),
            openingBalance: $data['opening_balance'],
            closingBalance: $data['closing_balance'],
            currency: $data['currency'],
            entries: $data['entries'],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'message_id'         => $this->messageId,
            'creation_date_time' => $this->creationDateTime->format('Y-m-d\TH:i:s.vP'),
            'account_iban'       => $this->accountIban,
            'from_date'          => $this->fromDate->format('Y-m-d'),
            'to_date'            => $this->toDate->format('Y-m-d'),
            'opening_balance'    => $this->openingBalance,
            'closing_balance'    => $this->closingBalance,
            'currency'           => $this->currency,
            'entries'            => $this->entries,
        ];
    }

    public function toXml(): string
    {
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $ccy = $e($this->currency);

        $entriesXml = '';
        foreach ($this->entries as $entry) {
            $code = isset($entry['bank_transaction_code'])
                ? "<BkTxCd><Prtry><Cd>{$e($entry['bank_transaction_code'])}</Cd></Prtry></BkTxCd>"
                : '';
            $refs = isset($entry['end_to_end_id'])
                ? "<Refs><EndToEndId>{$e($entry['end_to_end_id'])}</EndToEndId></Refs>"
                : '';

            $entriesXml .= '<Ntry>'
                . "<Amt Ccy=\"{$ccy}\">{$e($entry['amount'])}</Amt>"
                . "<CdtDbtInd>{$e($entry['credit_debit'])}</CdtDbtInd>"
                . "<BookgDt><Dt>{$e($entry['booking_date'])}</Dt></BookgDt>"
                . "<NtryRef>{$e($entry['reference'])}</NtryRef>"
                . $code
                . "<NtryDtls><TxDtls>{$refs}<RmtInf><Ustrd>{$e($entry['description'])}</Ustrd></RmtInf></TxDtls></NtryDtls>"
                . '</Ntry>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08">'
            . '<BkToCstmrStmt>'
            . "<GrpHdr><MsgId>{$e($this->messageId)}</MsgId>"
            . "<CreDtTm>{$this->creationDateTime->format('Y-m-d\\TH:i:s')}</CreDtTm></GrpHdr>"
            . '<Stmt>'
            . "<Acct><Id><IBAN>{$e($this->accountIban)}</IBAN></Id></Acct>"
            . self::balanceXml('OPBD', $this->openingBalance, $ccy, $e)
            . self::balanceXml('CLBD', $this->closingBalance, $ccy, $e)
            . "<FrToDt><FrDtTm>{$this->fromDate->format('Y-m-d')}</FrDtTm>"
            . "<ToDtTm>{$this->toDate->format('Y-m-d')}</ToDtTm></FrToDt>"
            . $entriesXml
            . '</Stmt>'
            . '</BkToCstmrStmt></Document>';
    }

    /**
     * A balance is written as its absolute amount, with DBIT when it is below zero.
     *
     * @param callable(string): string $e
     */
    private static function balanceXml(string $type, string $signed, string $ccy, callable $e): string
    {
        $negative = str_starts_with(trim($signed), '-');
        $amount = $negative ? ltrim(trim($signed), '-') : trim($signed);

        return "<Bal><Tp><CdOrPrtry><Cd>{$type}</Cd></CdOrPrtry></Tp>"
            . "<Amt Ccy=\"{$ccy}\">{$e($amount)}</Amt>"
            . '<CdtDbtInd>' . ($negative ? 'DBIT' : 'CRDT') . '</CdtDbtInd></Bal>';
    }
}
