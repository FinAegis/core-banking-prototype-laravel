<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Contracts;

/**
 * A transport whose system keeps its own record of a recall we received, and
 * can tell whether that recall still waits for our answer. Before the money
 * for an accepted recall is taken from the customer, SepaRecallService asks,
 * so that a recall already answered elsewhere (for example in the provider's
 * dashboard) or closed never leads to a debit that cannot be sent back. It
 * asks again when the system refuses our acceptance after the debit, to
 * learn whether the money went back or must be given back to the customer.
 */
interface TracksRecallRequests
{
    /** The recall still waits for our answer. */
    public const string RECALL_OPEN = 'open';

    /** The recall was accepted and its money is going back or went back. */
    public const string RECALL_RETURNED = 'returned';

    /** The recall was refused or closed and waits for nothing more. */
    public const string RECALL_CLOSED = 'closed';

    /** The system could not be asked, or its answer allows no conclusion. */
    public const string RECALL_UNKNOWN = 'unknown';

    /**
     * True when the recall named by our case id still waits for our answer.
     */
    public function isRecallOpen(string $caseId): bool;

    /**
     * Where the recall named by our case id stands, read from the system
     * itself: one of the RECALL_ constants.
     */
    public function recallState(string $caseId): string;
}
