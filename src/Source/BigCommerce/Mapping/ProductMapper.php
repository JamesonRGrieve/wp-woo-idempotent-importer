<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\BigCommerce\Mapping;

use IdempotentImporter\Mapping\CatalogContract;
use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\LocationStockContract;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\PreorderContract;
use IdempotentImporter\Mapping\ProductOptionsContract;
use IdempotentImporter\Mapping\SquareLimits;
use IdempotentImporter\Mapping\VariantAttributes;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Support\Decimal;

/**
 * A product → a WooCommerce product. Each variant becomes a variation identified by its BigCommerce id (see
 * Fields::variantId); a product whose only variant has no option values is a simple product (its base
 * variant). A variant's price, sale price, cost and weight fall back to the product's when BigCommerce
 * leaves them unset (null); a zero sale price or cost means none. Stock follows the product's inventory
 * tracking (none, the product, or each variant): BigCommerce's catalog counts the default location, which sells
 * online; the stock at the others is `location_stock` (LocationStockContract). Hidden products are kept private. The images are the
 * featured (thumbnail) image then the rest by sort order; the brand becomes the WooCommerce brand; the old
 * storefront URL redirects to it. A hidden price (with its label), an unavailable product and a variant whose
 * purchasing is disabled (with its message) are the `catalog` flags (CatalogContract); a pre-order product's release
 * date, message and whether it ends on release are its `preorder` settings (PreorderContract). BigCommerce's other product fields (custom fields, condition, availability,
 * pre-order and pricing settings, dimensions, warranty, gift wrapping, Open Graph and per-variant settings)
 * are mirrored as meta. Volatile statistics (views, sales and review counts) are not mirrored, so a sale or
 * a page view doesn't rewrite the product.
 */
final class ProductMapper implements Mapper
{
    public const GENERATED_SKU_PREFIX = 'bigcommerce-';
    public const DIGITAL = 'digital';

    private const VERSION = 5;
    /** BigCommerce's modifier types. A list of products is a choice only while it doesn't add the picked product's price. */
    private const MODIFIER_TYPES = [
        'text' => ProductOptionsContract::TEXT,
        'numbers_only_text' => ProductOptionsContract::TEXT,
        'multi_line_text' => ProductOptionsContract::TEXTAREA,
        'date' => ProductOptionsContract::DATE,
        'file' => ProductOptionsContract::FILE,
        'checkbox' => ProductOptionsContract::CHECKBOXES,
        'dropdown' => ProductOptionsContract::CHOICE,
        'radio_buttons' => ProductOptionsContract::CHOICE,
        'rectangles' => ProductOptionsContract::CHOICE,
        'swatch' => ProductOptionsContract::CHOICE,
        'product_list' => ProductOptionsContract::CHOICE,
        'product_list_with_images' => ProductOptionsContract::CHOICE,
    ];
    private const NUMBER_MODIFIER = 'numbers_only_text';
    private const PERCENTAGE = 'percentage';
    /** BigCommerce's availability for a product that can be browsed but not bought. */
    private const UNAVAILABLE = 'disabled';
    /** BigCommerce's availability for a pre-order product. */
    private const PREORDER = 'preorder';
    /** BigCommerce's placeholder for the release date in a pre-order message. */
    private const DATE_PLACEHOLDER = '%%DATE%%';
    public const TRACK_NONE = 'none';
    /** Every store has it, as its default shipping origin (BigCommerce's Locations API). */
    private const DEFAULT_LOCATION = 1;
    private const LOCATION_PREFIX = 'bigcommerce-';
    private const TRACK_PRODUCT = 'product';
    private const TRACK_VARIANT = 'variant';
    private const DETAILS = [
        'sku', 'mpn', 'upc', 'gtin', 'type', 'condition', 'is_condition_shown', 'availability', 'availability_description',
        'preorder_release_date', 'preorder_message', 'is_preorder_only', 'is_price_hidden', 'price_hidden_label',
        'retail_price', 'map_price', 'tax_class_id', 'product_tax_code', 'warranty', 'search_keywords', 'meta_keywords',
        'is_featured', 'is_free_shipping', 'fixed_cost_shipping_price', 'width', 'depth', 'height',
        'order_quantity_minimum', 'order_quantity_maximum', 'gift_wrapping_options_type', 'gift_wrapping_options_list',
        'related_products', 'bulk_pricing_rules', 'bin_picking_number', 'layout_file', 'sort_order', 'brand_id',
        'modifiers', 'inventory_tracking', 'inventory_level', 'inventory_warning_level', 'open_graph_type', 'open_graph_title',
        'open_graph_description', 'open_graph_use_meta_description', 'open_graph_use_product_name',
        'open_graph_use_image', 'videos', 'option_set_id', 'option_set_display', 'base_variant_id', 'channels',
    ];
    private const VARIANT_DETAILS = [
        'sku_id', 'mpn', 'upc', 'gtin', 'retail_price', 'width', 'height', 'depth', 'is_free_shipping',
        'fixed_cost_shipping_price', 'purchasing_disabled', 'purchasing_disabled_message', 'inventory_warning_level',
        'bin_picking_number',
    ];

