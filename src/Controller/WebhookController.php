<?php

namespace PanKrok\ShoperAppstoreBundle\Controller;

use PanKrok\ShoperAppstoreBundle\Exception\InvalidWebhookChecksumException;
use PanKrok\ShoperAppstoreBundle\Webhook\WebhookVerifier;
use Symfony\Component\HttpFoundation\Request;

class WebhookController
{
    protected array $options;
    protected ?ApiController $api = null;

    public function __construct(
        protected ApiController $apiController,
    ) {
        $this->options = $apiController->getOptions();
    }

    /**
     * Verifies the X-WEBHOOK-SHA1 signature of an incoming Shoper webhook and
     * initialises the API client for the shop that sent it.
     *
     * Shoper signs the payload as sha1("<webhook id>:<secret>:<raw body>").
     * For Appstore apps the secret is derived per shop:
     * hmac_sha512("<shop license>:<webhook secret>", appstoreSecret).
     *
     * Use WebhookVerifier directly to only check the signature (no database/API access).
     *
     * @throws InvalidWebhookChecksumException
     */
    public function checksum(Request $request, string $secret, bool $appstore = true): Request
    {
        WebhookVerifier::fromConfig($this->options)->verifyRequest($request, $secret, $appstore);

        $license = $request->headers->get('X-SHOP-LICENSE');
        if (null !== $license) {
            $this->api = $this->apiController;
            $this->api->initFromRequest(['shop' => $license], false);
        }

        return $request;
    }

    public function getApiClient(): ?ApiController
    {
        return $this->api;
    }
}
