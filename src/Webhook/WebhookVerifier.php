<?php

namespace PanKrok\ShoperAppstoreBundle\Webhook;

use PanKrok\ShoperAppstoreBundle\Exception\InvalidWebhookChecksumException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Verifies Shoper webhook signatures without touching the database or the API.
 *
 * Shoper signs the payload as sha1("<webhook id>:<secret>:<raw body>").
 * For Appstore apps the secret is derived per shop:
 * hmac_sha512("<shop license>:<webhook secret>", appstoreSecret).
 *
 * Available as a service (configured with appstore.appstoreSecret) or standalone.
 */
class WebhookVerifier
{
    public function __construct(
        private readonly string $appstoreSecret = '',
    ) {
    }

    public static function fromConfig(array $config): self
    {
        return new self((string) ($config['appstoreSecret'] ?? ''));
    }

    public function deriveShopSecret(string $license, string $webhookSecret): string
    {
        return hash_hmac('sha512', $license . ':' . $webhookSecret, $this->appstoreSecret);
    }

    /**
     * @param string|null $license shop license (X-SHOP-LICENSE) for Appstore webhooks,
     *                             null when the webhook secret is used as-is
     */
    public function verify(string $webhookId, string $rawBody, string $signature, string $webhookSecret, ?string $license = null): bool
    {
        $secret = null === $license ? $webhookSecret : $this->deriveShopSecret($license, $webhookSecret);

        return hash_equals(sha1($webhookId . ':' . $secret . ':' . $rawBody), $signature);
    }

    /**
     * Checks headers and signature of an incoming webhook request.
     *
     * @throws InvalidWebhookChecksumException
     */
    public function verifyRequest(Request $request, string $webhookSecret, bool $appstore = true): void
    {
        $data      = $request->getContent();
        $webhookId = $request->headers->get('X-WEBHOOK-ID');
        $signature = $request->headers->get('X-WEBHOOK-SHA1');
        $license   = $request->headers->get('X-SHOP-LICENSE');

        if ('' === $data || null === $webhookId || null === $signature) {
            throw new InvalidWebhookChecksumException('Missing webhook payload or signature headers.');
        }

        if ($appstore && null === $license) {
            throw new InvalidWebhookChecksumException('Missing X-SHOP-LICENSE header on Appstore webhook.');
        }

        if (!$this->verify($webhookId, $data, $signature, $webhookSecret, $appstore ? $license : null)) {
            throw new InvalidWebhookChecksumException('Webhook signature mismatch.');
        }
    }
}
