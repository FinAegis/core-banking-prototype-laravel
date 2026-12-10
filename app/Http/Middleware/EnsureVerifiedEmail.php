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
 * Refuses a signed-in account whose email address is not verified on every
 * route that requires a signed-in user, while auth.verified_email_required
 * (AUTH_REQUIRE_VERIFIED_EMAIL) is on.
 *
 * It runs in the web and api route groups and on the GraphQL route; the
 * API key middlewares (auth.apikey, auth.api_or_sanctum) apply the same
 * rule through refuses(). A route
 * counts as signed-in when it carries an authenticating middleware (`auth`,
 * `auth:<guard>`) or Lighthouse's AttemptAuthentication; the user is read
 * from that middleware's guards, so the order of the middleware does not
 * matter. Guests pass, so the authenticating middleware still answers 401.
 *
 * Laravel's `verified` middleware does nothing here: User does not
 * implement MustVerifyEmail. This middleware is the effective check.
 *
 * An unverified account can still verify its address, sign out and delete
 * itself. JSON requests get 403 ERR_REG_003 (reason EMAIL_NOT_VERIFIED); web
 * pages redirect to the verification notice.
 */
final class EnsureVerifiedEmail
{
    use ReadsRouteUser;

    /**
     * Paths an unverified account may still use.
     *
     * @var list<string>
     */
    private const ALLOWED_PATHS = [
        'logout',
        'email/verify',
        'email/verify/*',
        'email/verification-notification',
        'api/auth/logout',
        'api/auth/logout-all',
        'api/auth/resend-verification',
        'api/auth/verify-email/*',
        'api/auth/delete-account',
        'api/v2/auth/logout',
        'api/v2/auth/logout-all',
    ];

    public function __construct(
        private readonly Router $router,
        private readonly AuthFactory $auth,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('auth.verified_email_required', true)) {
            return $next($request);
        }

        $route = $request->route();
        if (! $route instanceof Route || $request->is(...self::ALLOWED_PATHS)) {
            return $next($request);
        }

        $guards = $this->authenticatingGuards($route);
        if ($guards === null) {
            return $next($request);
        }

        if (! self::refuses($this->resolveUser($guards))) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*', 'graphql')) {
            return self::refusal();
        }

        return redirect()->guest(route('verification.notice'));
    }

    /**
     * Whether the switch is on and this signed-in user has not verified the
     * email address. Also used by the API key middlewares, which resolve
     * their user themselves. An account linked to Privy counts as verified:
     * Privy verified the address, even where email_verified_at is still NULL
     * (linked before the linker set it, or created by older code).
     */
    public static function refuses(mixed $user): bool
    {
        return (bool) config('auth.verified_email_required', true)
            && $user instanceof User
            && ! $user->hasVerifiedEmail()
            && (string) $user->privy_user_id === '';
    }

    /**
     * The JSON answer for a refused account: 403 ERR_REG_003.
     */
    public static function refusal(): JsonResponse
    {
        return ErrorResponse::make('ERR_REG_003', null, ['reason' => 'EMAIL_NOT_VERIFIED']);
    }
}
