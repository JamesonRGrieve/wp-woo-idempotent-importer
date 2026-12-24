<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp;

use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Wp\Meta\MetaTarget;

/**
 * A variant's prices in other currencies (`currency_prices`), in the fields of WPML's free multi-currency plugin
 * (woocommerce-multilingual): used for each currency the shop adds there; any other currency is converted by its rate.
 * The fields are written without that plugin too, so it finds them whenever it is activated. Prices the shop owner
 * set by hand in a currency the source has none for are left alone.
 */
final class CurrencyPrices
{
    /** That plugin's switch for a product's own prices; on a product without it every price is converted. */
    private const OWN_PRICES = '_wcml_custom_prices_status';
    private const FIELDS = ['_price_', '_regular_price_', '_sale_price_'];
    /** The currencies this importer wrote. */
    private const WRITTEN = '_mirror_price_currencies';

    public static function apply(MetaTarget $meta, Values $variant): void
    {
        $prices = $variant->records('currency_prices');
        $written = $meta->get(self::WRITTEN);
        $written = is_array($written) ? array_filter($written, is_string(...)) : [];
        $currencies = array_map(static fn(Values $price): string => $price->string('currency'), $prices);
        foreach (array_diff($written, $currencies) as $gone) {
            foreach (self::FIELDS as $field) {
                $meta->delete($field . $gone);
            }
        }
        foreach ($prices as $price) {
            $currency = $price->string('currency');
            $regular = $price->string('regular_price');
            $sale = $price->nullableString('sale_price');
            $meta->set("_regular_price_{$currency}", $regular);
            $meta->set("_sale_price_{$currency}", $sale ?? '');
            $meta->set("_price_{$currency}", $sale ?? $regular);
        }
        if ($prices !== []) {
            $meta->set(self::OWN_PRICES, '1');
            $meta->set(self::WRITTEN, $currencies);
        } elseif ($written !== []) {
            $meta->delete(self::WRITTEN);
        }
    }
}
