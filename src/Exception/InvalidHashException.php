<?php

namespace PanKrok\ShoperAppstoreBundle\Exception;

use PanKrok\ShoperAppstoreBundle\Error\ErrorCode;

/**
 * The HMAC "hash" of the Shoper panel request is missing or wrong.
 * Extends \Exception with the same message as before ("Invalid hash").
 */
class InvalidHashException extends \Exception implements CodedExceptionInterface
{
    public function __construct(string $message = 'Invalid hash', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function getErrorCode(): string
    {
        return ErrorCode::INVALID_HASH;
    }
}
