<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The api., mcp., x402. and mpp. subdomains serve only API routes (see the
 * routing in bootstrap/app.php). Packages still register web pages there,
 * such as the Fortify sign-in page. Those pages link to routes that exist
 * only on the main domain, so they answered with a server error. On these
 * subdomains every web-group route now answers 404.
 */
final class RefuseWebPagesOnServiceSubdomains
{
    /** @var list<string> */
    public const array SERVICE_PREFIXES = ['api.', 'mcp.', 'x402.', 'mpp.'];

    public function handle(Request $request, Closure $next): Response
    {
        $host = $request->getHost();

        foreach (self::SERVICE_PREFIXES as $prefix) {
            if (str_starts_with($host, $prefix)) {
                abort(404);
            }
        }

        return $next($request);
    }
}
