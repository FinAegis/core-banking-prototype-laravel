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
 * check: ERR_SEPA_015 to the API, a page that explains it to the wallet.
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
        if ($user instanceof User && ! $this->identity->passed($user)) {
            if ($request->expectsJson()) {
                return ErrorResponse::make(SepaIdentityCheck::ERROR_CODE);
            }

            // A page that says why and what to do, not a bare error page.
            return response()->view('wallet.sepa.identity-required', [], 403);
        }

        return $next($request);
    }
}
