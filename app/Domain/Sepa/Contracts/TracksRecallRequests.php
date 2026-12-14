<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Contracts;

/**
 * A transport whose system keeps its own record of a recall we received, and
 * can tell whether that recall still waits for our answer. Before the money
 * for an accepted recall is taken from the customer, SepaRecallService asks,
 * so that a recall already answered elsewhere (for example in the provider's
 * dashboard) or closed never leads to a debit that cannot be sent back.
 */
interface TracksRecallRequests
{
    /**
     * True when the recall named by our case id still waits for our answer.
     */
    public function isRecallOpen(string $caseId): bool;
}
