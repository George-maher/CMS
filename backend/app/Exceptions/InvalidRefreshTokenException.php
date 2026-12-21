<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a refresh token cannot be rotated for any reason: unknown value,
 * expired session/token, revoked session, or detected reuse.
 *
 * The outward response is deliberately identical for all of those cases. The
 * caller never learns whether the token was unknown, expired, or a reused
 * token that triggered session revocation.
 */
class InvalidRefreshTokenException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('auth.invalid_refresh_token'));
    }
}