    public function __construct(private readonly bool $generateMissingSkus) {}

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Product;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    #[\Override]
    public function map(Node $node): Desired
    {
        $title = $node->string('name');
        $variantNodes = $node->list('variants');
        if ($variantNodes === []) {
            throw new SourceError("BigCommerce product {$node->id()} has no variants.");
        }
        $simple = count($variantNodes) === 1 && $variantNodes[0]->list('option_values') === [];
        $tracking = $node->optionalString('inventory_tracking') ?? self::TRACK_NONE;
        $weightUnit = Fields::weightUnit($node->optionalString('weight_units'));
        $variants = [];
        foreach ($variantNodes as $index => $variant) {
            $variants[] = $this->variant($node, $variant, $index + 1, $simple, $tracking, $weightUnit);
        }
        $url = $node->child('custom_url')?->optionalString('url');
        $warnings = SquareLimits::warnings($title, $variants);
        if (!$simple && $tracking === self::TRACK_PRODUCT) {
            $warnings[] = "\"{$title}\" tracks stock for the whole product; its variations are mirrored untracked (the product's stock is meta).";
        }
        if ($weightUnit === null && !Decimal::isZero($node->optionalDecimal('weight'))) {
            $warnings[] = "\"{$title}\" is weighed in {$node->optionalString('weight_units')}, which WooCommerce has no unit for; its weight is meta.";
        }
        [$options, $optionWarnings] = self::modifiers($node, $title);

        return new Desired(Kind::Product, $node->id(), [
            'title' => $title,
            'slug' => Fields::slug($url, $title),
            'description_html' => $node->optionalString('description') ?? '',
            'status' => ($node->raw()['is_visible'] ?? true) === false ? 'private' : 'publish',
            'catalog_visibility' => 'visible',
            'published_at' => null,
            'created_at' => Fields::time($node, 'date_created'),
            'tags' => [],
            'collections' => array_map(Fields::categoryId(...), self::categoryIds($node)),
            'images' => self::images($node),
            'attributes' => $simple ? [] : VariantAttributes::fromVariants($variants),
            'variants' => $variants,
            'simple' => $simple,
            'catalog' => CatalogContract::flags(
                priceHidden: ($node->raw()['is_price_hidden'] ?? false) === true,
                priceLabel: $node->optionalString('price_hidden_label'),
                purchasable: $node->optionalString('availability') !== self::UNAVAILABLE,
            ),
            'preorder' => $node->optionalString('availability') === self::PREORDER ? PreorderContract::preorder(
                releaseDate: Fields::time($node, 'preorder_release_date'),
                message: str_replace(self::DATE_PLACEHOLDER, PreorderContract::DATE_PLACEHOLDER, $node->optionalString('preorder_message') ?? ''),
                endsOnRelease: ($node->raw()['is_preorder_only'] ?? false) === true,
            ) : null,
            'seo' => ['title' => $node->optionalString('page_title'), 'description' => $node->optionalString('meta_description')],
            'brand' => $node->optionalString('brand'),
            'weight' => $node->optionalDecimal('weight'),
            'weight_units' => $node->optionalString('weight_units'),
            'custom_fields' => array_map(static fn(Node $field): array => [
                'name' => $field->string('name'),
                'value' => $field->string('value'),
            ], $node->list('custom_fields')),
            'product' => Fields::details($node, self::DETAILS),
            'product_options' => $options,
            'variant_details' => array_combine(
                array_map(static fn(Node $variant): string => (string) $variant->int('id'), $variantNodes),
                array_map(static fn(Node $variant): array => Fields::details($variant, self::VARIANT_DETAILS), $variantNodes),
            ),
        ], Fields::legacyPaths($url), [...$warnings, ...$optionWarnings]);
    }

