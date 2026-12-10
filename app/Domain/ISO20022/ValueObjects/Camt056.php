<?php

declare(strict_types=1);

namespace App\Domain\ISO20022\ValueObjects;

use DateTimeImmutable;

/**
 * FI to FI payment cancellation request (camt.056.001.08), the SEPA recall.
 * Reason codes used in SEPA: DUPL, TECH, FRAD, AC03, AM09, CUST.
 */
final readonly class Camt056
{
    public function __construct(
        public string $messageId,
        public DateTimeImmutable $creationDateTime,
        public string $caseId,
        public string $originalMessageId,
        public string $originalMessageType,
        public string $originalEndToEndId,
        public string $originalUetr,
        public string $amount,
        public string $currency,
        public string $reasonCode,
        public ?string $reasonInfo,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $info = $data['reason_info'] ?? null;

        return new self(
            messageId: (string) $data['message_id'],
            creationDateTime: new DateTimeImmutable((string) $data['creation_date_time']),
            caseId: (string) $data['case_id'],
            originalMessageId: (string) $data['original_message_id'],
            originalMessageType: (string) $data['original_message_type'],
            originalEndToEndId: (string) $data['original_end_to_end_id'],
            originalUetr: (string) ($data['original_uetr'] ?? ''),
            amount: (string) $data['amount'],
            currency: (string) $data['currency'],
            reasonCode: (string) $data['reason_code'],
            reasonInfo: $info === null || $info === '' ? null : (string) $info,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'message_id'             => $this->messageId,
            'creation_date_time'     => $this->creationDateTime->format('Y-m-d\TH:i:s.vP'),
            'case_id'                => $this->caseId,
            'original_message_id'    => $this->originalMessageId,
            'original_message_type'  => $this->originalMessageType,
            'original_end_to_end_id' => $this->originalEndToEndId,
            'original_uetr'          => $this->originalUetr,
            'amount'                 => $this->amount,
            'currency'               => $this->currency,
            'reason_code'            => $this->reasonCode,
            'reason_info'            => $this->reasonInfo,
        ];
    }

    public function toXml(): string
    {
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $uetr = $this->originalUetr !== '' ? '<OrgnlUETR>' . $e($this->originalUetr) . '</OrgnlUETR>' : '';
        $info = $this->reasonInfo !== null ? '<AddtlInf>' . $e($this->reasonInfo) . '</AddtlInf>' : '';

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.056.001.08">'
            . '<FIToFIPmtCxlReq>'
            . '<Assgnmt><Id>' . $e($this->messageId) . '</Id>'
            . "<CreDtTm>{$this->creationDateTime->format('Y-m-d\TH:i:s')}</CreDtTm></Assgnmt>"
            . '<Case><Id>' . $e($this->caseId) . '</Id></Case>'
            . '<Undrlyg><TxInf>'
            . '<OrgnlGrpInf><OrgnlMsgId>' . $e($this->originalMessageId) . '</OrgnlMsgId>'
            . '<OrgnlMsgNmId>' . $e($this->originalMessageType) . '</OrgnlMsgNmId></OrgnlGrpInf>'
            . '<OrgnlEndToEndId>' . $e($this->originalEndToEndId) . '</OrgnlEndToEndId>'
            . $uetr
            . '<OrgnlIntrBkSttlmAmt Ccy="' . $e($this->currency) . '">' . $e($this->amount) . '</OrgnlIntrBkSttlmAmt>'
            . '<CxlRsnInf><Rsn><Cd>' . $e($this->reasonCode) . '</Cd></Rsn>' . $info . '</CxlRsnInf>'
            . '</TxInf></Undrlyg>'
            . '</FIToFIPmtCxlReq></Document>';
    }
}
