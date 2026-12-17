<?php

namespace PanKrok\ShoperAppstoreBundle\Error;

use PanKrok\ShoperAppstoreBundle\Exception\CodedExceptionInterface;
use PanKrok\ShoperAppstoreBundle\Exception\InvalidRefreshTokenException;
use PanKrok\ShoperAppstoreBundle\Exception\InvalidWebhookChecksumException;
use PanKrok\ShoperAppstoreBundle\Exception\ShoperApiException;
use PanKrok\ShoperAppstoreBundle\Exception\ShopNotConnectedException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Catalogue of error codes shown to merchants instead of technical details.
 * The full list with causes and fixes is in docs/ERRORS.md.
 */
final class ErrorCode
{
    // 1xx - shop connection
    public const SHOP_NOT_FOUND         = 'SA-101';
    public const SHOP_NOT_CONNECTED     = 'SA-102';
    public const INVALID_HASH           = 'SA-103';
    public const REFRESH_TOKEN_REJECTED = 'SA-104';

    // 2xx - Shoper REST API
    public const API_REJECTED           = 'SA-200';
    public const API_UNAUTHORIZED       = 'SA-201';
    public const API_PAYMENT_REQUIRED   = 'SA-202';
    public const API_FORBIDDEN          = 'SA-203';
    public const API_NOT_FOUND          = 'SA-204';
    public const API_LOCKED             = 'SA-205';
    public const API_RATE_LIMIT         = 'SA-206';
    public const API_UNAVAILABLE        = 'SA-207';
    public const API_NETWORK            = 'SA-208';
    public const INVALID_RESPONSE       = 'SA-209';

    // 3xx - messages sent by Shoper (billing, webhooks)
    public const BILLING_INVALID_HASH   = 'SA-301';
    public const BILLING_INVALID_ACTION = 'SA-302';
    public const WEBHOOK_INVALID        = 'SA-303';
    public const BILLING_NOT_CONFIGURED = 'SA-304';
    public const BILLING_UNKNOWN_ACTION = 'SA-305';

    // 500 - anything else (SA-4xx = HTTP status of the application's own HttpException)
    public const UNEXPECTED             = 'SA-500';

    /** Codes the merchant can fix by reinstalling the application. */
    public const REINSTALL_REQUIRED = [self::SHOP_NOT_FOUND, self::SHOP_NOT_CONNECTED, self::REFRESH_TOKEN_REJECTED];

    private const DESCRIPTIONS = [
        self::SHOP_NOT_FOUND         => 'Shop not found in the database (application not installed or install message failed).',
        self::SHOP_NOT_CONNECTED     => 'Shop has no OAuth token (uninstalled or install message failed).',
        self::INVALID_HASH           => 'Invalid or missing HMAC hash of the panel request.',
        self::REFRESH_TOKEN_REJECTED => 'Shoper rejected the refresh token; the application has to be reinstalled.',
        self::API_REJECTED           => 'Shoper API rejected the request (400 or other 4xx).',
        self::API_UNAUTHORIZED       => 'Shoper API: 401 authentication error (token invalid even after refresh).',
        self::API_PAYMENT_REQUIRED   => 'Shoper API: 402 payment required.',
        self::API_FORBIDDEN          => 'Shoper API: 403 missing permission (scope) for the resource.',
        self::API_NOT_FOUND          => 'Shoper API: 404 object does not exist.',
        self::API_LOCKED             => 'Shoper API: 409 object locked by another administrator.',
        self::API_RATE_LIMIT         => 'Shoper API: 429 request limit exceeded after retries.',
        self::API_UNAVAILABLE        => 'Shoper API: 5xx server error or service unavailable.',
        self::API_NETWORK            => 'Network error or timeout when calling the shop.',
        self::INVALID_RESPONSE       => 'Shoper returned an invalid (non-JSON) response.',
        self::BILLING_INVALID_HASH   => 'Billing message with invalid or missing hash.',
        self::BILLING_INVALID_ACTION => 'Billing message without a valid "action".',
        self::WEBHOOK_INVALID        => 'Webhook with invalid signature or missing headers.',
        self::BILLING_NOT_CONFIGURED => 'appstoreSecret is not configured, billing messages cannot be verified.',
        self::BILLING_UNKNOWN_ACTION => 'Billing message with an unknown action (acknowledged with 200).',
        self::UNEXPECTED             => 'Unexpected application error.',
    ];

    private function __construct()
    {
    }

    public static function fromThrowable(\Throwable $e): string
    {
        if ($e instanceof CodedExceptionInterface) {
            return $e->getErrorCode();
        }

        if ($e instanceof ShopNotConnectedException) {
            return 'shop_not_found' === $e->getShoperError() ? self::SHOP_NOT_FOUND : self::SHOP_NOT_CONNECTED;
        }

        if ($e instanceof InvalidRefreshTokenException) {
            return self::REFRESH_TOKEN_REJECTED;
        }

        if ($e instanceof ShoperApiException) {
            if ('invalid_token_response' === $e->getShoperError()) {
                return self::INVALID_RESPONSE;
            }

            return match (true) {
                401 === $e->getStatusCode() => self::API_UNAUTHORIZED,
                402 === $e->getStatusCode() => self::API_PAYMENT_REQUIRED,
                403 === $e->getStatusCode() => self::API_FORBIDDEN,
                404 === $e->getStatusCode() => self::API_NOT_FOUND,
                409 === $e->getStatusCode() => self::API_LOCKED,
                429 === $e->getStatusCode() => self::API_RATE_LIMIT,
                $e->getStatusCode() >= 500  => self::API_UNAVAILABLE,
                default                     => self::API_REJECTED,
            };
        }

        if ($e instanceof TransportExceptionInterface) {
            return self::API_NETWORK;
        }

        if ($e instanceof InvalidWebhookChecksumException) {
            return self::WEBHOOK_INVALID;
        }

        if ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500) {
            return 'SA-' . $e->getStatusCode();
        }

        return self::UNEXPECTED;
    }

    /**
     * HTTP status for exceptions that do not carry one (non-HttpException).
     */
    public static function httpStatus(string $code): int
    {
        return match ($code) {
            self::INVALID_HASH, self::WEBHOOK_INVALID => 403,
            self::API_NETWORK, self::INVALID_RESPONSE => 502,
            default => 500,
        };
    }

    public static function describe(string $code): ?string
    {
        return self::DESCRIPTIONS[$code] ?? null;
    }

    /**
     * @return array<string, string> code => description
     */
    public static function all(): array
    {
        return self::DESCRIPTIONS;
    }

    /**
     * Short reference id ("7F3K-92QD") logged with the exception and shown to the merchant.
     */
    public static function newReference(): string
    {
        $raw = strtoupper(bin2hex(random_bytes(4)));

        return substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
    }
}
