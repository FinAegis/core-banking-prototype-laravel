<?php

namespace App\Http\Controllers\Api\Auth;

use App\Domain\Auth\Exceptions\PrivyJwtException;
use App\Domain\Auth\Services\ErasedPrivyIdentities;
use App\Domain\Auth\Services\PrivyAccountLinker;
use App\Domain\Auth\Services\PrivyJwtVerifier;
use App\Domain\Mobile\Services\BiometricJWTService;
use App\Domain\User\Exceptions\RegistrationNotAllowedException;
use App\Http\Controllers\Concerns\ProvisionsPersonalTeam;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RefuseBlockedAccounts;
use App\Models\User;
use App\Services\IpBlockingService;
use App\Traits\HasApiScopes;
use Carbon\Carbon;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use OpenApi\Attributes as OA;
use Throwable;

class LoginController extends Controller
{
    use HasApiScopes;
    use ProvisionsPersonalTeam;

    public function __construct(
        private readonly IpBlockingService $ipBlockingService,
        private readonly BiometricJWTService $biometricJWTService,
    ) {
    }

    /**
     * Login user and create token.
     *
     *
     * @throws ValidationException
     */
    #[OA\Post(
        path: '/api/auth/login',
        summary: 'Login user',
        description: 'Authenticate user with email and password to receive an access/refresh token pair',
        operationId: 'login',
        tags: ['Authentication'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['email', 'password'], properties: [
        new OA\Property(property: 'email', type: 'string', format: 'email', example: 'john@example.com'),
        new OA\Property(property: 'password', type: 'string', format: 'password', example: 'password123'),
        new OA\Property(property: 'device_name', type: 'string', example: 'iPhone 12', description: 'Optional device name for token'),
        ]))
    )]
    #[OA\Response(
        response: 200,
        description: 'Login successful',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'user', type: 'object', properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1),
        new OA\Property(property: 'name', type: 'string', example: 'John Doe'),
        new OA\Property(property: 'email', type: 'string', example: 'john@example.com'),
        new OA\Property(property: 'email_verified_at', type: 'string', nullable: true),
        ]),
        new OA\Property(property: 'access_token', type: 'string', example: '2|VVGVrIVokPBXkWLOi2yK13eHlQwQtQQONX5GCngZ...'),
        new OA\Property(property: 'refresh_token', type: 'string', example: '3|rEfReShToKeNhErE...'),
        new OA\Property(property: 'token_type', type: 'string', example: 'Bearer'),
        new OA\Property(property: 'expires_in', type: 'integer', nullable: true, example: 86400, description: 'Access token expiration time in seconds'),
        new OA\Property(property: 'refresh_expires_in', type: 'integer', nullable: true, example: 2592000, description: 'Refresh token expiration time in seconds'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 422,
        description: 'Invalid credentials',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'message', type: 'string', example: 'The provided credentials are incorrect.'),
        new OA\Property(property: 'errors', type: 'object', properties: [
        new OA\Property(property: 'email', type: 'array', items: new OA\Items(type: 'string', example: 'The provided credentials are incorrect.')),
        ]),
        ])
    )]
    #[OA\Response(
        response: 403,
        description: 'Password sign-in is turned off (AUTH_PASSWORD_LOGIN_ENABLED=false). Sign in with the Privy email code (POST /api/v1/auth/privy-login) instead. Active app-store reviewer accounts are exempt.',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: false),
        new OA\Property(property: 'error', type: 'object', properties: [
        new OA\Property(property: 'code', type: 'string', example: 'ERR_AUTH_008'),
        new OA\Property(property: 'message', type: 'string'),
        new OA\Property(property: 'reason', type: 'string', example: 'PASSWORD_LOGIN_DISABLED'),
        ]),
        ])
    )]
    public function login(Request $request): JsonResponse
    {
        $request->validate(
            [
                'email'              => 'required|email',
                'password'           => 'required',
                'device_name'        => 'string',
                'device_attestation' => ['nullable', 'string', 'max:4096'],
                'device_type'        => ['nullable', 'string', 'in:ios,android'],
            ]
        );

        // Check if IP is blocked
        $ip = $request->ip();
        if ($this->ipBlockingService->isBlocked($ip)) {
            $blockInfo = $this->ipBlockingService->getBlockInfo($ip);
            throw ValidationException::withMessages([
                'email' => ['Your IP address has been temporarily blocked. Please try again later.'],
            ]);
        }

        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            // Record failed attempt
            $this->ipBlockingService->recordFailedAttempt($ip, $request->email);

            throw ValidationException::withMessages(
                [
                    'email' => ['The provided credentials are incorrect.'],
                ]
            );
        }

        // Verify device attestation if provided and enabled
        if ($request->filled('device_attestation') && config('mobile.attestation.enabled')) {
            $verified = $this->biometricJWTService->verifyDeviceAttestationForUser(
                $user,
                $request->input('device_attestation'),
                $request->input('device_type', 'android')
            );
            if (! $verified) {
                return response()->json(['success' => false, 'message' => 'Device attestation failed'], 403);
            }
        }

        // Regenerate session to prevent session fixation attacks (only for web)
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        if ($user->isBlocked()) {
            return RefuseBlockedAccounts::refusal();
        }

        // Create access/refresh token pair
        $tokenPair = $this->createTokenPair($user, $request->device_name ?? 'web');

        // Check and enforce concurrent session limits
        $this->enforceSessionLimits($user);

        return response()->json(
            [
                'success' => true,
                'data'    => [
                    'user'               => $user,
                    'access_token'       => $tokenPair['access_token'],
                    'refresh_token'      => $tokenPair['refresh_token'],
                    'token_type'         => 'Bearer',
                    'expires_in'         => $tokenPair['expires_in'],
                    'refresh_expires_in' => $tokenPair['refresh_expires_in'],
                ],
            ]
        );
    }

    /**
     * Exchange a Privy session JWT for a Sanctum token.
     *
     * The mobile app authenticates with Privy (non-custodial wallet provider)
     * and forwards the resulting JWT here. We verify the signature against
     * Privy's JWKS, then PrivyAccountLinker finds the user by Privy user id,
     * links an existing account with the same email, or creates a new one.
     * We issue a standard Sanctum token so the rest of the API stack works
     * unchanged.
     */
    #[OA\Post(
        path: '/api/v1/auth/privy-login',
        summary: 'Exchange a Privy session JWT for a Sanctum token',
        description: 'Verifies the Privy-issued session JWT against Privy\'s JWKS and extracts the linked email (or fetches it from the Privy users API as fallback). A returning Privy identity signs in to its user. Otherwise an existing account with the same email (letter case ignored) is linked to the Privy identity and signs in like a returning user, unless it has confirmed two-factor authentication; if that account\'s email was never verified, its password, second factor, social sign-in, API tokens, OAuth grants, sessions, mobile devices and API keys are revoked first. Only when no account matches is a new user created, subject to the registration switch. Returns a Sanctum bearer token with read/write/delete abilities.',
        operationId: 'privyLogin',
        tags: ['Authentication'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['privy_token'], properties: [
        new OA\Property(property: 'privy_token', type: 'string', description: 'Privy-issued session JWT (RS256)', example: 'eyJhbGciOiJSUzI1NiIs...'),
        new OA\Property(property: 'name', type: 'string', nullable: true, description: 'Optional display name captured during signup. Used only for new-user creation; ignored on returning logins.', example: 'Jane Doe'),
        ]))
    )]
    #[OA\Response(
        response: 200,
        description: 'Privy login successful',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'user', type: 'object', properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1),
        new OA\Property(property: 'email', type: 'string', example: 'jane@example.com'),
        new OA\Property(property: 'privy_user_id', type: 'string', example: 'did:privy:cl9...'),
        ]),
        new OA\Property(property: 'token', type: 'string', example: '7|VVGVrIVokPBXkWLOi2yK...'),
        new OA\Property(property: 'token_type', type: 'string', example: 'Bearer'),
        new OA\Property(property: 'is_new_user', type: 'boolean', example: true, description: 'True on first login (user record was just created); false on returning logins, including the first Privy login that links an existing account.'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Invalid or expired Privy token (INVALID_PRIVY_TOKEN), or a token issued before its account was deleted (ACCOUNT_DELETED). After ACCOUNT_DELETED the app signs out of Privy; a new sign-in may open a new account.',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: false),
        new OA\Property(property: 'error', type: 'object', properties: [
        new OA\Property(property: 'code', type: 'string', example: 'INVALID_PRIVY_TOKEN'),
        new OA\Property(property: 'message', type: 'string', example: 'Privy JWT signature is invalid.'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 403,
        description: 'First login of a new Privy identity, with no existing account for its email, while API registration is closed (ERR_REG_001) or invite-only without an invitation for the Privy email (ERR_REG_002). Existing users, including accounts linked on this login, are not affected.',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: false),
        new OA\Property(property: 'error', type: 'object', properties: [
        new OA\Property(property: 'code', type: 'string', example: 'ERR_REG_001'),
        new OA\Property(property: 'message', type: 'string', example: 'New account registration is currently closed.'),
        new OA\Property(property: 'reason', type: 'string', example: 'REGISTRATION_CLOSED'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 409,
        description: 'The account with this email cannot be linked automatically (EMAIL_ALREADY_EXISTS): it is linked to a different Privy identity, or it has confirmed two-factor authentication. Any other account without a Privy identity is linked instead of refused.',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: false),
        new OA\Property(property: 'error', type: 'object', properties: [
        new OA\Property(property: 'code', type: 'string', example: 'EMAIL_ALREADY_EXISTS'),
        new OA\Property(property: 'message', type: 'string', example: 'An account with this email exists and cannot be linked automatically. Contact support.'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 422,
        description: 'Validation failed or no email linked to Privy account',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'message', type: 'string', example: 'The privy token field is required.'),
        new OA\Property(property: 'errors', type: 'object'),
        ])
    )]
    public function privyLogin(Request $request, PrivyJwtVerifier $verifier, PrivyAccountLinker $linker): JsonResponse
    {
        $validated = $request->validate([
            'privy_token' => ['required', 'string'],
            'name'        => ['nullable', 'string', 'max:120'],
            // IANA TZ name from Intl.DateTimeFormat().resolvedOptions().timeZone.
            // Drives server-side daily resets (spending limits, MCP grant
            // projections) so they match what the user sees in their wallet.
            // Backwards-compat: missing field is a no-op; unrecognised tz is
            // silently dropped rather than failing the login.
            'timezone' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $claims = $verifier->verify($validated['privy_token']);
        } catch (PrivyJwtException $e) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'INVALID_PRIVY_TOKEN',
                    'message' => $e->getMessage(),
                ],
            ], 401);
        }

        // A session from before the account was deleted cannot open a new
        // account. Older app builds kept such a session and signed in again
        // right after the deletion.
        if (ErasedPrivyIdentities::erasedSince($claims->privyUserId, $claims->issuedAt)) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ACCOUNT_DELETED',
                    'message' => 'This account was deleted. Sign in again to open a new account.',
                ],
            ], 401);
        }

        $email = $claims->email() ?? $verifier->fetchUserEmail($claims->privyUserId);
        if ($email === null) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'NO_EMAIL_LINKED',
                    'message' => 'Privy session is missing a linked email. Complete email verification in the app and try again.',
                ],
            ], 422);
        }

        $timezone = $this->resolveTimezone($validated['timezone'] ?? null);

        $name = is_string($validated['name'] ?? null) ? (string) $validated['name'] : null;

        // Returning identity, then an existing account with this email
        // (linked), then a new account. Only a new account goes through
        // REGISTRATION_API_ENABLED / REGISTRATION_API_INVITE_ONLY.
        try {
            $user = $linker->resolve($claims->privyUserId, $email, PrivyAccountLinker::FLOW_MOBILE, $name, $timezone);
        } catch (RegistrationNotAllowedException $e) {
            return $e->toResponse();
        }

        if (! $user instanceof User) {
            // The account with this email cannot be linked automatically: it
            // is linked to a different Privy identity or has confirmed
            // two-factor authentication. Surface a clear conflict so mobile
            // can prompt the user.
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'EMAIL_ALREADY_EXISTS',
                    'message' => 'An account with this email exists and cannot be linked automatically. Contact support.',
                ],
            ], 409);
        }

        // An operator blocked this account (user:block): no new token.
        if ($user->isBlocked()) {
            return RefuseBlockedAccounts::refusal();
        }

        if (! $user->wasRecentlyCreated && $timezone !== null && $user->timezone !== $timezone) {
            // Returning user with a new device tz — update silently. The user
            // explicitly setting tz from the profile screen takes precedence
            // until they sign in from a device with a different tz.
            $user->forceFill(['timezone' => $timezone])->save();
        }

        // Cross-client account merging means a mobile-created user can later
        // sign in on the web, where every team-aware Blade view dereferences
        // currentTeam. Provision on every login (not just signup) so users
        // created before team provisioning existed are healed too.
        $this->ensurePersonalTeam($user);

        $user->recordLogin();
        $token = $user->createToken('privy', ['read', 'write', 'delete'])->plainTextToken;

        return response()->json([
            'success' => true,
            'data'    => [
                'user'        => $user,
                'token'       => $token,
                'token_type'  => 'Bearer',
                'is_new_user' => $user->wasRecentlyCreated,
            ],
        ]);
    }

    /**
     * Validate the IANA timezone string (silently drops anything PHP doesn't
     * recognise). Returns null for empty or invalid input — callers treat
     * null as "no update" which preserves the existing column value.
     */
    private function resolveTimezone(?string $candidate): ?string
    {
        if (! is_string($candidate) || $candidate === '') {
            return null;
        }
        try {
            new DateTimeZone($candidate);

            return $candidate;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Logout user and revoke tokens.
     */
    #[OA\Post(
        path: '/api/auth/logout',
        summary: 'Logout user',
        description: 'Logout the authenticated user and revoke all their tokens',
        operationId: 'logout',
        tags: ['Authentication'],
        security: [['bearerAuth' => []]]
    )]
    #[OA\Response(
        response: 200,
        description: 'Logout successful',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'message', type: 'string', example: 'Logged out successfully'),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'message', type: 'string', example: 'Unauthenticated'),
        ])
    )]
    public function logout(Request $request): JsonResponse
    {
        // Revoke all tokens for the user
        $request->user()->tokens()->delete();

        // Invalidate session (only for web)
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => 'Logged out successfully']);
    }

    /**
     * Refresh the access token using a refresh token.
     *
     * Accepts a refresh token (via body or Authorization header), validates it,
     * revokes the old token pair, and issues a new access/refresh pair.
     */
    #[OA\Post(
        path: '/api/auth/refresh',
        summary: 'Refresh access token',
        description: 'Uses a refresh token to obtain a new access/refresh token pair. Does not require auth:sanctum middleware.',
        operationId: 'refreshToken',
        tags: ['Authentication'],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(properties: [
        new OA\Property(property: 'refresh_token', type: 'string', example: '2|xyz...', description: 'Refresh token (alternatively send via Authorization: Bearer header)'),
        ]))
    )]
    #[OA\Response(
        response: 200,
        description: 'Token refreshed successfully',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'access_token', type: 'string', example: '3|newTokenHere...'),
        new OA\Property(property: 'refresh_token', type: 'string', example: '4|newRefreshHere...'),
        new OA\Property(property: 'token_type', type: 'string', example: 'Bearer'),
        new OA\Property(property: 'expires_in', type: 'integer', nullable: true, example: 86400, description: 'Access token expiration time in seconds'),
        new OA\Property(property: 'refresh_expires_in', type: 'integer', nullable: true, example: 2592000, description: 'Refresh token expiration time in seconds'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Invalid or expired refresh token',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: false),
        new OA\Property(property: 'message', type: 'string', example: 'Invalid or expired refresh token.'),
        ])
    )]
    public function refresh(Request $request): JsonResponse
    {
        // Extract refresh token from body or Authorization header
        $rawToken = $request->input('refresh_token');
        if (! $rawToken) {
            $rawToken = $request->bearerToken();
        }

        if (! $rawToken) {
            return response()->json([
                'success' => false,
                'message' => 'Refresh token is required.',
            ], 401);
        }

        // Look up the token in the database
        $accessToken = PersonalAccessToken::findToken($rawToken);

        if (! $accessToken) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired refresh token.',
            ], 401);
        }

        // Verify it has the 'refresh' ability
        if (! $accessToken->can('refresh')) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired refresh token.',
            ], 401);
        }

        // Check expiration
        if ($accessToken->expires_at && Carbon::now()->greaterThan($accessToken->expires_at)) {
            $accessToken->delete();

            return response()->json([
                'success' => false,
                'message' => 'Refresh token has expired.',
            ], 401);
        }

        /** @var User $user */
        $user = $accessToken->tokenable;

        // Derive the base token name (strip '-refresh' suffix)
        $refreshTokenName = $accessToken->name;
        $baseName = str_ends_with($refreshTokenName, '-refresh')
            ? substr($refreshTokenName, 0, -8)
            : $refreshTokenName;

        if ($user->isBlocked()) {
            return RefuseBlockedAccounts::refusal();
        }

        // Revoke the old token pair
        $this->revokeTokenPairByName($user, $baseName);

        // Issue a new token pair
        $tokenPair = $this->createTokenPair($user, $baseName);

        return response()->json(
            [
                'success' => true,
                'data'    => [
                    'access_token'       => $tokenPair['access_token'],
                    'refresh_token'      => $tokenPair['refresh_token'],
                    'token_type'         => 'Bearer',
                    'expires_in'         => $tokenPair['expires_in'],
                    'refresh_expires_in' => $tokenPair['refresh_expires_in'],
                ],
            ]
        );
    }

    /**
     * Logout from all devices by revoking all tokens.
     */
    #[OA\Post(
        path: '/api/auth/logout-all',
        summary: 'Logout from all devices',
        description: 'Revokes all tokens for the authenticated user across all devices',
        operationId: 'logoutAll',
        tags: ['Authentication'],
        security: [['bearerAuth' => []]]
    )]
    #[OA\Response(
        response: 200,
        description: 'All sessions terminated',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'message', type: 'string', example: 'All sessions terminated successfully'),
        new OA\Property(property: 'revoked_count', type: 'integer', example: 3),
        ]),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'message', type: 'string', example: 'Unauthenticated'),
        ])
    )]
    public function logoutAll(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $revokedCount = $user->tokens()->count();

        // Revoke all tokens for the user
        $user->tokens()->delete();

        // Invalidate session (only for web)
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'message'       => 'All sessions terminated successfully',
                'revoked_count' => $revokedCount,
            ],
        ]);
    }

    /**
     * Get current user.
     */
    #[OA\Get(
        path: '/api/auth/user',
        summary: 'Get current user',
        description: 'Get the authenticated user\'s information',
        operationId: 'getUser',
        tags: ['Authentication'],
        security: [['bearerAuth' => []]]
    )]
    #[OA\Response(
        response: 200,
        description: 'User information retrieved successfully',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: 'object', properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1),
        new OA\Property(property: 'name', type: 'string', example: 'John Doe'),
        new OA\Property(property: 'email', type: 'string', format: 'email', example: 'john@example.com'),
        new OA\Property(property: 'email_verified_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
        ]),
        ])
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthenticated',
        content: new OA\JsonContent(properties: [
        new OA\Property(property: 'message', type: 'string', example: 'Unauthenticated'),
        ])
    )]
    public function user(Request $request): JsonResponse
    {
        return response()->json(
            [
                'success' => true,
                'data'    => $request->user(),
            ]
        );
    }

    /**
     * Enforce concurrent session limits by removing oldest access tokens.
     *
     * Refresh tokens (abilities = ['refresh']) are excluded from the count
     * since they are not active sessions.
     */
    private function enforceSessionLimits(User $user): void
    {
        $maxSessions = config('auth.max_concurrent_sessions', 5);

        // Count only access tokens (exclude refresh tokens)
        $accessTokenCount = $user->tokens()
            ->where('abilities', '!=', '["refresh"]')
            ->count();

        if ($accessTokenCount > $maxSessions) {
            $tokensToDelete = $accessTokenCount - $maxSessions;
            $user->tokens()
                ->where('abilities', '!=', '["refresh"]')
                ->orderBy('created_at', 'asc')
                ->orderBy('id', 'asc') // two sign-ins within one second
                ->limit($tokensToDelete)
                ->delete();
        }
    }

    /**
     * Revoke both access and refresh tokens for a given base name.
     */
    private function revokeTokenPairByName(User $user, string $baseName): void
    {
        $user->tokens()
            ->whereIn('name', [$baseName, $baseName . '-refresh'])
            ->delete();
    }
}
