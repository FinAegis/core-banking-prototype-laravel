<?php

declare(strict_types=1);

namespace App\Domain\ISO20022\ValueObjects;

use DateTimeImmutable;

/**
 * Resolution of investigation (camt.029.001.09), the answer to a recall.
 * Status RJCR refuses the recall (reason such as LEGL, CUST, AC04, NOOR, ARDT);
 * CNCL accepts it, and the money follows in a pacs.004.
 */
final readonly class Camt029
{
    public function __construct(
        public string $messageId,
        public DateTimeImmutable $creationDateTime,
        public string $caseId,
        public string $originalMessageId,
        public string $originalEndToEndId,
        public string $status,
        public ?string $reasonCode,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $reason = $data['reason_code'] ?? null;

        return new self(
            messageId: (string) $data['message_id'],
            creationDateTime: new DateTimeImmutable((string) $data['creation_date_time']),
            caseId: (string) $data['case_id'],
            originalMessageId: (string) $data['original_message_id'],
            originalEndToEndId: (string) $data['original_end_to_end_id'],
            status: (string) $data['status'],
            reasonCode: $reason === null || $reason === '' ? null : (string) $reason,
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
            'original_end_to_end_id' => $this->originalEndToEndId,
            'status'                 => $this->status,
            'reason_code'            => $this->reasonCode,
        ];
    }

    public function toXml(): string
    {
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $reason = $this->reasonCode !== null
            ? '<CxlStsRsnInf><Rsn><Cd>' . $e($this->reasonCode) . '</Cd></Rsn></CxlStsRsnInf>'
            : '';

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.029.001.09">'
            . '<RsltnOfInvstgtn>'
            . '<Assgnmt><Id>' . $e($this->messageId) . '</Id>'
            . "<CreDtTm>{$this->creationDateTime->format('Y-m-d\TH:i:s')}</CreDtTm></Assgnmt>"
            . '<RslvdCase><Id>' . $e($this->caseId) . '</Id></RslvdCase>'
            . '<Sts><Conf>' . $e($this->status) . '</Conf></Sts>'
            . '<CxlDtls><TxInfAndSts>'
            . '<OrgnlGrpInf><OrgnlMsgId>' . $e($this->originalMessageId) . '</OrgnlMsgId></OrgnlGrpInf>'
            . '<OrgnlEndToEndId>' . $e($this->originalEndToEndId) . '</OrgnlEndToEndId>'
            . $reason
            . '</TxInfAndSts></CxlDtls>'
            . '</RsltnOfInvstgtn></Document>';
    }
}
