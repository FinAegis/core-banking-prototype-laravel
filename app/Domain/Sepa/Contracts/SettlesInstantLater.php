<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Contracts;

use App\Domain\Sepa\Models\SepaPayment;

/**
 * A transport whose system settles a received instant payment some time
 * after we accept it, and tells us when. The inbound handler then credits
 * the customer only once the payment has settled, instead of right after
 * our acceptance. Until then the payment stays received and uncredited.
 *
 * The Inventi Payment Platform works this way: an accepted instant payment
 * is credited when it reaches the status Completed.
 */
interface SettlesInstantLater
{
    /**
     * True when the system already reports this received instant payment as
     * settled, so it may be credited now.
     */
    public function isInstantSettled(SepaPayment $payment): bool;
}
