<?php

namespace PanKrok\ShoperAppstoreBundle\Controller;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PanKrok\ShoperAppstoreBundle\Controller\API\Client;
use PanKrok\ShoperAppstoreBundle\Controller\API\Client\BearerInterface;
use PanKrok\ShoperAppstoreBundle\Controller\API\Client\OAuth;
use PanKrok\ShoperAppstoreBundle\Entity\AccessTokens;
use PanKrok\ShoperAppstoreBundle\Entity\Shops;
use PanKrok\ShoperAppstoreBundle\Exception\InvalidHashException;
use PanKrok\ShoperAppstoreBundle\Exception\ShopNotConnectedException;
use PanKrok\ShoperAppstoreBundle\Repository\ShopsRepository;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

class ApiController
{
    /** Tokens expiring within this window are refreshed proactively (seconds). */
    public const REFRESH_WINDOW = 86400;

    protected ?BearerInterface $client = null;
    protected array $apiOptions = [];
    protected array $requestParams = [];
    protected ?string $shopUrl = null;
    protected ?Shops $activeShop = null;
    protected ShopsRepository $shopsRepository;
    protected EntityManagerInterface $em;

    public function __construct(
        ParameterBagInterface $container,
        ShopsRepository $shopsRepository,
        EntityManagerInterface $em
    ) {
        $this->apiOptions = $container->get('appstore');
        $this->shopsRepository = $shopsRepository;
        $this->em = $em;

        if (isset($this->apiOptions['shopurl'])) {
            $this->shopUrl = $this->apiOptions['shopurl'];
        }
    }

