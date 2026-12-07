<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Subscription\Iap\GooglePlayApi;
use App\Domain\Subscription\Iap\IapVerificationException;
use Closure;
use Throwable;

/**
 * Answers Play Developer API reads (purchases.subscriptionsv2) in tests, so
 * the real GooglePlayReceiptVerifier parsing runs on a known answer.
 */
final class FakeGooglePlay
{
    /**
     * Answer reads from a fixed purchase token → answer list. Sets service
     * account credentials so the local bypass is off.
     *
     * @param array<string, array<string, mixed>|Throwable|Closure(): (array<string, mixed>|Throwable)> $answers
     */
    public static function answer(array $answers): void
    {
        config(['subscription.iap.google.service_account_json' => '{"type":"service_account"}']);
        app()->instance(GooglePlayApi::class, new class ($answers) extends GooglePlayApi {
            /** @param array<string, array<string, mixed>|Throwable|Closure(): (array<string, mixed>|Throwable)> $answers */
            public function __construct(private readonly array $answers)
            {
            }

            public function subscriptionV2(string $packageName, string $purchaseToken): array
            {
                if (! isset($this->answers[$purchaseToken])) {
                    throw new IapVerificationException('unknown purchase token');
                }

                $answer = $this->answers[$purchaseToken];
                if ($answer instanceof Closure) {
                    $answer = $answer();
                }
                if ($answer instanceof Throwable) {
                    throw $answer;
                }

                return $answer;
            }
        });
    }

    /**
     * A subscriptionsv2 answer for one line item.
     *
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    public static function v2(string $basePlanId, array $extra = [], string $productId = 'zelta_pro', ?string $expiry = null): array
    {
        return array_merge([
            'subscriptionState'    => 'SUBSCRIPTION_STATE_ACTIVE',
            'latestOrderId'        => 'GPA.1234-5678-9012-34567',
            'startTime'            => now()->subMinute()->toIso8601String(),
            'acknowledgementState' => 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED',
            'lineItems'            => [[
                'productId'        => $productId,
                'expiryTime'       => $expiry ?? now()->addMonths(6)->toIso8601String(),
                'offerDetails'     => ['basePlanId' => $basePlanId],
                'autoRenewingPlan' => ['autoRenewEnabled' => true],
            ]],
        ], $extra);
    }
}
