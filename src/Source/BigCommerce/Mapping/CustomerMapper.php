<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\BigCommerce\Mapping;

use IdempotentImporter\Mapping\B2bContract;
use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;

/**
 * A customer → a WooCommerce customer: name, email, phone, notes, creation time, and the first saved address
 * as both billing and shipping address (WooCommerce keeps one of each). Every saved address, the customer
 * group, tax-exempt category, store credit, attributes, form fields, channels and marketing consent are
 * mirrored as meta. A customer group is `b2b_group` (B2bContract), sold through wp-woo-b2b-companies: its
 * store-wide percentage discount, its product rules that set a price, and its category access. Its other
 * rules (a fixed amount off, category discounts, price lists) have no equivalent there and are warned of.
 */
final class CustomerMapper implements Mapper
{
    public const USERNAME_PREFIX = 'bigcommerce-';

    private const VERSION = 2;
    private const DETAILS = [
        'company', 'customer_group_id', 'tax_exempt_category', 'registration_ip_address', 'store_credit_amounts',
        'attributes', 'form_fields', 'accepts_product_review_abandoned_cart_emails', 'origin_channel_id', 'channel_ids',
        'authentication',
    ];

    public function kind(): Kind
    {
        return Kind::Customer;
    }

    public function version(): int
    {
        return self::VERSION;
    }

    public function map(Node $node): Desired
    {
        $email = $node->optionalString('email');
        $addresses = $node->list('addresses');
        $phone = $node->optionalString('phone');
        $address = Fields::customerAddress($addresses[0] ?? null);
        if ($address !== [] && !isset($address['phone']) && $phone !== null) {
            $address['phone'] = $phone;
        }

        $warnings = [];
        $group = self::group($node->child('customer_group'), $warnings);

        return new Desired(Kind::Customer, $node->id(), [
            'email' => $email === null ? null : strtolower($email),
            'username' => self::USERNAME_PREFIX . Fields::sourceId($node),
            'first_name' => $node->optionalString('first_name'),
            'last_name' => $node->optionalString('last_name'),
            'phone' => $phone,
            'locale' => null,
            'note' => $node->optionalString('notes'),
            'created_at' => Fields::time($node, 'date_created'),
            'billing' => $address === [] ? null : $address,
            'shipping' => $address === [] ? null : $address,
            'addresses' => array_map(static fn(Node $saved): array => [
                'id' => $saved->int('id'),
                'type' => $saved->optionalString('address_type'),
                ...Fields::customerAddress($saved),
            ], $addresses),
            'customer' => Fields::details($node, self::DETAILS),
            'b2b_group' => $group,
        ], warnings: $warnings);
    }

    /**
     * @param list<string> $warnings
     * @return array<string, mixed>|null
     */
    private static function group(?Node $group, array &$warnings): ?array
    {
        if ($group === null) {
            return null;
        }
        $name = $group->optionalString('name') ?? '';
        $discount = 0.0;
        $prices = [];
        foreach ($group->list('discount_rules') as $rule) {
            $type = $rule->optionalString('type');
            $method = $rule->optionalString('method');
            $amount = (float) ($rule->optionalDecimal('amount') ?? '0');
            $productId = $rule->optionalInt('product_id');
            if ($type === 'all' && $method === 'percent') {
                $discount = $amount;
            } elseif ($type === 'product' && $method === 'price' && $productId !== null) {
                $prices[] = ['product_gid' => Fields::productId($productId), 'price' => $amount];
            } else {
                $warnings[] = "Customer group \"{$name}\" has a {$type} rule ({$method}) that wp-woo-b2b-companies can't apply; it is kept on the customer's meta.";
            }
        }
        $access = $group->child('category_access');
        $catalog = match ($access?->optionalString('type')) {
            'specific' => array_map(static fn(int $id): string => Fields::categoryId($id), $access?->ints('categories') ?? []),
            'none' => [],
            default => null,
        };

        return B2bContract::group(Fields::id('CustomerGroup', $group->int('id')), $name, $discount, $prices, $catalog);
    }
}
