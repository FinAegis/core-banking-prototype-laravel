<?php

declare(strict_types=1);

namespace Zelta\Contracts;

use Zelta\DataObjects\PaymentPolicy;

/**
 * A payment handler that checks the payment policy before it signs.
 * ZeltaClient only pays automatically through handlers of this kind.
 */
interface PolicyAwarePaymentHandlerInterface extends PaymentHandlerInterface
{
    /**
     * A copy of the handler that refuses payments outside the policy with
     * {@see \Zelta\Exceptions\PaymentPolicyViolationException}.
     */
    public function withPolicy(PaymentPolicy $policy): static;
}
