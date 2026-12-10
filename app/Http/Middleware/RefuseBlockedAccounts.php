<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\ReadsRouteUser;
use App\Models\User;
use App\Support\ErrorResponse;
use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses an account that an operator blocked (users.blocked_at, set by
 * `php artisan user:block`) on every route that requires a signed-in user.
 * It runs in the web and api route groups and on the GraphQL route, like
 * EnsureVerifiedEmail; the API key middlewares and the MCP guard call
 * refuses() themselves.
 *
 * JSON requests get 403 ERR_AUTH_009. A web session is ended and the page
 * goes back to the sign-in page.
 */
final class RefuseBlockedAccounts
{
    use ReadsRouteUser;

    public function __construct(
        private readonly Router $router,
        private readonly AuthFactory $auth,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        if (! $route instanceof Route) {
            return $next($request);
        }

        $guards = $this->authenticatingGuards($route);
        if ($guards === null || ! self::refuses($this->resolveUser($guards))) {
            return $next($request);
        }

        if ($request->hasSession() && $this->auth->guard('web')->check()) {
            $this->auth->guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($request->expectsJson() || $request->is('api/*', 'graphql')) {
            return self::refusal();
        }

        return redirect()->route('login')->withErrors([
            'email' => __('This account is blocked. Contact support.'),
        ]);
    }

    public static function refuses(mixed $user): bool
    {
        return $user instanceof User && $user->isBlocked();
    }

    /**
     * The JSON answer for a blocked account: 403 ERR_AUTH_009.
     */
    public static function refusal(): JsonResponse
    {
        return ErrorResponse::make('ERR_AUTH_009');
    }
}
