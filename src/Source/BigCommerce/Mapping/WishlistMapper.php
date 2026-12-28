<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\BigCommerce\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;

/** A customer's wishlist → its products, for the customer's list in WooCommerce (Wp\Writer\WishlistWriter). */
final class WishlistMapper implements Mapper
{
    private const VERSION = 1;

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Wishlist;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    /** Null for a list without a customer: nobody could see it. */
    #[\Override]
    public function map(Node $node): ?Desired
    {
        $customerId = $node->optionalInt('customer_id') ?? 0;
        if ($customerId === 0) {
            return null;
        }

        return new Desired(Kind::Wishlist, $node->id(), [
            'customer_gid' => Fields::id('Customer', $customerId),
            'name' => $node->optionalString('name') ?? '',
            'public' => $node->bool('is_public'),
            'items' => array_map(static function (Node $item): array {
                $variantId = $item->optionalInt('variant_id') ?? 0;

                return [
                    'product_gid' => Fields::productId($item->int('product_id')),
                    'variant_gid' => $variantId === 0 ? null : Fields::variantId($variantId),
                ];
            }, $node->list('items')),
        ]);
    }
}
