<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Wix\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;

/** An abandoned checkout → who left it and what was in it (Wp\Writer\AbandonedCartWriter), in the store's currency. */
final class AbandonedCheckoutMapper implements Mapper
{
    private const VERSION = 1;
    private const ABANDONED = 'ABANDONED';

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Cart;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    /** Null for a checkout that was completed later, or whose visitor left no email address. */
    #[\Override]
    public function map(Node $node): ?Desired
    {
        $email = strtolower($node->child('buyerInfo')?->optionalString('email') ?? '');
        $lines = [];
        foreach ($node->list('lineItems') as $item) {
            $catalog = $item->child('catalogReference');
            $productId = $catalog !== null && $catalog->optionalString('appId') === Fields::STORES_APP_ID ? $catalog->optionalString('catalogItemId') : null;
            $variantId = $catalog?->child('options')?->optionalString('variantId');
            $lines[] = [
                'product_gid' => $productId === null ? null : Fields::productId($productId),
                'variant_gid' => $productId === null || $variantId === null ? null : Fields::variantId($productId, $variantId),
                'sku' => $item->child('physicalProperties')?->optionalString('sku'),
                'quantity' => $item->int('quantity'),
                'unit_price' => Fields::moneyOrZero($item, 'price'),
            ];
        }
        if ($node->optionalString('status') !== self::ABANDONED || $email === '' || $lines === []) {
            return null;
        }
        $contact = $node->child('contactDetails');

        return new Desired(Kind::Cart, $node->id(), [
            'email' => $email,
            'first_name' => $contact?->optionalString('firstName') ?? '',
            'last_name' => $contact?->optionalString('lastName') ?? '',
            'phone' => $contact?->optionalString('phone') ?? '',
            'currency' => $node->optionalString('currency'),
            'updated_at' => Fields::time($node, 'updatedDate') ?? Fields::requiredTime($node, 'createdDate'),
            'lines' => $lines,
        ]);
    }
}
