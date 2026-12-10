<?php

declare(strict_types=1);

namespace App\Http\Middleware\Concerns;

use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Routing\Route;
use Nuwave\Lighthouse\Http\Middleware\AttemptAuthentication;

/**
 * Reads the signed-in user of a route from the guards of its authenticating
 * middleware (`auth`, `auth:<guard>`, or Lighthouse's AttemptAuthentication),
 * so a group middleware can check the user whatever the middleware order.
 * The using class needs `$router` (Illuminate\Routing\Router) and `$auth`
 * (Illuminate\Contracts\Auth\Factory).
 */
trait ReadsRouteUser
{
    /**
     * The guards of the route's authenticating middleware, or null when the
     * route does not authenticate. A null guard means the default guard.
     *
     * @return list<string|null>|null
     */
    private function authenticatingGuards(Route $route): ?array
    {
        $guards = null;

        foreach ($this->router->gatherRouteMiddleware($route) as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            [$class, $parameters] = array_pad(explode(':', $middleware, 2), 2, '');

            if ($class === AttemptAuthentication::class) {
                // The schema's @guard directives use the sanctum guard, which
                // AttemptAuthentication does not try while lighthouse.guards
                // is null, so check it as well.
                $configured = config('lighthouse.guards');
                $guards = array_merge(
                    $guards ?? [],
                    is_array($configured) && $configured !== [] ? array_values(array_map('strval', $configured)) : [null],
                    ['sanctum'],
                );

                continue;
            }

            if (class_exists($class) && is_a($class, AuthenticatesRequests::class, true)) {
                $named = $parameters === '' ? [null] : explode(',', $parameters);
                $guards = array_merge($guards ?? [], $named);
            }
        }

        return $guards;
    }

    /**
     * @param list<string|null> $guards
     */
    private function resolveUser(array $guards): ?object
    {
        foreach ($guards as $guard) {
            $user = $this->auth->guard($guard)->user();

            if ($user !== null) {
                return $user;
            }
        }

        return null;
    }
}
