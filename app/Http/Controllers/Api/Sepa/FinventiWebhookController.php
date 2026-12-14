<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sepa;

use App\Domain\Sepa\Finventi\FinventiCancellationNotice;
use App\Domain\Sepa\Finventi\FinventiCancellationSync;
use App\Domain\Sepa\Finventi\FinventiInstantClock;
use App\Domain\Sepa\Finventi\FinventiNotice;
use App\Domain\Sepa\Finventi\FinventiStatusSync;
use App\Domain\Sepa\Finventi\FinventiWebhookVerifier;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Receives Finventi's payment status webhooks and its cancellation (recall)
 * webhooks, which may share this address. A webhook without a valid
 * signature for our tenant is refused. A signed one is applied at once,
 * because an incoming instant payment that waits for our confirmation must
 * be answered within five seconds. When applying fails, the answer is an
 * error so that Finventi delivers the webhook again; applying is safe to
 * repeat.
 */
final class FinventiWebhookController extends Controller
{
    public function __construct(private readonly Container $container)
    {
    }

    public function __invoke(Request $request, FinventiWebhookVerifier $verifier): JsonResponse
    {
        if (config('sepa.transport') !== 'finventi') {
            abort(404);
        }

        $body = $request->getContent();
        if (! $verifier->verify($body, $request->headers)) {
            Log::warning('SEPA: a Finventi webhook was refused because its signature did not check out.', ['ip' => $request->ip()]);

            return response()->json(['error' => 'invalid_signature'], 401);
        }

        $payload = json_decode($body, true);
        $payload = is_array($payload) ? $payload : [];

        // Cancellation webhooks (recalls) are a separate webhook type at
        // Finventi with their own body, which names a cancellationId.
        if (array_key_exists('cancellationId', $payload)) {
            return $this->cancellation($payload);
        }

        try {
            $notice = FinventiNotice::fromWebhook($payload);
        } catch (InvalidArgumentException) {
            // Signed but not a payment status change: sending it again would
            // not help, so it is acknowledged and logged.
            Log::warning('SEPA: a signed Finventi webhook was not a payment status change and was ignored.');

            return response()->json(['ignored' => true]);
        }

        // An incoming instant payment waits for our answer, which must reach
        // Finventi within five seconds of this webhook. Reading the payment
        // and the answer share one time budget from here on.
        if ($notice->type === 'PAYMENT' && $notice->direction === 'INBOUND' && $notice->status === 'PENDING_CONFIRMATION') {
            $this->container->make(FinventiInstantClock::class)->start();
        }

        try {
            $this->container->make(FinventiStatusSync::class)->apply($notice);
        } catch (Throwable $e) {
            Log::error('SEPA: a Finventi webhook could not be applied; Finventi will deliver it again.', [
                'finventi_id' => $notice->id,
                'status'      => $notice->status,
                'error'       => mb_substr($e->getMessage(), 0, 300),
            ]);

            return response()->json(['error' => 'processing_failed'], 500);
        }

        return response()->json(['received' => true]);
    }

    /**
     * @param array<mixed> $payload
     */
    private function cancellation(array $payload): JsonResponse
    {
        try {
            $notice = FinventiCancellationNotice::fromWebhook($payload);
        } catch (InvalidArgumentException) {
            Log::warning('SEPA: a signed Finventi cancellation webhook could not be read and was ignored.');

            return response()->json(['ignored' => true]);
        }

        try {
            $this->container->make(FinventiCancellationSync::class)->apply($notice);
        } catch (Throwable $e) {
            Log::error('SEPA: a Finventi cancellation webhook could not be applied; Finventi will deliver it again.', [
                'cancellation_id' => $notice->id,
                'status'          => $notice->status,
                'error'           => mb_substr($e->getMessage(), 0, 300),
            ]);

            return response()->json(['error' => 'processing_failed'], 500);
        }

        return response()->json(['received' => true]);
    }
}
