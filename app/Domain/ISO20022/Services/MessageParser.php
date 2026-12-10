<?php

declare(strict_types=1);

namespace App\Domain\ISO20022\Services;

use RuntimeException;
use SimpleXMLElement;

final class MessageParser
{
    public function __construct(
        private readonly MessageRegistry $registry,
    ) {
    }

    public function parseXml(string $xml): object
    {
        $messageType = $this->registry->detectMessageType($xml);

        if ($messageType === null) {
            throw new RuntimeException('Unrecognized ISO 20022 namespace in XML');
        }

        $data = match ($messageType) {
            'pain.001' => $this->parsePain001($xml),
            'pacs.008' => $this->parsePacs008($xml),
            'pacs.002' => $this->parsePacs002($xml),
            'pacs.004' => $this->parsePacs004($xml),
            'pacs.028' => $this->parsePacs028($xml),
            'camt.056' => $this->parseCamt056($xml),
            'camt.029' => $this->parseCamt029($xml),
            'camt.053' => $this->parseCamt053($xml),
            default    => $this->parseGeneric($xml),
        };

        return $this->parseArray($messageType, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function parseArray(string $messageType, array $data): object
    {
        $dtoClass = $this->registry->getDtoClass($messageType);

        if ($dtoClass === null) {
            throw new RuntimeException("Unsupported message type: {$messageType}");
        }

        /** @var object $dto */
        $dto = $dtoClass::fromArray($data);

        return $dto;
    }

    /**
     * @return array<string, mixed>
     */
    private function parsePain001(string $xml): array
    {
        $doc = new SimpleXMLElement($xml, LIBXML_NONET);
        $ns = 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.09';

        $root = $doc->children($ns);
        $msg = $root->CstmrCdtTrfInitn;
        $grpHdr = $msg->GrpHdr;
        $pmtInf = $msg->PmtInf;

        $transactions = [];
        foreach ($pmtInf->CdtTrfTxInf as $tx) {
            $transaction = [
                'end_to_end_id' => (string) $tx->PmtId->EndToEndId,
                'amount'        => (string) $tx->Amt->InstdAmt,
                'currency'      => (string) $tx->Amt->InstdAmt->attributes()['Ccy'],
                'creditor_name' => (string) $tx->Cdtr->Nm,
                'creditor_iban' => (string) $tx->CdtrAcct->Id->IBAN,
            ];

            if (isset($tx->CdtrAgt)) {
                $transaction['creditor_bic'] = (string) $tx->CdtrAgt->FinInstnId->BICFI;
            }

            if (isset($tx->RmtInf)) {
                $transaction['remittance_info'] = (string) $tx->RmtInf->Ustrd;
            }

            $transactions[] = $transaction;
        }

        return [
            'message_id'             => (string) $grpHdr->MsgId,
            'creation_date_time'     => (string) $grpHdr->CreDtTm,
            'number_of_transactions' => (int) (string) $grpHdr->NbOfTxs,
            'control_sum'            => (string) $grpHdr->CtrlSum,
            'initiating_party_name'  => (string) $grpHdr->InitgPty->Nm,
            'debtor_name'            => (string) $pmtInf->Dbtr->Nm,
            'debtor_iban'            => (string) $pmtInf->DbtrAcct->Id->IBAN,
            'debtor_bic'             => (string) $pmtInf->DbtrAgt->FinInstnId->BICFI,
            'payment_method'         => (string) $pmtInf->PmtMtd,
            'transactions'           => $transactions,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parsePacs008(string $xml): array
    {
        $doc = new SimpleXMLElement($xml, LIBXML_NONET);
        $ns = 'urn:iso:std:iso:20022:tech:xsd:pacs.008.001.08';

        $root = $doc->children($ns);
        $msg = $root->FIToFICstmrCdtTrf;
        $grpHdr = $msg->GrpHdr;
        $tx = $msg->CdtTrfTxInf;

        return [
            'message_id'             => (string) $grpHdr->MsgId,
            'creation_date_time'     => (string) $grpHdr->CreDtTm,
            'number_of_transactions' => (int) (string) $grpHdr->NbOfTxs,
            'settlement_method'      => (string) $grpHdr->SttlmInf->SttlmMtd,
            'instructing_agent_bic'  => (string) $grpHdr->InstgAgt->FinInstnId->BICFI,
            'instructed_agent_bic'   => (string) $grpHdr->InstdAgt->FinInstnId->BICFI,
            'end_to_end_id'          => (string) $tx->PmtId->EndToEndId,
            'uetr'                   => (string) $tx->PmtId->UETR,
            'amount'                 => (string) $tx->IntrBkSttlmAmt,
            'currency'               => (string) $tx->IntrBkSttlmAmt->attributes()['Ccy'],
            'charge_bearer'          => (string) $tx->ChrgBr,
            'debtor_name'            => (string) $tx->Dbtr->Nm,
            'debtor_iban'            => (string) $tx->DbtrAcct->Id->IBAN,
            'creditor_name'          => (string) $tx->Cdtr->Nm,
            'creditor_iban'          => (string) $tx->CdtrAcct->Id->IBAN,
            'remittance_info'        => isset($tx->RmtInf->Ustrd) ? (string) $tx->RmtInf->Ustrd : null,
            'local_instrument'       => isset($tx->PmtTpInf->LclInstrm->Cd) ? (string) $tx->PmtTpInf->LclInstrm->Cd : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parsePacs002(string $xml): array
    {
        $doc = new SimpleXMLElement($xml, LIBXML_NONET);
        $ns = 'urn:iso:std:iso:20022:tech:xsd:pacs.002.001.10';

        $root = $doc->children($ns);
        $msg = $root->FIToFIPmtStsRpt;
        $grpHdr = $msg->GrpHdr;
        $orgnlGroup = $msg->OrgnlGrpInfAndSts;

        $transactionStatuses = [];
        foreach ($msg->TxInfAndSts as $ts) {
            $status = [
                'original_end_to_end_id' => (string) $ts->OrgnlEndToEndId,
                'status'                 => (string) $ts->TxSts,
            ];

            if (isset($ts->StsRsnInf)) {
                if (isset($ts->StsRsnInf->Rsn->Cd)) {
                    $status['reason_code'] = (string) $ts->StsRsnInf->Rsn->Cd;
                }

                if (isset($ts->StsRsnInf->AddtlInf)) {
                    $status['reason_info'] = (string) $ts->StsRsnInf->AddtlInf;
                }
            }

            $transactionStatuses[] = $status;
        }

        return [
            'message_id'            => (string) $grpHdr->MsgId,
            'creation_date_time'    => (string) $grpHdr->CreDtTm,
            'original_message_id'   => (string) $orgnlGroup->OrgnlMsgId,
            'original_message_type' => (string) $orgnlGroup->OrgnlMsgNmId,
            'group_status'          => (string) $orgnlGroup->GrpSts,
            'transaction_statuses'  => $transactionStatuses,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parsePacs004(string $xml): array
    {
        $msg = (new SimpleXMLElement($xml, LIBXML_NONET))->children('urn:iso:std:iso:20022:tech:xsd:pacs.004.001.09')->PmtRtr;
        $tx = $msg->TxInf;

        return [
            'message_id'             => (string) $msg->GrpHdr->MsgId,
            'creation_date_time'     => (string) $msg->GrpHdr->CreDtTm,
            'original_message_id'    => (string) $tx->OrgnlGrpInf->OrgnlMsgId,
            'original_message_type'  => (string) $tx->OrgnlGrpInf->OrgnlMsgNmId,
            'original_end_to_end_id' => (string) $tx->OrgnlEndToEndId,
            'returned_amount'        => (string) $tx->RtrdIntrBkSttlmAmt,
            'returned_currency'      => (string) $tx->RtrdIntrBkSttlmAmt->attributes()['Ccy'],
            'return_reason_code'     => (string) $tx->RtrRsnInf->Rsn->Cd,
            'return_reason_info'     => (string) $tx->RtrRsnInf->AddtlInf,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parsePacs028(string $xml): array
    {
        $msg = (new SimpleXMLElement($xml, LIBXML_NONET))->children('urn:iso:std:iso:20022:tech:xsd:pacs.028.001.03')->FIToFIPmtStsReq;
        $tx = $msg->TxInf;

        return [
            'message_id'             => (string) $msg->GrpHdr->MsgId,
            'creation_date_time'     => (string) $msg->GrpHdr->CreDtTm,
            'original_message_id'    => (string) $tx->OrgnlGrpInf->OrgnlMsgId,
            'original_message_type'  => (string) $tx->OrgnlGrpInf->OrgnlMsgNmId,
            'original_end_to_end_id' => (string) $tx->OrgnlEndToEndId,
            'original_uetr'          => (string) $tx->OrgnlUETR,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseCamt056(string $xml): array
    {
        $msg = (new SimpleXMLElement($xml, LIBXML_NONET))->children('urn:iso:std:iso:20022:tech:xsd:camt.056.001.08')->FIToFIPmtCxlReq;
        $tx = $msg->Undrlyg->TxInf;

        return [
            'message_id'             => (string) $msg->Assgnmt->Id,
            'creation_date_time'     => (string) $msg->Assgnmt->CreDtTm,
            'case_id'                => (string) $msg->Case->Id,
            'original_message_id'    => (string) $tx->OrgnlGrpInf->OrgnlMsgId,
            'original_message_type'  => (string) $tx->OrgnlGrpInf->OrgnlMsgNmId,
            'original_end_to_end_id' => (string) $tx->OrgnlEndToEndId,
            'original_uetr'          => (string) $tx->OrgnlUETR,
            'amount'                 => (string) $tx->OrgnlIntrBkSttlmAmt,
            'currency'               => (string) $tx->OrgnlIntrBkSttlmAmt->attributes()['Ccy'],
            'reason_code'            => (string) $tx->CxlRsnInf->Rsn->Cd,
            'reason_info'            => isset($tx->CxlRsnInf->AddtlInf) ? (string) $tx->CxlRsnInf->AddtlInf : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseCamt029(string $xml): array
    {
        $msg = (new SimpleXMLElement($xml, LIBXML_NONET))->children('urn:iso:std:iso:20022:tech:xsd:camt.029.001.09')->RsltnOfInvstgtn;
        $tx = $msg->CxlDtls->TxInfAndSts;

        return [
            'message_id'             => (string) $msg->Assgnmt->Id,
            'creation_date_time'     => (string) $msg->Assgnmt->CreDtTm,
            'case_id'                => (string) $msg->RslvdCase->Id,
            'original_message_id'    => (string) $tx->OrgnlGrpInf->OrgnlMsgId,
            'original_end_to_end_id' => (string) $tx->OrgnlEndToEndId,
            'status'                 => (string) $msg->Sts->Conf,
            'reason_code'            => isset($tx->CxlStsRsnInf->Rsn->Cd) ? (string) $tx->CxlStsRsnInf->Rsn->Cd : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseCamt053(string $xml): array
    {
        $msg = (new SimpleXMLElement($xml, LIBXML_NONET))->children('urn:iso:std:iso:20022:tech:xsd:camt.053.001.08')->BkToCstmrStmt;
        $stmt = $msg->Stmt;

        $balances = [];
        $currency = '';
        foreach ($stmt->Bal as $bal) {
            $amount = trim((string) $bal->Amt);
            $currency = (string) $bal->Amt->attributes()['Ccy'];
            $isDebit = (string) $bal->CdtDbtInd === 'DBIT' && is_numeric($amount) && bccomp($amount, '0', 4) !== 0;
            $balances[(string) $bal->Tp->CdOrPrtry->Cd] = $isDebit ? '-' . $amount : $amount;
        }

        $entries = [];
        foreach ($stmt->Ntry as $ntry) {
            $currency = $currency !== '' ? $currency : (string) $ntry->Amt->attributes()['Ccy'];
            $entry = [
                'amount'       => (string) $ntry->Amt,
                'credit_debit' => (string) $ntry->CdtDbtInd,
                'booking_date' => (string) $ntry->BookgDt->Dt,
                'reference'    => (string) $ntry->NtryRef,
                'description'  => (string) $ntry->NtryDtls->TxDtls->RmtInf->Ustrd,
            ];

            if (isset($ntry->NtryDtls->TxDtls->Refs->EndToEndId)) {
                $entry['end_to_end_id'] = (string) $ntry->NtryDtls->TxDtls->Refs->EndToEndId;
            }

            if (isset($ntry->BkTxCd->Prtry->Cd)) {
                $entry['bank_transaction_code'] = (string) $ntry->BkTxCd->Prtry->Cd;
            }

            $entries[] = $entry;
        }

        return [
            'message_id'         => (string) $msg->GrpHdr->MsgId,
            'creation_date_time' => (string) $msg->GrpHdr->CreDtTm,
            'account_iban'       => (string) $stmt->Acct->Id->IBAN,
            'from_date'          => (string) $stmt->FrToDt->FrDtTm,
            'to_date'            => (string) $stmt->FrToDt->ToDtTm,
            'opening_balance'    => $balances['OPBD'] ?? '0.00',
            'closing_balance'    => $balances['CLBD'] ?? '0.00',
            'currency'           => $currency,
            'entries'            => $entries,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseGeneric(string $xml): array
    {
        $doc = new SimpleXMLElement($xml, LIBXML_NONET);
        $json = json_encode($doc);

        if ($json === false) {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true) ?? [];

        return $decoded;
    }
}
