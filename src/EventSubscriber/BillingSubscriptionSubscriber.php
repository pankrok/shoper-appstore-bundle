<?php

namespace PanKrok\ShoperAppstoreBundle\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use PanKrok\ShoperAppstoreBundle\Entity\Subscriptions;
use PanKrok\ShoperAppstoreBundle\Events\BillingSubscriptionEvent;
use PanKrok\ShoperAppstoreBundle\Repository\ShopsRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class BillingSubscriptionSubscriber implements EventSubscriberInterface
{
    protected $em;
    protected $shopsRepository;

    public function __construct(
        EntityManagerInterface $entityManager,
        ShopsRepository $shopsRepository,
    ) {
        $this->em = $entityManager;
        $this->shopsRepository = $shopsRepository;
    }

    public function onBillingSubscription($event)
    {
        $payload = $event->getPayload();
        if (($shop = $this->shopsRepository->findOneBy(['shop' => $payload['shop']])) !== null) {
            $subscribtion = new Subscriptions();
            $subscribtion->setShop($shop);
            $subscribtion->setExpiresAt(new \DatetimeImmutable($payload['subscription_end_time']));
            $this->em->persist($subscribtion);
            $this->em->flush();
        } else {
            // debug log
            // ShopNotConnectedException (SA-101) extends \Exception, so existing catch blocks still match
            throw new \PanKrok\ShoperAppstoreBundle\Exception\ShopNotConnectedException((string) $payload['shop'], 'shop_not_found', 'Can\'t find '.$payload['shop'].' shop in database');
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            BillingSubscriptionEvent::NAME => 'onBillingSubscription',
        ];
    }
}