    /**
     * @return array<string, mixed>
     */
    private function variant(Node $product, Node $variant, int $position, bool $simple, string $tracking, ?string $weightUnit): array
    {
        $variantId = $variant->int('id');
        $options = $simple ? [] : self::options($variant);
        $sku = $variant->optionalString('sku') ?? ($simple ? $product->optionalString('sku') : null);
        if ($sku === null && $this->generateMissingSkus) {
            $sku = self::GENERATED_SKU_PREFIX . $variantId;
        }
        $manageStock = $tracking === self::TRACK_VARIANT || ($simple && $tracking === self::TRACK_PRODUCT);
        $stock = $tracking === self::TRACK_VARIANT ? $variant->optionalInt('inventory_level') : $product->optionalInt('inventory_level');
        $weight = $variant->optionalDecimal('weight') ?? $product->optionalDecimal('weight');
        $image = $variant->optionalString('image_url');

        return [
            'gid' => Fields::variantId($variantId),
            'title' => $options === [] ? $product->string('name') : implode(' / ', $options),
            'position' => $position,
            'sku' => $sku,
            'gtin' => $variant->optionalString('gtin') ?? $variant->optionalString('upc')
                ?? ($simple ? $product->optionalString('gtin') ?? $product->optionalString('upc') : null),
            'regular_price' => $variant->optionalDecimal('price') ?? $product->optionalDecimal('price')
                ?? throw new SourceError("BigCommerce variant {$variantId} has no price."),
            'sale_price' => Fields::setAmount($variant, 'sale_price') ?? ($variant->has('sale_price') ? null : Fields::setAmount($product, 'sale_price')),
            'cost' => Fields::setAmount($variant, 'cost_price') ?? ($variant->has('cost_price') ? null : Fields::setAmount($product, 'cost_price')),
            'weight' => $weightUnit === null || $weight === null || Decimal::isZero($weight) ? null : ['value' => $weight, 'unit' => $weightUnit],
            'virtual' => $product->optionalString('type') === self::DIGITAL,
            'taxable' => true,
            'manage_stock' => $manageStock,
            'stock_quantity' => $manageStock ? max(0, $stock ?? 0) : null,
            'location_stock' => $manageStock ? self::locationStock($variant, max(0, $stock ?? 0)) : null,
            'backorders' => false,
            'image' => $image,
            'options' => $options,
            'origin_country' => null,
            'origin_province' => null,
            'hs_code' => null,
            'meta' => [],
            'catalog' => CatalogContract::flags(
                purchasable: ($variant->raw()['purchasing_disabled'] ?? false) !== true,
                purchaseMessage: $variant->optionalString('purchasing_disabled_message'),
            ),
        ];
    }

    /**
     * The stock at each location, when there is any but the default one: that one has the catalog's stock.
     *
     * @return list<array{key: string, name: string, quantity: int, sellable: bool}>|null
     */
    private static function locationStock(Node $variant, int $stock): ?array
    {
        $default = null;
        $others = [];
        foreach ($variant->list('locations') as $location) {
            $id = $location->int('location_id');
            $name = $location->optionalString('location_name');
            if ($id === self::DEFAULT_LOCATION) {
                $default = $name;
            } elseif (($location->raw()['location_enabled'] ?? true) !== false) {
                $others[] = LocationStockContract::level(self::LOCATION_PREFIX . $id, $name, max(0, $location->optionalInt('available_to_sell') ?? 0), false);
            }
        }

        return $others === [] ? null : LocationStockContract::stock([LocationStockContract::level(self::LOCATION_PREFIX . self::DEFAULT_LOCATION, $default, $stock, true), ...$others]);
    }

    /**
     * The product's modifiers, in their order.
     *
     * @return array{0: list<array{key: string, label: string, type: string, required: bool, choices: list<array{label: string, price: string, price_type: string}>, price: string, price_type: string, max_length: ?int}>|null, 1: list<string>}
     */
    private static function modifiers(Node $product, string $title): array
    {
        $modifiers = $product->list('modifiers');
        usort($modifiers, self::bySortOrder(...));
        $options = [];
        $unknown = [];
        $warnings = [];
        foreach ($modifiers as $modifier) {
            $label = $modifier->optionalString('display_name') ?? '';
            $source = $modifier->string('type');
            $type = self::MODIFIER_TYPES[$source] ?? null;
            $config = $modifier->child('config') ?? new Node([]);
            if ($type === null || $type === ProductOptionsContract::CHOICE && ($config->raw()['product_list_adjusts_pricing'] ?? false) === true) {
                $unknown[] = $label;
                continue;
            }
            if ($source === self::NUMBER_MODIFIER) {
                $warnings[] = "\"{$title}\": BigCommerce accepts only numbers for its option \"{$label}\"; WooCommerce accepts any text.";
            }
            if (($config->raw()['product_list_adjusts_inventory'] ?? false) === true) {
                $warnings[] = "\"{$title}\": picking a product for its option \"{$label}\" lowers that product's stock in BigCommerce; in WooCommerce it doesn't.";
            }
            $options[] = ProductOptionsContract::option(
                "modifier-{$modifier->int('id')}",
                $label,
                $type,
                ($modifier->raw()['required'] ?? false) === true,
                match ($type) {
                    ProductOptionsContract::CHOICE => self::modifierChoices($modifier),
                    ProductOptionsContract::CHECKBOXES => self::checkbox($modifier, $config->optionalString('checkbox_label') ?? $label),
                    default => [],
                },
                maxLength: ($config->raw()['text_characters_limited'] ?? false) === true ? $config->optionalInt('text_max_length') : null,
            );
        }
        [$options, $refused] = ProductOptionsContract::fit($title, $options, $unknown);

        return [$options, [...$warnings, ...$refused]];
    }

