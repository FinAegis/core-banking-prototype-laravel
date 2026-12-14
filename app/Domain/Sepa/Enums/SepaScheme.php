<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Enums;

/**
 * The scheme a payment runs under. Sct and SctInst are the European Payments
 * Council credit transfers (ordinary, settled in cycles, and instant). The
 * other three run only through the Finventi transport: a SEPA Direct Debit
 * under the Core scheme, a SWIFT transfer, and a TARGET2 (T2 RTGS) payment.
 */
enum SepaScheme: string
{
    case Sct = 'sct';
    case SctInst = 'sct_inst';
    case SddCore = 'sdd_core';
    case Swift = 'swift';
    case T2 = 't2';

    /**
     * The name a customer reads in the wallet.
     */
    public function label(): string
    {
        return match ($this) {
            self::Sct     => 'Ordinary transfer',
            self::SctInst => 'Instant payment',
            self::SddCore => 'Direct debit',
            self::Swift   => 'SWIFT transfer',
            self::T2      => 'T2 transfer',
        };
    }
}
