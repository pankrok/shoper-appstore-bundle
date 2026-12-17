<?php

namespace PanKrok\ShoperAppstoreBundle\Controller\API\Client;

use PanKrok\ShoperAppstoreBundle\Controller\HttpClient;
use PanKrok\ShoperAppstoreBundle\Exception\ShoperApiException;
use PanKrok\ShoperAppstoreBundle\Model\ResponseModel;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class Bearer implements BearerInterface
{
    public const DEFAULT_MAX_RETRIES = 3;
    public const DEFAULT_TIMEOUT = 30.0;
    public const DEFAULT_MAX_DURATION = 120.0;
    /** Upper bound for a single wait (Retry-After or backoff), in seconds. */
    public const MAX_RETRY_DELAY = 60;
    /** Transient statuses retried for idempotent requests (besides 429). */
    public const RETRY_STATUS_CODES = [408, 500, 502, 503, 504];
    protected const IDEMPOTENT_METHODS = ['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS'];

    protected HttpClientInterface $client;
    protected array $options = [];
    protected string $entrypoint;
    protected ?string $token = null;
    protected ?string $refreshToken = null;
    protected ?int $expired = null;
    protected ?ResponseInterface $response = null;

    /** Number of automatic retries after a 429 "Too many requests" response. */
    protected int $maxRetries;
    /** Wait before sending when the leaky bucket reported by the API is full. */
    protected bool $throttle;
    /** Retry idempotent requests after 5xx/408 and network errors (exponential backoff). */
    protected bool $retryServerErrors;
    /** Idle timeout and total time limit per request, in seconds (0 = no total limit). */
    protected float $timeout;
    protected float $maxDuration;

    /** @var callable(int): void */
    protected $sleeper;
    /** @var callable(array): void|null */
    protected $onTokenRefreshed = null;

    // Leaky-bucket state from the most recent response (X-SHOP-API-* headers).
    protected ?int $apiCalls = null;
    protected ?int $apiLimit = null;
    protected ?int $apiBandwidth = null;
    protected float $lastResponseAt = 0.0;

    public function __construct(array $options = [])
    {
        $this->options    = $options['options'] ?? [];
        $this->entrypoint = $options['entrypoint'] ?? '';
        $this->client     = new HttpClient();

        $rateLimit        = $this->options['rateLimit'] ?? [];
        $this->maxRetries = max(0, (int) ($rateLimit['maxRetries'] ?? self::DEFAULT_MAX_RETRIES));
        $this->throttle   = (bool) ($rateLimit['throttle'] ?? true);
        $this->retryServerErrors = (bool) ($rateLimit['retryServerErrors'] ?? true);

        $http              = $this->options['http'] ?? [];
        $this->timeout     = max(0.0, (float) ($http['timeout'] ?? self::DEFAULT_TIMEOUT));
        $this->maxDuration = max(0.0, (float) ($http['maxDuration'] ?? self::DEFAULT_MAX_DURATION));
        $this->sleeper    = static fn(int $seconds) => sleep($seconds);
    }

    public function setHttpClient(HttpClientInterface $client): void
    {
        $this->client = $client;
    }

    public function getHttpClient(): HttpClientInterface
    {
        return $this->client;
    }

    public function setHttpClientOptions(array $options): void
    {
        $this->client = $this->client->withOptions($options);
    }

    /**
     * Sends a request to /webapi/rest/<url>.
     *
     * - waits before sending if the previous response reported a full leaky bucket,
     * - retries after 429 honouring Retry-After (up to maxRetries),
     * - retries idempotent requests (GET/PUT/DELETE) after 408/5xx and network errors
     *   with exponential backoff (POST is never repeated, it could create duplicates),
     * - on 401 refreshes the OAuth token once (if the adapter supports it) and retries.
     *
     * @throws ShoperApiException on any non-200 response that could not be recovered
     * @throws TransportExceptionInterface on network errors that could not be recovered
     */
    public function request($request, $bulk = false): ResponseModel
    {
        $url       = $this->entrypoint . '/webapi/rest/' . $request['url'];
        $options   = $request['options'] ?? [];
        $method    = strtoupper($request['method']);
        $retryable = $this->retryServerErrors && in_array($method, self::IDEMPOTENT_METHODS, true);
        $attempt   = 0;
        $refreshed = false;

        $options['timeout'] ??= $this->timeout;
        if ($this->maxDuration > 0) {
            $options['max_duration'] ??= $this->maxDuration;
        }

        while (true) {
            $this->throttleIfNeeded();

            $options['auth_bearer'] = $this->getToken();

            try {
                $this->response = $this->client->request($request['method'], $url, $options);
                $status         = $this->response->getStatusCode();
            } catch (TransportExceptionInterface $e) {
                if ($retryable && $attempt < $this->maxRetries) {
                    ++$attempt;
                    ($this->sleeper)($this->backoffSeconds($attempt));
                    continue;
                }
                throw $e;
            }

            $headers = $this->response->getHeaders(false);
            $this->rememberRateLimit($headers);

            if (200 === $status) {
                return new ResponseModel($status, $headers, $this->response->getContent(false));
            }

            if (429 === $status && $attempt < $this->maxRetries) {
                ++$attempt;
                ($this->sleeper)($this->retryAfterSeconds($headers));
                continue;
            }

            if ($retryable && in_array($status, self::RETRY_STATUS_CODES, true) && $attempt < $this->maxRetries) {
                ++$attempt;
                ($this->sleeper)(isset($headers['retry-after'][0]) ? $this->retryAfterSeconds($headers) : $this->backoffSeconds($attempt));
                continue;
            }

            if (401 === $status && !$refreshed && $this->tryRefreshToken()) {
                $refreshed = true;
                continue;
            }

            throw ShoperApiException::fromResponse($status, $this->response->getContent(false));
        }
    }

    /**
     * Called after an automatic token refresh with the raw token payload
     * (access_token, refresh_token, expires_in). Use it to persist the new token.
     */
    public function setOnTokenRefreshed(?callable $callback): void
    {
        $this->onTokenRefreshed = $callback;
    }

    /**
     * Replaces the sleep implementation (seconds). Useful in tests and async runtimes.
     */
    public function setSleeper(callable $sleeper): void
    {
        $this->sleeper = $sleeper;
    }

    public function setMaxRetries(int $maxRetries): void
    {
        $this->maxRetries = max(0, $maxRetries);
    }

    public function setThrottle(bool $throttle): void
    {
        $this->throttle = $throttle;
    }

    public function setRetryServerErrors(bool $retry): void
    {
        $this->retryServerErrors = $retry;
    }

    /**
     * @param float $timeout     idle timeout in seconds
     * @param float $maxDuration total time limit in seconds, 0 = none
     */
    public function setTimeouts(float $timeout, float $maxDuration = 0.0): void
    {
        $this->timeout     = max(0.0, $timeout);
        $this->maxDuration = max(0.0, $maxDuration);
    }

    /**
     * Last known X-SHOP-API-CALLS / -LIMIT / -BANDWIDTH values.
     *
     * @return array{calls: ?int, limit: ?int, bandwidth: ?int}
     */
    public function getRateLimitState(): array
    {
        return ['calls' => $this->apiCalls, 'limit' => $this->apiLimit, 'bandwidth' => $this->apiBandwidth];
    }

    /**
     * Adapters able to obtain a new access token override this and return true on success.
     */
    protected function tryRefreshToken(): bool
    {
        return false;
    }

    protected function notifyTokenRefreshed(array $tokenData): void
    {
        if (null !== $this->onTokenRefreshed) {
            ($this->onTokenRefreshed)($tokenData);
        }
    }

    protected function rememberRateLimit(array $headers): void
    {
        $this->apiCalls       = isset($headers['x-shop-api-calls'][0]) ? (int) $headers['x-shop-api-calls'][0] : null;
        $this->apiLimit       = isset($headers['x-shop-api-limit'][0]) ? (int) $headers['x-shop-api-limit'][0] : null;
        $this->apiBandwidth   = isset($headers['x-shop-api-bandwidth'][0]) ? (int) $headers['x-shop-api-bandwidth'][0] : null;
        $this->lastResponseAt = microtime(true);
    }

    /**
     * Leaky bucket: "calls" drains by "bandwidth" every second. Estimate the current
     * level and wait just long enough for one more call to fit under "limit".
     */
    protected function throttleIfNeeded(): void
    {
        if (!$this->throttle || null === $this->apiCalls || null === $this->apiLimit) {
            return;
        }

        $bandwidth = max(1, $this->apiBandwidth ?? 1);
        $elapsed   = microtime(true) - $this->lastResponseAt;
        $estimate  = max(0.0, $this->apiCalls - $bandwidth * $elapsed);

        if ($estimate + 1 > $this->apiLimit) {
            $wait = (int) ceil(($estimate + 1 - $this->apiLimit) / $bandwidth);
            ($this->sleeper)(max(1, $wait));
            $this->apiCalls = max(0, $this->apiLimit - 1);
            $this->lastResponseAt = microtime(true);
        }
    }

    /**
     * Retry-After as seconds or an HTTP date; at least 1 s, at most MAX_RETRY_DELAY.
     */
    protected function retryAfterSeconds(array $headers): int
    {
        $value   = trim((string) ($headers['retry-after'][0] ?? ''));
        $seconds = 1;

        if ('' !== $value && is_numeric($value)) {
            $seconds = (int) ceil((float) $value);
        } elseif ('' !== $value && false !== ($at = strtotime($value))) {
            $seconds = $at - time();
        }

        return min(self::MAX_RETRY_DELAY, max(1, $seconds));
    }

    /**
     * Exponential backoff for transient errors: 1, 2, 4, 8 ... seconds (capped).
     */
    protected function backoffSeconds(int $attempt): int
    {
        return min(self::MAX_RETRY_DELAY, 2 ** max(0, $attempt - 1));
    }

    public function getResponse(): ResponseInterface
    {
        return $this->response;
    }

    public function setToken(string $token): void
    {
        $this->token = $token;
    }

    public function getToken(): ?string
    {
        return $this->token;
    }

    public function setRefreshToken(string $refreshToken): void
    {
        $this->refreshToken = $refreshToken;
    }

    public function getRefreshToken(): ?string
    {
        return $this->refreshToken;
    }

    public function isExpired(): bool
    {
        return $this->expired < time();
    }

    public function isExpiredFromTimestamp(int $timestamp): bool
    {
        return $this->expired < $timestamp;
    }

    public function setExpired(int $time): void
    {
        $this->expired = $time;
    }

    public function getExpired(): ?int
    {
        return $this->expired;
    }
}
