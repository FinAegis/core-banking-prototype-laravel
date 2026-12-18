<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The IBAN of one FinAegis account. The account number inside it is random
 * (the first IBANs used the row's id); the unique index keeps it from
 * being given out twice.
 *
 * @property int $id
 * @property string $account_uuid
 * @property string|null $iban
 */
class SepaAccountIban extends Model
{
    protected $table = 'sepa_account_ibans';

    protected $fillable = ['account_uuid', 'iban'];
}
