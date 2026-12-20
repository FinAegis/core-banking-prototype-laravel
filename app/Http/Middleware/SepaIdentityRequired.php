<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Sepa\Services\SepaIdentityCheck;
use App\Models\User;
use App\Support\ErrorResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The SEPA routes answer 403 to a customer without a completed identity
 * check (ERR_SEPA_015), to a business whose details an operator has not
 * checked yet (ERR_SEPA_016), to a customer who has not stated where they
 * live (ERR_SEPA_017) and where the Russia rules close it (ERR_SEPA_018):
 * the code to the API, a page that explains it to the wallet.
 * Runs after authentication.
 */
final class SepaIdentityRequired
{
    public function __construct(private readonly SepaIdentityCheck $identity)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $refusal = $user instanceof User ? $this->identity->refusal($user) : null;
        if ($refusal !== null) {
            if ($request->expectsJson()) {
                return ErrorResponse::make($refusal);
            }

            // A page that says why and what to do, not a bare error page.
            return response()->view('wallet.sepa.identity-required', ['business' => $refusal === SepaIdentityCheck::BUSINESS_ERROR_CODE, 'refusal' => $refusal], 403);
        }

        return $next($request);
    }
}
