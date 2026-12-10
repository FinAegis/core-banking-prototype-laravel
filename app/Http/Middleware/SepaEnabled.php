<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The SEPA routes do not exist while SEPA_ENABLED is off.
 */
final class SepaEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('sepa.enabled', false)) {
            abort(404);
        }

        return $next($request);
    }
}
