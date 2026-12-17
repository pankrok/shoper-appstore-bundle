<?php

namespace PanKrok\ShoperAppstoreBundle\Exception;

/**
 * Shoper rejected the refresh token (revoked, already used or expired).
 *
 * The shop cannot be reached any more until the merchant reinstalls the application
 * (a new authorization code is needed). Extends ShoperApiException, so existing
 * catch blocks keep working.
 */
class InvalidRefreshTokenException extends ShoperApiException
{
    public static function fromApiException(ShoperApiException $e): self
    {
        return new self(
            $e->getStatusCode(),
            $e->getShoperError(),
            $e->getShoperErrorDescription(),
            $e->getRawResponse(),
            $e
        );
    }
}
