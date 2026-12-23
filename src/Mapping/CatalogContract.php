<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

/**
 * The `catalog` field of a mapped product or variant: what the source store hid or wouldn't sell, enforced in
 * WooCommerce by the wp-woo-catalog-mode companion. Null when the source sets none of it, so a product with no
 * flags maps exactly as before.
 *
 * - `price_hidden` / `price_label`: the price isn't shown; the label (if any) is shown instead.
 * - `purchasable` / `purchase_message`: false means it can be browsed but not bought; the message (if any) is
 *   shown instead of the buy button.
 * - `hidden`: a variant the storefront doesn't offer at all.
 */
final class CatalogContract
{
    /**
     * @return array{price_hidden: bool, price_label: ?string, purchasable: bool, purchase_message: ?string, hidden: bool}|null
     */
    public static function flags(
        bool $priceHidden = false,
        ?string $priceLabel = null,
        bool $purchasable = true,
        ?string $purchaseMessage = null,
        bool $hidden = false,
    ): ?array {
        if (!$priceHidden && $purchasable && !$hidden) {
            return null;
        }

        return [
            'price_hidden' => $priceHidden,
            'price_label' => $priceHidden ? self::text($priceLabel) : null,
            'purchasable' => $purchasable,
            'purchase_message' => $purchasable ? null : self::text($purchaseMessage),
            'hidden' => $hidden,
        ];
    }

    private static function text(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }
}
