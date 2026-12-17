<?php

namespace PanKrok\ShoperAppstoreBundle\Exception;

/**
 * The shop is not in the database or has no OAuth token (never installed, uninstalled,
 * or the install message failed), so the API cannot be called on its behalf.
 *
 * Extends ShoperApiException, so the bundle's ExceptionSubscriber renders it in the
 * panel iframe (HTTP 409) instead of a bare 500 / TypeError.
 */
class ShopNotConnectedException extends ShoperApiException
{
    private string $shop;

    public function __construct(string $shop, string $error, string $description)
    {
        $this->shop = $shop;

        parent::__construct(409, $error, $description);
    }

    public static function shopNotFound(string $shop): self
    {
        return new self(
            $shop,
            'shop_not_found',
            'The application is not installed in this shop. Install it again from the shop admin panel.'
        );
    }

    public static function tokenMissing(string $shop): self
    {
        return new self(
            $shop,
            'shop_not_connected',
            'The application has no access token for this shop. Uninstall and install it again from the shop admin panel.'
        );
    }

    public function getShop(): string
    {
        return $this->shop;
    }
}
