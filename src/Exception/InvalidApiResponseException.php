<?php

namespace PanKrok\ShoperAppstoreBundle\Exception;

use PanKrok\ShoperAppstoreBundle\Error\ErrorCode;

/**
 * Shoper returned a body that is not valid JSON. Extends \RuntimeException as before.
 */
class InvalidApiResponseException extends \RuntimeException implements CodedExceptionInterface
{
    public function getErrorCode(): string
    {
        return ErrorCode::INVALID_RESPONSE;
    }
}
