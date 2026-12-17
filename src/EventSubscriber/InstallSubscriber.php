<?php

namespace PanKrok\ShoperAppstoreBundle\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use PanKrok\ShoperAppstoreBundle\Controller\API\Client;
use PanKrok\ShoperAppstoreBundle\Controller\API\Client\OAuth;
use PanKrok\ShoperAppstoreBundle\Entity\AccessTokens;
use PanKrok\ShoperAppstoreBundle\Entity\Shops;
use PanKrok\ShoperAppstoreBundle\Events\InstallEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use PanKrok\ShoperAppstoreBundle\Repository\ShopsRepository;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class InstallSubscriber implements EventSubscriberInterface
{
    protected EntityManagerInterface $em;
    protected ShopsRepository $shopsRepository;
    protected EventDispatcherInterface $dispatcher;
    protected array $config;
    protected ?OAuth $client = null;

    public function __construct(
        EventDispatcherInterface $dispatcher,
        EntityManagerInterface $entityManager,
        ParameterBagInterface $container,
        ShopsRepository $shopsRepository,
    ) {
        $this->dispatcher = $dispatcher;
        $this->em = $entityManager;
        $this->config = $container->get('appstore');
        $this->shopsRepository = $shopsRepository;
    }

    public function onInstallAction($event)
    {
        $payload = $event->getPayload();
        $options = [
            'options' => $this->config,
            'entrypoint' => $payload['shop_url'],
        ];

        $this->client = $this->createClient($options);
        $response = $this->client->auth($payload['auth_code'])->toArray();
        if (!isset($response['access_token'])) {
            throw new \Exception('Can\'t obtain access token');
        }

        $shop = $this->shopsRepository->findOneBy(['shop' => $payload['shop']]);
        if (null === $shop) {
            $shop = new Shops();
            $shop->setCreatedAt(new \DatetimeImmutable('now'));
            $shop->setShop($payload['shop']);
        }

        $shop->setInstalled(true);
        $shop->setShopUrl($payload['shop_url']);
        $shop->setVersion((string) $payload['application_version']);

        // Reinstall updates the existing token row instead of removing it and inserting
        // a new one: Doctrine runs INSERTs before DELETEs in one flush, so the new row
        // would violate the unique index on access_tokens.shop_id and the whole flush
        // would roll back - leaving the old token, already invalidated by Shoper.
        $token = $shop->getAccessTokens() ?? new AccessTokens();
        $expiresIn = isset($response['expires_in']) ? (int) $response['expires_in'] : OAuth::DEFAULT_EXPIRES_IN;

        $token->setExpiresAt(new \DatetimeImmutable('@' . (time() + $expiresIn)));
        $token->setCreatedAt(new \DatetimeImmutable('now'));
        $token->setAccessToken($response['access_token']);
        $token->setRefreshToken($response['refresh_token'] ?? '');

        // Both sides of the relation: post_install listeners read $shop->getAccessTokens()
        // from the same (identity-mapped) object and must see the new token.
        $shop->setAccessTokens($token);

        $this->em->persist($shop);
        $this->em->persist($token);
        $this->em->flush();

        $eventName = '\\PanKrok\\ShoperAppstoreBundle\\Events\\PostInstallEvent';
        $event = new $eventName($shop);
        $this->dispatcher->dispatch($event, $eventName::NAME);
    }

    /**
     * Builds the OAuth client used to exchange the auth code; overridable for tests.
     */
    protected function createClient(array $options): OAuth
    {
        return Client::factory(Client::ADAPTER_OAUTH, $options);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            InstallEvent::NAME => 'onInstallAction',
        ];
    }
}
