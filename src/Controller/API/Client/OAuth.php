<?php

namespace PanKrok\ShoperAppstoreBundle\Controller\API\Client;

use PanKrok\ShoperAppstoreBundle\Exception\InvalidRefreshTokenException;
use PanKrok\ShoperAppstoreBundle\Exception\ShoperApiException;
use Symfony\Contracts\HttpClient\ResponseInterface;

class OAuth extends Bearer
{
    protected const OAUTH_URL = '/webapi/rest/oauth/token?grant_type=authorization_code';
    protected const OAUTH_REFRESH = '/webapi/rest/oauth/token?grant_type=refresh_token';

    /** Shoper default token lifetime when expires_in is missing (90 days). */
    public const DEFAULT_EXPIRES_IN = 7776000;

    public function auth(string $code): ResponseInterface
    {
        return $this->tokenRequest(self::OAUTH_URL, ['code' => $code]);
    }

    /**
     * @throws InvalidRefreshTokenException when Shoper rejects the refresh token (400/401);
     *                                      the merchant has to reinstall the application
     * @throws ShoperApiException           on other errors (e.g. 5xx), worth retrying later
     */
    public function refresh(): ResponseInterface
    {
        if (null === $this->getRefreshToken()) {
            throw new \LogicException('Cannot refresh: no refresh token set on the OAuth client.');
        }

        try {
            return $this->tokenRequest(self::OAUTH_REFRESH, ['refresh_token' => $this->getRefreshToken()]);
        } catch (ShoperApiException $e) {
            if (in_array($e->getStatusCode(), [400, 401], true)) {
                throw InvalidRefreshTokenException::fromApiException($e);
            }
            throw $e;
        }
    }

    /** @var callable|null Replaces the built-in 401 refresh, see setTokenRefresher(). */
    protected $tokenRefresher = null;

    /**
     * Delegates 401 recovery to the owner of the token (ApiController), which refreshes
     * it under a database lock. Without it two processes holding the same refresh token
     * (CRON + panel) could refresh at the same time and one of them would lose.
     * The callable must leave the client with a valid token and return true on success.
     */
    public function setTokenRefresher(?callable $refresher): void
    {
        $this->tokenRefresher = $refresher;
    }

    /**
     * Automatic recovery from 401: refresh the token and notify the owner so it can be persisted.
     */
    protected function tryRefreshToken(): bool
    {
        if (null !== $this->tokenRefresher) {
            return (bool) ($this->tokenRefresher)();
        }

        if (null === $this->getRefreshToken()) {
            return false;
        }

        $this->notifyTokenRefreshed($this->refresh()->toArray());

        return true;
    }

    private function tokenRequest(string $path, array $body): ResponseInterface
    {
        $response = $this->client->request('POST', $this->entrypoint . $path, [
            'timeout'    => $this->timeout,
            'auth_basic' => [
                'username' => $this->options['appId'],
                'password' => $this->options['appSecret'],
            ],
            'body' => $body,
        ]);

        if (200 !== $response->getStatusCode()) {
            throw ShoperApiException::fromResponse($response->getStatusCode(), $response->getContent(false));
        }

        $token = $response->toArray();
        if (empty($token['access_token'])) {
            throw new ShoperApiException(502, 'invalid_token_response', 'OAuth token endpoint returned no access_token', $response->getContent(false));
        }

        $this->setToken($token['access_token']);
        if (isset($token['refresh_token'])) {
            $this->setRefreshToken($token['refresh_token']);
        }
        $this->setExpired(time() + (int) ($token['expires_in'] ?? self::DEFAULT_EXPIRES_IN));

        return $response;
    }
}
