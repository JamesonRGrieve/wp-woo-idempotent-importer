<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Magento\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;

/**
 * A cart nobody has ordered yet → who left it and what is in it (Wp\Writer\AbandonedCartWriter). A line names what is
 * bought by its SKU only; a configurable product's line has the chosen child's.
 */
final class CartMapper implements Mapper
{
    private const VERSION = 1;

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

    /** Null for a cart that was ordered, is empty, or whose visitor left no email address. */
    #[\Override]
    public function map(Node $node): ?Desired
    {
        $customer = $node->child('customer');
        $address = $node->child('billing_address');
        $email = strtolower($customer?->optionalString('email') ?? $address?->optionalString('email') ?? '');
        $lines = [];
        foreach ($node->list('items') as $item) {
            $sku = $item->optionalString('sku');
            $quantity = Fields::quantity($item, 'qty');
            if ($sku !== null && $quantity > 0) {
                $lines[] = ['sku' => $sku, 'quantity' => $quantity, 'unit_price' => Fields::decimalOrZero($item, 'price')];
            }
        }
        if (!$node->bool('is_active') || $email === '' || $lines === []) {
            return null;
        }

        return new Desired(Kind::Cart, $node->id(), [
            'email' => $email,
            'first_name' => $customer?->optionalString('firstname') ?? $address?->optionalString('firstname') ?? '',
            'last_name' => $customer?->optionalString('lastname') ?? $address?->optionalString('lastname') ?? '',
            'phone' => $address?->optionalString('telephone') ?? '',
            'currency' => $node->child('currency')?->optionalString('quote_currency_code'),
            'updated_at' => Fields::time($node, 'updated_at') ?? Fields::requiredTime($node, 'created_at'),
            'lines' => $lines,
        ]);
    }
}
