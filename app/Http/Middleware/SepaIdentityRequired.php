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
 * The SEPA routes answer 403 (ERR_SEPA_015) to a customer without a
 * completed identity check. Runs after authentication.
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
            abort(403, (string) config('error_codes.' . SepaIdentityCheck::ERROR_CODE . '.description'));
        }

        return $next($request);
    }
}
