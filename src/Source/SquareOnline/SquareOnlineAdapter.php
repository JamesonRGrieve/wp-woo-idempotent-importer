<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\SquareOnline;

use IdempotentImporter\Config\Credentials;
use IdempotentImporter\Config\Settings;
use IdempotentImporter\Http\HttpTransport;
use IdempotentImporter\Http\SystemSleeper;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Adapter;
use IdempotentImporter\Source\SourceReader;
use IdempotentImporter\Source\SquareOnline\Mapping\CategoryMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\CustomerMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\DiscountMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\ItemMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\OrderMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\PlanMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\ReturnMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\ShopMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\SubscriptionMapper;
use IdempotentImporter\Source\WebhookReceiver;

/**
 * Square Online, through the Square API: the seller and its main location (with its return policy), catalog
 * categories, items with their variations, options, images and stock at the main location, subscription plans, customers and their
 * subscriptions, and
 * orders at every location with their refunds and fulfillments, and return and exchange orders as refunds on
 * the sales they return. Square Online's site pages and blog have no public API. The operator enters a
 * personal access token (or an OAuth access token) with read scopes, and the signature key of a Square
 * webhook subscription for near real-time orders, refunds and customers.
 */
final class SquareOnlineAdapter implements Adapter
{
    public const ID = 'square_online';
    public const ACCESS_TOKEN = 'IIM_SQUARE_ONLINE_ACCESS_TOKEN';
    /** The signature key of the Square webhook subscription pointing at this site's webhook URL. */
    public const WEBHOOK_SIGNATURE_KEY = 'IIM_SQUARE_ONLINE_WEBHOOK_SIGNATURE_KEY';
    /** Test harness only: points the client at a local fake Square. Never settable from the admin. */
    public const ENDPOINT_OVERRIDE = 'IIM_SQUARE_ONLINE_ENDPOINT';

    #[\Override]
    public function id(): string
    {
        return self::ID;
    }

    #[\Override]
    public function label(): string
    {
        return 'Square Online';
    }

    #[\Override]
    public function kinds(): array
    {
        return [Kind::Shop, Kind::Collection, Kind::Product, Kind::SellingPlan, Kind::Customer, Kind::Subscription, Kind::Discount, Kind::Order, Kind::Return];
    }

    #[\Override]
    public function mappers(Settings $settings): array
    {
        return [
            new ShopMapper(),
            new CategoryMapper(),
            new ItemMapper($settings->generateMissingSkus),
            new PlanMapper(),
            new CustomerMapper(),
            new SubscriptionMapper(),
            new OrderMapper(),
            new ReturnMapper(),
            new DiscountMapper(),
        ];
    }

    #[\Override]
    public function reader(Settings $settings, HttpTransport $transport): SourceReader
    {
        return SquareOnlineReader::connect(
            Credentials::constant(self::ENDPOINT_OVERRIDE) ?? SquareOnlineReader::API_BASE,
            Credentials::get(self::ACCESS_TOKEN),
            $transport,
            new SystemSleeper(),
        );
    }

    #[\Override]
    public function webhooks(): WebhookReceiver
    {
        return new SquareWebhooks(static fn(): string => Credentials::get(self::WEBHOOK_SIGNATURE_KEY));
    }

    #[\Override]
    public function filterHint(): ?string
    {
        return null;
    }

    #[\Override]
    public function credentialFields(): array
    {
        return [self::ACCESS_TOKEN => 'Square access token', self::WEBHOOK_SIGNATURE_KEY => 'Square webhook signature key'];
    }
}