    /**
     * A modifier's values, without those that can't be bought.
     *
     * @return list<array{label: string, price: string, price_type: string}>
     */
    private static function modifierChoices(Node $modifier): array
    {
        $values = array_values(array_filter(
            $modifier->list('option_values'),
            static fn(Node $value): bool => ($value->child('adjusters')?->child('purchasing_disabled')?->raw()['status'] ?? false) !== true,
        ));
        usort($values, self::bySortOrder(...));

        return array_map(static fn(Node $value): array => self::modifierChoice($value, $value->string('label')), $values);
    }

    /**
     * A checkbox is one choice, at the price of its checked value.
     *
     * @return list<array{label: string, price: string, price_type: string}>
     */
    private static function checkbox(Node $modifier, string $label): array
    {
        foreach ($modifier->list('option_values') as $value) {
            if (($value->child('value_data')?->raw()['checked_value'] ?? false) === true) {
                return [self::modifierChoice($value, $label)];
            }
        }

        return [ProductOptionsContract::choice($label)];
    }

    /** @return array{label: string, price: string, price_type: string} */
    private static function modifierChoice(Node $value, string $label): array
    {
        $price = $value->child('adjusters')?->child('price');

        return ProductOptionsContract::choice($label, $price?->optionalDecimal('adjuster_value') ?? '0', $price?->optionalString('adjuster') === self::PERCENTAGE ? ProductOptionsContract::PERCENT : ProductOptionsContract::FLAT);
    }

    private static function bySortOrder(Node $a, Node $b): int
    {
        return ($a->optionalInt('sort_order') ?? 0) <=> ($b->optionalInt('sort_order') ?? 0);
    }

    /**
     * A variant's option values, option display name → value label, in the variant's order.
     *
     * @return array<string, string>
     */
    private static function options(Node $variant): array
    {
        $options = [];
        foreach ($variant->list('option_values') as $value) {
            $options[$value->string('option_display_name')] = $value->string('label');
        }

        return $options;
    }

    /** @return list<int> the product's category ids (BigCommerce sends them as JSON numbers) */
    private static function categoryIds(Node $product): array
    {
        $ids = [];
        $categories = $product->raw()['categories'] ?? [];
        foreach (is_array($categories) ? $categories : [] as $id) {
            $ids[] = match (true) {
                is_int($id) => $id,
                is_float($id) && $id === floor($id) => (int) $id,
                default => throw new SourceError("{$product->id()}.categories has a non-integer category id."),
            };
        }

        return array_values(array_unique($ids));
    }

    /**
     * The thumbnail image first, then the others by sort order; each at its largest size.
     *
     * @return list<array{url: string, alt: ?string}>
     */
    private static function images(Node $product): array
    {
        $images = $product->list('images');
        usort($images, static fn(Node $a, Node $b): int => [($b->raw()['is_thumbnail'] ?? false) === true, $a->optionalInt('sort_order') ?? 0, $a->optionalInt('id') ?? 0]
            <=> [($a->raw()['is_thumbnail'] ?? false) === true, $b->optionalInt('sort_order') ?? 0, $b->optionalInt('id') ?? 0]);
        $mapped = [];
        foreach ($images as $image) {
            $url = $image->optionalString('url_zoom') ?? $image->optionalString('url_standard') ?? $image->optionalString('image_url');
            if ($url !== null) {
                $mapped[] = ['url' => $url, 'alt' => $image->optionalString('description')];
            }
        }

        return $mapped;
    }
}