    public function __get(string $property): mixed
    {
        $property = ucfirst($property);
        $class = $property === 'Bulk'
            ? "\\PanKrok\\ShoperAppstoreBundle\\Model\\BulkModel"
            : "\\PanKrok\\ShoperAppstoreBundle\\Model\\Resource\\$property";

        if (!class_exists($class)) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown Shoper API resource "%s" (expected class %s).',
                $property,
                $class
            ));
        }

        if (null === $this->client) {
            throw new \LogicException(sprintf(
                'Cannot use API resource "%s": no API client yet. Call initFromRequest(), refreshToken() or useBasicAuth() first.',
                $property
            ));
        }

        return new $class($this->client);
    }

    // -------------------------------------------------------------------------
    // Current API
    // -------------------------------------------------------------------------

    /**
     * Initialise shop context from Shoper iframe query parameters.
     * Verifies the HMAC hash by default, then sets up the OAuth client.
     * Automatically refreshes the token if it expires within 24 hours.
     *
     * @throws ShopNotConnectedException when the shop is unknown or has no token
     */
    public function initFromRequest(array $params, bool $checkHash = true): void
    {
        if (!isset($params['shop'])) {
            return;
        }

        $this->requestParams = $params;

        if (false === $this->verifyHash($checkHash)) {
            throw new InvalidHashException();
        }

        $shop = $this->shopsRepository->findOneBy(['shop' => $params['shop']]);
        if (null === $shop) {
            throw ShopNotConnectedException::shopNotFound((string) $params['shop']);
        }

        $this->activeShop = $shop;
        $this->connect($shop);
    }

    /**
     * Refresh the OAuth token for a given shop.
     * Used primarily by the CRON command.
     *
     * @throws ShopNotConnectedException when the shop has no token
     */
    public function refreshToken(Shops $shop): void
    {
        $this->connect($shop);
    }

    /**
     * Switch to Basic Auth (admin username/password) mode.
     * Pass $url and $basicAuth to override YAML config values.
     */
    public function useBasicAuth(?string $url = null, array $basicAuth = []): BearerInterface
    {
        if (!empty($basicAuth)) {
            // override credentials only; keep rateLimit & co. from the bundle config
            $this->apiOptions = array_merge($this->apiOptions, $basicAuth);
        }

        if ($url !== null) {
            $this->shopUrl = $url;
        }

        $this->client = $this->createClient(Client::ADAPTER_BASIC_AUTH);

        return $this->client;
    }

    public function getRequestParams(): array
    {
        return $this->requestParams;
    }

    /**
     * Resolved "appstore" bundle configuration (appId, appSecret, appstoreSecret, ...).
     */
    public function getOptions(): array
    {
        return $this->apiOptions;
    }

    public function setHttpClient(BearerInterface $client): void
    {
        $this->client = $client;
    }

    public function getHttpClient(): BearerInterface
    {
        return $this->client;
    }

    public function setShopUrl(string $url): void
    {
        $this->shopUrl = $url;
    }

    public function getShopUrl(): ?string
    {
        return $this->shopUrl;
    }

    public function bindShop(Shops $shop): void
    {
        $this->shopUrl = $shop->getShopUrl();
        $this->activeShop = $shop;
    }

    public function getActiveShop(): ?Shops
    {
        return $this->activeShop;
    }

    /**
     * Returns true when the bundle is configured for OAuth (Appstore) mode.
     */
    public function isOAuthMode(): bool
    {
        return isset($this->apiOptions['appId']);
    }

    // -------------------------------------------------------------------------
    // Deprecated aliases — kept for backward compatibility
    // -------------------------------------------------------------------------

    /**
     * @deprecated since 1.2.0, use initFromRequest() instead.
     */
    public function setParams(array $params, bool $checkHash = true): void
    {
        trigger_error(__METHOD__ . '() is deprecated, use initFromRequest() instead.', E_USER_DEPRECATED);
        $this->initFromRequest($params, $checkHash);
    }

    /**
     * @deprecated since 1.2.0, use refreshToken() instead.
     */
    public function refreshShopToken(Shops $shop): void
    {
        trigger_error(__METHOD__ . '() is deprecated, use refreshToken() instead.', E_USER_DEPRECATED);
        $this->refreshToken($shop);
    }

    /**
     * @deprecated since 1.2.0, use useBasicAuth() instead.
     */
    public function setBasicAuth(?string $url = null, array $basicAuth = []): BearerInterface
    {
        trigger_error(__METHOD__ . '() is deprecated, use useBasicAuth() instead.', E_USER_DEPRECATED);
        return $this->useBasicAuth($url, $basicAuth);
    }

    /**
     * @deprecated since 1.2.0, use getRequestParams() instead.
     */
    public function getParams(): array
    {
        trigger_error(__METHOD__ . '() is deprecated, use getRequestParams() instead.', E_USER_DEPRECATED);
        return $this->getRequestParams();
    }

    /**
     * @deprecated since 1.2.0, use setHttpClient() instead.
     */
    public function setClient(BearerInterface $client): void
    {
        trigger_error(__METHOD__ . '() is deprecated, use setHttpClient() instead.', E_USER_DEPRECATED);
        $this->setHttpClient($client);
    }

    /**
     * @deprecated since 1.2.0, use getHttpClient() instead.
     */
    public function getClient(): BearerInterface
    {
        trigger_error(__METHOD__ . '() is deprecated, use getHttpClient() instead.', E_USER_DEPRECATED);
        return $this->getHttpClient();
    }

    /**
     * @deprecated since 1.2.0, use bindShop() instead.
     */
    public function setShop(Shops $shop): void
    {
        trigger_error(__METHOD__ . '() is deprecated, use bindShop() instead.', E_USER_DEPRECATED);
        $this->bindShop($shop);
    }

    /**
     * @deprecated since 1.2.0, use getActiveShop() instead.
     */
    public function getShop(): ?Shops
    {
        trigger_error(__METHOD__ . '() is deprecated, use getActiveShop() instead.', E_USER_DEPRECATED);
        return $this->getActiveShop();
    }

    /**
     * @deprecated since 1.2.0, use isOAuthMode() instead.
     */
    public function getAppId(): bool
    {
        trigger_error(__METHOD__ . '() is deprecated, use isOAuthMode() instead.', E_USER_DEPRECATED);
        return $this->isOAuthMode();
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Builds an API client adapter for the current shop URL and options; overridable for tests.
     */
    protected function createClient(string $adapter): BearerInterface
    {
        return Client::factory($adapter, [
            'options'    => $this->apiOptions,
            'entrypoint' => $this->shopUrl,
        ]);
    }

    private function verifyHash(bool $checkHash): bool
    {
        if (false === $checkHash) {
            return true;
        }

        // A request without the signed parameters is simply not authentic -
        // it must not end with an "Undefined array key" warning.
        if (!isset($this->requestParams['hash'], $this->apiOptions['appstoreSecret'])) {
            return false;
        }

        $params = [
            'place'     => $this->requestParams['place'] ?? '',
            'shop'      => $this->requestParams['shop'],
            'timestamp' => $this->requestParams['timestamp'] ?? '',
        ];

        $sentHash = (string) $this->requestParams['hash'];
        ksort($params);

        $paramPairs = [];
        foreach ($params as $k => $v) {
            $paramPairs[] = $k . '=' . $v;
        }

        $hash = hash_hmac('sha512', implode('&', $paramPairs), $this->apiOptions['appstoreSecret']);

        return hash_equals($hash, $sentHash);
    }

    /**
     * Creates the OAuth client for the shop and refreshes its token when it is about to expire.
     */
    private function connect(Shops $shop): void
    {
        $token = $shop->getAccessTokens();
        if (null === $token) {
            throw ShopNotConnectedException::tokenMissing((string) $shop->getShop());
        }

        $this->shopUrl = $shop->getShopUrl();
        $this->client = $this->createClient(Client::ADAPTER_OAUTH);
        $this->bindTokenToClient($token);

        if ($this->client->isExpiredFromTimestamp(time() + self::REFRESH_WINDOW)) {
            $this->refreshLocked(
                $token,
                fn() => $this->client->isExpiredFromTimestamp(time() + self::REFRESH_WINDOW)
            );
        }
    }

    /**
     * Loads the stored token into the OAuth client and wires the 401 recovery:
     * the client asks this controller to refresh, so it happens under the same lock.
     */
    private function bindTokenToClient(AccessTokens $token): void
    {
        $this->client->setToken((string) $token->getAccessToken());
        $this->client->setRefreshToken((string) $token->getRefreshToken());
        $this->client->setExpired($token->getExpiresAt()?->getTimestamp() ?? 0);
        $this->client->setOnTokenRefreshed(fn(array $data) => $this->persistRefreshedToken($token, $data));

        if ($this->client instanceof OAuth) {
            $this->client->setTokenRefresher(function () use ($token): bool {
                // The token used for the rejected request. If the database already holds
                // a different one, another process has refreshed it - reuse, don't refresh.
                $rejected = $this->client->getToken();
                $this->refreshLocked($token, static fn() => $token->getAccessToken() === $rejected);

                return true;
            });
        }
    }

    /**
     * Refreshes the token while holding a row lock on it (SELECT ... FOR UPDATE).
     *
     * The CRON command, the panel and the 401 recovery can all try to refresh the same
     * token at once, each with the same refresh_token. The lock makes them queue up;
     * after acquiring it the token is re-read from the database, and $stillNeeded
     * decides whether the refresh is still required or another process already did it.
     *
     * @param callable(): bool $stillNeeded evaluated after the reload, with the client re-bound
     */
    private function refreshLocked(AccessTokens $token, callable $stillNeeded): void
    {
        $this->em->wrapInTransaction(function () use ($token, $stillNeeded): void {
            $this->em->refresh($token, LockMode::PESSIMISTIC_WRITE);
            $this->bindTokenToClient($token);

            if (!$stillNeeded()) {
                return;
            }

            $this->persistRefreshedToken($token, $this->client->refresh()->toArray());
        });
    }

    private function persistRefreshedToken(AccessTokens $token, array $refreshed): void
    {
        $expiresIn = isset($refreshed['expires_in']) ? (int) $refreshed['expires_in'] : OAuth::DEFAULT_EXPIRES_IN;
        $token->setExpiresAt(new \DateTimeImmutable('@' . (time() + $expiresIn)));
        $token->setCreatedAt(new \DateTimeImmutable('now'));
        $token->setAccessToken($refreshed['access_token']);
        // Shoper normally rotates the refresh token; keep the old one if it does not.
        $token->setRefreshToken($refreshed['refresh_token'] ?? (string) $token->getRefreshToken());
        $this->em->flush();

        $this->client->setToken($token->getAccessToken());
        $this->client->setRefreshToken($token->getRefreshToken());
        $this->client->setExpired($token->getExpiresAt()->getTimestamp());
    }
}
