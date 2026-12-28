<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\BigCommerce;

use IdempotentImporter\Config\Credentials;
use IdempotentImporter\Config\Settings;
use IdempotentImporter\Http\HttpTransport;
use IdempotentImporter\Http\SystemSleeper;
use IdempotentImporter\Mapping\PairTranslationMapper;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Adapter;
use IdempotentImporter\Source\BigCommerce\Mapping\ArticleMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\BlogMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\CategoryMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\CustomerMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\DiscountMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\GiftCertificateMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\OrderMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\PageMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\ProductMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\ReturnMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\ReviewMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\ShopMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\UrlRedirectMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\WishlistMapper;
use IdempotentImporter\Source\SourceReader;
use IdempotentImporter\Source\WebhookReceiver;

/**
 * BigCommerce, through the REST Management API (v3, and v2 where BigCommerce has no v3 yet): the store's
 * settings, categories, products with their variants, images and custom fields, customers and their wishlists, coupons and
 * coupon promotions, orders with their lines, shipping, taxes, shipments and refunds, content pages, the
 * blog and its posts, storefront redirects, and product reviews. Old storefront URLs 301 to the mirrored
 * objects. The operator creates a store-level API account (read-only scopes) and enters the store hash and
 * the account's access token. BigCommerce's webhooks aren't used; scheduled runs keep the mirror current.
 */
final class BigCommerceAdapter implements Adapter
{
    public const ID = 'bigcommerce';
    public const STORE_HASH = 'IIM_BIGCOMMERCE_STORE_HASH';
    public const ACCESS_TOKEN = 'IIM_BIGCOMMERCE_ACCESS_TOKEN';
    public const B2B_EDITION = 'IIM_BIGCOMMERCE_B2B_EDITION';
    /** What the operator enters when the store has B2B Edition. */
    public const HAS_B2B_EDITION = 'yes';
    /** Test harness only: points the client at a local fake BigCommerce. Never settable from the admin. */
    public const ENDPOINT_OVERRIDE = 'IIM_BIGCOMMERCE_ENDPOINT';

    #[\Override]
    public function id(): string
    {
        return self::ID;
    }

    #[\Override]
    public function label(): string
    {
        return 'BigCommerce';
    }

    #[\Override]
    public function kinds(): array
    {
        return [
            Kind::Shop, Kind::Collection, Kind::CollectionTranslation, Kind::Product, Kind::ProductTranslation, Kind::Customer, Kind::Wishlist, Kind::Discount, Kind::Order, Kind::Return, Kind::GiftCard,
            Kind::Page, Kind::Blog, Kind::Article, Kind::UrlRedirect, Kind::Review,
        ];
    }

    #[\Override]
    public function mappers(Settings $settings): array
    {
        return [
            new ShopMapper(),
            new CategoryMapper(),
            new PairTranslationMapper(Kind::CollectionTranslation, new CategoryMapper()),
            new ProductMapper($settings->generateMissingSkus),
            new PairTranslationMapper(Kind::ProductTranslation, new ProductMapper($settings->generateMissingSkus)),
            new CustomerMapper(),
            new WishlistMapper(),
            new DiscountMapper(),
            new OrderMapper(),
            new ReturnMapper(),
            new PageMapper(),
            new BlogMapper(),
            new ArticleMapper(),
            new UrlRedirectMapper(),
            new ReviewMapper(),
            new GiftCertificateMapper($settings),
        ];
    }

    #[\Override]
    public function reader(Settings $settings, HttpTransport $transport): SourceReader
    {
        $override = Credentials::constant(self::ENDPOINT_OVERRIDE);
        $hasB2b = strtolower(trim(Credentials::get(self::B2B_EDITION))) === self::HAS_B2B_EDITION;

        return BigCommerceReader::connect(
            $override ?? BigCommerceReader::API_BASE,
            Credentials::get(self::STORE_HASH),
            Credentials::get(self::ACCESS_TOKEN),
            $transport,
            new SystemSleeper(),
            $hasB2b ? $override ?? BigCommerceReader::B2B_API_HOST : null,
        );
    }

    #[\Override]
    public function webhooks(): ?WebhookReceiver
    {
        return null;
    }

    #[\Override]
    public function filterHint(): ?string
    {
        return null;
    }

    #[\Override]
    public function credentialFields(): array
    {
        return [
            self::STORE_HASH => 'BigCommerce store hash',
            self::ACCESS_TOKEN => 'BigCommerce API account access token',
            self::B2B_EDITION => 'BigCommerce B2B Edition (enter "yes" to mirror its companies, "no" to stop)',
        ];
    }
}
