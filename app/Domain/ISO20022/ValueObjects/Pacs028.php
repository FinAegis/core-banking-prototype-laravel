<?php

declare(strict_types=1);

namespace App\Domain\ISO20022\ValueObjects;

use DateTimeImmutable;

/**
 * FI to FI payment status request (pacs.028.001.03). It asks the payment
 * system for the status of one payment whose answer did not arrive.
 */
final readonly class Pacs028
{
    public function __construct(
        public string $messageId,
        public DateTimeImmutable $creationDateTime,
        public string $originalMessageId,
        public string $originalMessageType,
        public string $originalEndToEndId,
        public string $originalUetr,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            messageId: (string) $data['message_id'],
            creationDateTime: new DateTimeImmutable((string) $data['creation_date_time']),
            originalMessageId: (string) $data['original_message_id'],
            originalMessageType: (string) $data['original_message_type'],
            originalEndToEndId: (string) $data['original_end_to_end_id'],
            originalUetr: (string) ($data['original_uetr'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'message_id'             => $this->messageId,
            'creation_date_time'     => $this->creationDateTime->format('Y-m-d\TH:i:s.vP'),
            'original_message_id'    => $this->originalMessageId,
            'original_message_type'  => $this->originalMessageType,
            'original_end_to_end_id' => $this->originalEndToEndId,
            'original_uetr'          => $this->originalUetr,
        ];
    }

    public function toXml(): string
    {
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $uetr = $this->originalUetr !== '' ? '<OrgnlUETR>' . $e($this->originalUetr) . '</OrgnlUETR>' : '';

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:pacs.028.001.03">'
            . '<FIToFIPmtStsReq>'
            . '<GrpHdr><MsgId>' . $e($this->messageId) . '</MsgId>'
            . "<CreDtTm>{$this->creationDateTime->format('Y-m-d\TH:i:s')}</CreDtTm></GrpHdr>"
            . '<TxInf>'
            . '<OrgnlGrpInf><OrgnlMsgId>' . $e($this->originalMessageId) . '</OrgnlMsgId>'
            . '<OrgnlMsgNmId>' . $e($this->originalMessageType) . '</OrgnlMsgNmId></OrgnlGrpInf>'
            . '<OrgnlEndToEndId>' . $e($this->originalEndToEndId) . '</OrgnlEndToEndId>'
            . $uetr
            . '</TxInf>'
            . '</FIToFIPmtStsReq></Document>';
    }
}
