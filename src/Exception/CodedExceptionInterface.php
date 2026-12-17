<?php

namespace PanKrok\ShoperAppstoreBundle\Exception;

/**
 * An exception that carries its own error code (e.g. "SA-103", or "NP-201" in an app).
 *
 * The code is shown to the merchant on the error page together with a reference id,
 * and logged with the full exception, so a screenshot is enough to find the cause.
 * Implement it in application exceptions to give them their own codes.
 */
interface CodedExceptionInterface extends \Throwable
{
    public function getErrorCode(): string;
}
