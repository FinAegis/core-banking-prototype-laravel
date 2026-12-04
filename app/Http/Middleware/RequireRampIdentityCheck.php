<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Compliance\Kyc\Models\BridgeCustomer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The identity check the ramp routes need. With Bridge as the ramp provider
 * this is Bridge's own identity check: Bridge refuses a transfer without it,
 * so our Ondato check would only be a second check. Other providers keep
 * the Ondato check (RequireKycVerification).
 */
final class RequireRampIdentityCheck
{
    public function __construct(private readonly RequireKycVerification $ondato)
    {
    }

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (config('ramp.default_provider') !== 'bridge') {
            return $this->ondato->handle($request, $next);
        }

        $user = $request->user();
        if ($user === null) {
            return $next($request);
        }

        $approved = BridgeCustomer::query()
            ->where('user_id', $user->id)
            ->where('kyc_status', BridgeCustomer::KYC_APPROVED)
            ->exists();

        if (! $approved) {
            return response()->json([
                'error'   => 'ERR_KYC_REQUIRED',
                'message' => 'Finish the identity check for bank transfers first.',
            ], 403);
        }

        return $next($request);
    }
}
