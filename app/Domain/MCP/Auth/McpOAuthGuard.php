<?php

declare(strict_types=1);

namespace App\Domain\MCP\Auth;

use App\Http\Middleware\RefuseBlockedAccounts;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use Symfony\Component\HttpFoundation\Response;

final class McpOAuthGuard
{
    public function handle(Request $request, Closure $next, ?string $requiredScope = null): Response
    {
        $bearer = $request->bearerToken();
        if ($bearer === null || $bearer === '') {
            return $this->unauthenticated();
        }

        $user = Auth::guard('api')->user();
        if ($user === null || ! method_exists($user, 'currentAccessToken')) {
            return $this->unauthenticated();
        }

        // An account an operator blocked (user:block) is treated as signed out.
        if (RefuseBlockedAccounts::refuses($user)) {
            return $this->unauthenticated();
        }

        // Passport 13's `api` guard attaches an AccessToken (built from the
        // validated bearer token) through withAccessToken(). The User model
        // uses Sanctum's HasApiTokens, which has currentAccessToken() but no
        // token(); is_callable() was true only through Eloquent's __call, so
        // calling token() failed with a 500. We need the stored Token model to
        // check `revoked` and to hand it to the MCP handlers.
        $token = $this->storedToken($user->currentAccessToken());
        if ($token === null || $token->revoked) {
            return $this->unauthenticated();
        }

        if ($requiredScope !== null && ! $token->can($requiredScope)) {
            return new JsonResponse([
                'jsonrpc' => '2.0',
                'error'   => [
                    'code'    => -32000,
                    'message' => 'INSUFFICIENT_SCOPE',
                    'data'    => [
                        'required' => $requiredScope,
                        'granted'  => $token->scopes,
                    ],
                ],
                'id' => null,
            ], 403);
        }

        $request->attributes->set('mcp.token', $token);

        // Existing internal tool implementations (TransferTool, AccountBalanceTool,
        // RampStartTool, …) call Auth::user() with no guard argument — that
        // resolves the *default* guard, which is `web` (session) and returns null
        // under a stateless bearer-token request. Switch the default to `api` for
        // the remainder of this request so those tools see the authenticated user
        // without each having to know about the MCP-specific guard.
        Auth::shouldUse('api');

        return $next($request);
    }

    /**
     * The stored Passport token behind what the guard attached to the user.
     */
    private function storedToken(mixed $accessToken): ?Token
    {
        if ($accessToken instanceof Token) {
            return $accessToken;
        }

        if (! $accessToken instanceof AccessToken) {
            return null;
        }

        $id = $accessToken->oauth_access_token_id ?? null;
        if (! is_string($id) || $id === '') {
            return null;
        }

        $token = Passport::token()->newQuery()->find($id);

        return $token instanceof Token ? $token : null;
    }

    private function unauthenticated(): JsonResponse
    {
        $resourceMetadata = rtrim((string) config('mcp.resource_uri'), '/') . '/.well-known/oauth-protected-resource';
        // Strip header-injection / quote-break characters in case MCP_RESOURCE_URI
        // is operator-misconfigured. RFC 9728 examples are bare https URLs anyway.
        $resourceMetadata = str_replace(['"', "\r", "\n"], '', $resourceMetadata);

        $response = new JsonResponse([
            'jsonrpc' => '2.0',
            'error'   => [
                'code'    => -32001,
                'message' => 'UNAUTHENTICATED',
            ],
            'id' => null,
        ], 401);

        $response->headers->set('WWW-Authenticate', 'Bearer resource_metadata="' . $resourceMetadata . '"');

        return $response;
    }
}
