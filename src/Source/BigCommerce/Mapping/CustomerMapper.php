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
 * store-wide percentage discount, its product rules that set a price, the prices of its price list, and its category access. Its other
 * rules (a fixed amount off, category discounts) and a price list's prices for larger quantities have no equivalent there and are warned of.
 * The B2B Edition company they buy for is `b2b_company`, kept there too, with its billing address.
 */
final class CustomerMapper implements Mapper
{
    public const USERNAME_PREFIX = 'bigcommerce-';

    private const VERSION = 4;
    private const PRICE_LIST = 'price_list';
    private const DETAILS = [
        'company', 'customer_group_id', 'tax_exempt_category', 'registration_ip_address', 'store_credit_amounts',
        'attributes', 'form_fields', 'accepts_product_review_abandoned_cart_emails', 'origin_channel_id', 'channel_ids',
        'authentication',
    ];

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Customer;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    #[\Override]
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
            'b2b_company' => self::company($node->child('b2b_company')),
        ], warnings: $warnings);
    }

    /** @return array<string, mixed>|null */
    private static function company(?Node $company): ?array
    {
        if ($company === null) {
            return null;
        }
        $name = $company->optionalString('companyName') ?? '';
        $address = $company->child('address');

        return B2bContract::company(Fields::id('Company', $company->int('companyId')), $name, '', $address === null ? [] : Fields::filled([
            'first_name' => $address->optionalString('firstName'),
            'last_name' => $address->optionalString('lastName'),
            'company' => $name,
            'address_1' => $address->optionalString('addressLine1'),
            'address_2' => $address->optionalString('addressLine2'),
            'city' => $address->optionalString('city'),
            'state' => $address->optionalString('stateCode'),
            'postcode' => $address->optionalString('zipCode'),
            'country' => $address->optionalString('countryCode'),
            'phone' => $address->optionalString('phoneNumber') ?? $company->optionalString('companyPhone'),
        ]));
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
            if ($type === self::PRICE_LIST) {
                [$prices, $tiered] = self::priceList($group);
                if ($tiered) {
                    $warnings[] = "Customer group \"{$name}\" has a price list with lower prices for larger quantities, which wp-woo-b2b-companies can't apply; its members pay the price for one.";
                }
            } elseif ($type === 'all' && $method === 'percent') {
                $discount = $amount;
            } elseif ($type === 'product' && $method === 'price' && $productId !== null) {
                $prices[] = ['product_gid' => Fields::productId($productId), 'price' => $amount];
            } else {
                $warnings[] = "Customer group \"{$name}\" has a {$type} rule ({$method}) that wp-woo-b2b-companies can't apply; it is kept on the customer's meta.";
            }
        }
        $access = $group->child('category_access');
        $catalog = $access === null ? null : match ($access->optionalString('type')) {
            'specific' => array_map(static fn(int $id): string => Fields::categoryId($id), $access->ints('categories')),
            'none' => [],
            default => null,
        };

        return B2bContract::group(Fields::id('CustomerGroup', $group->int('id')), $name, $discount, $prices, $catalog);
    }

    /**
     * What the group's price list has each variant cost (its sale price, if it has one), and whether it has prices for larger
     * quantities.
     *
     * @return array{0: list<array{variant_gid: string, price: float}>, 1: bool}
     */
    private static function priceList(Node $group): array
    {
        $prices = [];
        $tiered = false;
        foreach ($group->list('price_records') as $record) {
            $price = $record->optionalDecimal('calculated_price') ?? $record->optionalDecimal('price');
            if ($price !== null) {
                $prices[] = ['variant_gid' => Fields::variantId($record->int('variant_id')), 'price' => (float) $price];
            }
            $tiered = $tiered || ($record->raw()['bulk_pricing_tiers'] ?? []) !== [];
        }

        return [$prices, $tiered];
    }
}
