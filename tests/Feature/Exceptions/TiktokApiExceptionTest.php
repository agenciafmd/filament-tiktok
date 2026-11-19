<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Tests\Feature\Exceptions;

use Agenciafmd\Tiktok\Exceptions\TiktokApiException;
use Tests\TestCase;

pest()->extend(TestCase::class);

it('flags the errors that require the client to authorize the app again', function (string $errorCode, bool $isTokenError): void {
    expect(new TiktokApiException($errorCode)->isTokenError())->toBe($isTokenError);
})->with([
    'invalid access token' => ['access_token_invalid', true],
    'scope not authorized' => ['scope_not_authorized', true],
    'scope permission missed' => ['scope_permission_missed', true],
    'invalid or revoked refresh token' => ['invalid_grant', true],
    'expired connection' => ['reconnection_required', true],
    'rate limit' => ['rate_limit_exceeded', false],
    'internal error' => ['internal_error', false],
    'invalid client' => ['invalid_client', false],
    'connection error' => ['connection_error', false],
]);
