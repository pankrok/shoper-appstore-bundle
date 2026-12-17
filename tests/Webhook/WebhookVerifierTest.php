<?php

namespace PanKrok\ShoperAppstoreBundle\Tests\Webhook;

use PanKrok\ShoperAppstoreBundle\Exception\InvalidWebhookChecksumException;
use PanKrok\ShoperAppstoreBundle\Webhook\WebhookVerifier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class WebhookVerifierTest extends TestCase
{
    private const APPSTORE_SECRET = 'appstore-secret';
    private const WEBHOOK_SECRET  = 'webhook-secret';
    private const LICENSE         = 'shop-license-123';
    private const BODY            = '{"order_id":1}';

    private function signature(string $secret, string $body = self::BODY): string
    {
        return sha1('42:' . $secret . ':' . $body);
    }

    private function shopSecret(): string
    {
        return hash_hmac('sha512', self::LICENSE . ':' . self::WEBHOOK_SECRET, self::APPSTORE_SECRET);
    }

    public function testVerifiesAppstoreAndPlainSignatures(): void
    {
        $verifier = new WebhookVerifier(self::APPSTORE_SECRET);

        self::assertSame($this->shopSecret(), $verifier->deriveShopSecret(self::LICENSE, self::WEBHOOK_SECRET));
        self::assertTrue($verifier->verify('42', self::BODY, $this->signature($this->shopSecret()), self::WEBHOOK_SECRET, self::LICENSE));
        self::assertTrue($verifier->verify('42', self::BODY, $this->signature(self::WEBHOOK_SECRET), self::WEBHOOK_SECRET));
        self::assertFalse($verifier->verify('42', self::BODY . ' ', $this->signature($this->shopSecret()), self::WEBHOOK_SECRET, self::LICENSE));
        self::assertFalse($verifier->verify('43', self::BODY, $this->signature($this->shopSecret()), self::WEBHOOK_SECRET, self::LICENSE));
    }

    public function testVerifyRequestChecksHeaders(): void
    {
        $verifier = WebhookVerifier::fromConfig(['appstoreSecret' => self::APPSTORE_SECRET]);
        $request  = new Request([], [], [], [], [], [
            'HTTP_X_WEBHOOK_ID'   => '42',
            'HTTP_X_WEBHOOK_SHA1' => $this->signature($this->shopSecret()),
            'HTTP_X_SHOP_LICENSE' => self::LICENSE,
        ], self::BODY);

        $verifier->verifyRequest($request, self::WEBHOOK_SECRET);

        $request->headers->remove('X-SHOP-LICENSE');
        $this->expectException(InvalidWebhookChecksumException::class);
        $verifier->verifyRequest($request, self::WEBHOOK_SECRET);
    }
}
