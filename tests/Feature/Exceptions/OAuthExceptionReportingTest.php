<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use League\OAuth2\Server\Exception\OAuthServerException;

// Passport's token guard reports every bearer token it cannot accept (expired,
// revoked or made up) before it answers 401. That is the client's problem, so
// it must not fill the error log. OAuth failures on our side stay reported.
it('does not report an OAuth refusal of the client token', function (): void {
    expect(app(ExceptionHandler::class)->shouldReport(OAuthServerException::accessDenied('Access token has been revoked')))
        ->toBeFalse();
});

it('still reports an OAuth server error', function (): void {
    expect(app(ExceptionHandler::class)->shouldReport(OAuthServerException::serverError('key file missing')))
        ->toBeTrue();
});
