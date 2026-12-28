<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Magento\Mapping;

use IdempotentImporter\Mapping\BundleContract;
use IdempotentImporter\Mapping\CompositeContract;
use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\LocationStockContract;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\ProductOptionsContract;
use IdempotentImporter\Mapping\Slugs;
use IdempotentImporter\Mapping\SquareLimits;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Mapping\VariantAttributes;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Magento\MagentoReader;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Support\Decimal;

/**
 * A product → a WooCommerce product. A simple, virtual or downloadable product is a simple product (virtual
 * for the latter two); a configurable product is a variable product whose variations are its enabled child
 * products on the store's website, identified by their product ids (see Fields::variantId), with the
 * configurable attributes' option labels as attribute values. Prices are the store's base prices; a special
 * price below the price is the sale price. Stock follows each product's stock item (Magento's defaults, stock
 * managed and no backorders, where it uses the configuration). A disabled product is kept private; Magento's
 * visibility (catalog, search, both) is WooCommerce's catalog visibility. Images are the enabled gallery images,
 * the base image first. Its url key is the slug and its old URL (url key + .html) redirects to it. A bundle
 * is a simple product with its items as `bundle` (BundleContract), sold by wp-woo-bundles, or, when it offers a
 * choice of products, as `composite` (CompositeContract), sold by wp-woo-composite-products. Grouped and gift
 * card products have no exact equivalent (Unsupported); a product not on the
 * store's website maps to nothing. Custom options, tier prices, downloadable links, videos, the other
 * attributes and stock settings are mirrored as meta.
 */
final class ProductMapper implements Mapper
{
    public const GENERATED_SKU_PREFIX = 'magento-';

    private const VERSION = 5;
    /** A source item's status: 1 is in stock. */
    private const OUT_OF_STOCK = 0;
    private const WHOLE_PERCENT = '100';
    /** Bundle option types a buyer can pick several products of. */
    private const SEVERAL_CHOICES = ['checkbox', 'multi'];
    private const BUNDLE = 'bundle';
    /** Magento's custom option types; a time alone has no field in the companion. */
    private const OPTION_TYPES = [
        'field' => ProductOptionsContract::TEXT,
        'area' => ProductOptionsContract::TEXTAREA,
        'file' => ProductOptionsContract::FILE,
        'drop_down' => ProductOptionsContract::CHOICE,
        'radio' => ProductOptionsContract::CHOICE,
        'checkbox' => ProductOptionsContract::CHECKBOXES,
        'multiple' => ProductOptionsContract::CHECKBOXES,
        'date' => ProductOptionsContract::DATE,
        'date_time' => ProductOptionsContract::DATE,
    ];
    private const DATE_TIME = 'date_time';
    private const PERCENT = 'percent';
    /** A bundle's price_type attribute for a fixed price (otherwise its price is its items'). */
    private const FIXED_PRICE = '1';
    private const SIMPLE_TYPES = ['simple', 'virtual', 'downloadable'];
    private const VIRTUAL_TYPES = ['virtual', 'downloadable'];
    private const DISABLED = 2;
    private const IMAGE = 'image';
    private const NOT_TAXABLE = '0';
    /** Magento visibility → WooCommerce catalog visibility (1, "not visible individually", is a child product). */
    private const VISIBILITY = [2 => 'catalog', 3 => 'search', 4 => 'visible'];
    private const DETAILS = ['sku', 'type_id', 'attribute_set_id', 'status', 'visibility', 'updated_at', 'options', 'tier_prices', 'product_links'];
    private const EXTENSION_DETAILS = [
        'website_ids', 'category_links', 'stock_item', 'configurable_product_options', 'configurable_product_links',
        'downloadable_product_links', 'downloadable_product_samples',
    ];
    /** Attributes mapped to WooCommerce fields; the others are mirrored as meta. */
    private const MAPPED_ATTRIBUTES = ['description', 'url_key', 'meta_title', 'meta_description', 'special_price', 'cost', 'category_ids'];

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
    public function map(Node $node): ?Desired
    {
        $title = $node->optionalString('name') ?? $node->string('sku');
        $type = $node->string('type_id');
        $store = $node->requiredChild('store');
        if (!self::onWebsite($node, $store)) {
            return null;
        }
        $contents = $type === self::BUNDLE ? self::contents($node, $title) : null;
        $simple = in_array($type, self::SIMPLE_TYPES, true) || $contents !== null;
        if (!$simple && $type !== MagentoReader::CONFIGURABLE) {
            throw new Unsupported("\"{$title}\" is a Magento {$type} product, which has no exact WooCommerce equivalent.");
        }
        $weightUnit = Fields::weightUnit($store->optionalString('weight_unit'));
        $variants = $simple
            ? [$this->variant($node, $node, (int) Fields::sourceId($node), $title, 1, $weightUnit, [])]
            : $this->children($node, $title, $weightUnit);
        if ($contents !== null) {
            $variants = array_map(static fn(array $variant): array => self::bundled($variant, $node), $variants);
        }
        if ($variants === []) {
            throw new Unsupported("\"{$title}\" is a configurable product with no enabled child products, so nothing of it can be sold.");
        }
        $attributes = Fields::customAttributes($node);
        $urlKey = Fields::attribute($attributes, 'url_key');
        $extension = $node->child('extension_attributes');
        [$options, $optionWarnings] = self::productOptions($node, $title);

        return new Desired(Kind::Product, $node->id(), [
            'title' => $title,
            'slug' => $urlKey ?? Slugs::fromTitle($title),
            'description_html' => Fields::attribute($attributes, 'description') ?? '',
            'status' => $node->optionalInt('status') === self::DISABLED ? 'private' : 'publish',
            'catalog_visibility' => self::VISIBILITY[$node->optionalInt('visibility') ?? 0] ?? 'visible',
            'published_at' => null,
            'created_at' => Fields::time($node, 'created_at'),
            'tags' => [],
            'collections' => array_map(Fields::categoryId(...), self::categoryIds($node, $store)),
            'images' => self::images($node, $store->string('media_url')),
            'attributes' => $simple ? [] : VariantAttributes::fromVariants($variants),
            'variants' => $variants,
            'simple' => $simple,
            'seo' => ['title' => Fields::attribute($attributes, 'meta_title'), 'description' => Fields::attribute($attributes, 'meta_description')],
            'brand' => null,
            'weight' => $node->optionalDecimal('weight'),
            'weight_unit' => $store->optionalString('weight_unit'),
            'custom_attributes' => array_diff_key($attributes, array_flip(self::MAPPED_ATTRIBUTES)),
            'product' => [...Fields::details($node, self::DETAILS), ...($extension === null ? [] : Fields::details($extension, self::EXTENSION_DETAILS))],
            'variant_details' => $simple ? [] : self::childDetails($node),
            'bundle' => $contents['bundle'] ?? null,
            'composite' => $contents['composite'] ?? null,
            'product_options' => $options,
        ], Fields::legacyPaths($urlKey), [...self::warnings($node, $title, $variants, $weightUnit), ...($contents['warnings'] ?? []), ...$optionWarnings]);
    }

    /**
     * The enabled child products on the store's website, each with its configurable attributes' option labels.
     *
     * @return list<array<string, mixed>>
     */
    private function children(Node $product, string $title, ?string $weightUnit): array
    {
        $store = $product->requiredChild('store');
        $attributes = [];
        foreach ($product->list('attributes') as $attribute) {
            $attributes[$attribute->int('attribute_id')] = $attribute;
        }
        $options = $product->requiredChild('extension_attributes')->list('configurable_product_options');
        usort($options, static fn(Node $a, Node $b): int => ($a->optionalInt('position') ?? 0) <=> ($b->optionalInt('position') ?? 0));
        $variants = [];
        foreach ($product->list('children') as $child) {
            if ($child->optionalInt('status') === self::DISABLED || !self::onWebsite($child, $store)) {
                continue;
            }
            $values = Fields::customAttributes($child);
            $chosen = [];
            foreach ($options as $option) {
                $attribute = $attributes[(int) $option->string('attribute_id')] ?? throw new SourceError("{$product->id()} names attribute {$option->string('attribute_id')}, which wasn't read.");
                $label = $option->optionalString('label') ?? $attribute->optionalString('default_frontend_label') ?? $attribute->string('attribute_code');
                $chosen[$label] = self::optionLabel($attribute, Fields::attribute($values, $attribute->string('attribute_code')), $child);
            }
            $variants[] = $this->variant($product, $child, $child->int('id'), $title, count($variants) + 1, $weightUnit, $chosen);
        }

        return $variants;
    }

    /**
     * One variant: the product itself (simple) or one of its child products (configurable), $id being the
     * Magento id of the product sold.
     *
     * @param array<string, string> $options
     *
     * @return array<string, mixed>
     */
    private function variant(Node $product, Node $sold, int $id, string $title, int $position, ?string $weightUnit, array $options): array
    {
        $attributes = Fields::customAttributes($sold);
        $price = $sold->optionalDecimal('price') ?? throw new SourceError("Magento product {$id} has no price.");
        $special = Fields::attribute($attributes, 'special_price');
        $stock = $sold->child('extension_attributes')?->child('stock_item');
        $manageStock = $stock !== null && (($stock->raw()['use_config_manage_stock'] ?? true) === true || ($stock->raw()['manage_stock'] ?? false) === true);
        $levels = $manageStock ? self::locationStock($product, $sold->string('sku')) : null;
        $weight = $sold->optionalDecimal('weight') ?? $product->optionalDecimal('weight');
        $virtual = in_array($sold->optionalString('type_id'), self::VIRTUAL_TYPES, true);
        $sku = $sold->string('sku');
        $images = self::images($sold, $product->requiredChild('store')->string('media_url'));

        return [
            'gid' => Fields::variantId($id),
            'title' => $options === [] ? $title : implode(' / ', $options),
            'position' => $position,
            'sku' => $sku !== '' ? $sku : ($this->generateMissingSkus ? self::GENERATED_SKU_PREFIX . $id : null),
            'gtin' => null,
            'regular_price' => $price,
            'sale_price' => $special !== null && is_numeric($special) && Decimal::compare(Decimal::of($special), $price) < 0 ? Decimal::of($special) : null,
            'cost' => self::cost($attributes),
            'weight' => $virtual || $weightUnit === null || $weight === null || Decimal::isZero($weight) ? null : ['value' => $weight, 'unit' => $weightUnit],
            'virtual' => $virtual,
            'taxable' => Fields::attribute($attributes, 'tax_class_id') !== self::NOT_TAXABLE,
            'manage_stock' => $manageStock,
            // A stock item counts the default source only.
            'stock_quantity' => $stock === null || !$manageStock ? null : ($levels === null ? max(0, Fields::quantity($stock, 'qty')) : array_sum(array_map(static fn(array $level): int => $level['sellable'] ? $level['quantity'] : 0, $levels))),
            'location_stock' => $levels,
            'backorders' => $stock !== null && ($stock->raw()['use_config_backorders'] ?? true) !== true && ($stock->optionalInt('backorders') ?? 0) > 0,
            'image' => $options === [] ? null : $images[0]['url'] ?? null,
            'options' => $options,
            'origin_country' => Fields::attribute($attributes, 'country_of_manufacture'),
            'origin_province' => null,
            'hs_code' => null,
            'meta' => [],
        ];
    }

    /**
     * What a SKU has at each source it is assigned to, in a store with several; an item marked out of stock has nothing to
     * sell. Null in a store with one source, and for a SKU assigned to none.
     *
     * @return list<array{key: string, name: string, quantity: int, sellable: bool}>|null
     */
    private static function locationStock(Node $product, string $sku): ?array
    {
        $sources = [];
        foreach ($product->list('sources') as $source) {
            $sources[$source->string('code')] = $source;
        }
        $levels = [];
        foreach ($product->list('source_items') as $item) {
            $source = $sources[$item->string('source_code')] ?? null;
            if ($source !== null && mb_strtolower($item->string('sku')) === mb_strtolower($sku)) {
                $quantity = $item->optionalInt('status') === self::OUT_OF_STOCK ? 0 : max(0, Fields::quantity($item, 'quantity'));
                $levels[] = LocationStockContract::level($source->string('code'), $source->optionalString('name'), $quantity, ($source->raw()['sells'] ?? false) === true);
            }
        }

        return LocationStockContract::stock($levels);
    }

    /**
     * A bundle product's contents, by SKU. When each option offers one product they are a bundle's items, optional unless
     * the option is required; when any offers a choice, every option is a slot of a composite. Priced by the products
     * unless the bundle has a fixed price; a special price is a percentage of either.
     *
     * @return array{bundle: array<string, mixed>|null, composite: array<string, mixed>|null, warnings: list<string>}
     */
    private static function contents(Node $product, string $title): array
    {
        $attributes = Fields::customAttributes($product);
        $fixed = Fields::attribute($attributes, 'price_type') === self::FIXED_PRICE;
        $special = self::bundleSpecial($attributes);
        $discount = $fixed || $special === null ? 0.0 : (float) Decimal::subtract(self::WHOLE_PERCENT, $special);
        $position = static fn(Node $a, Node $b): int => ($a->optionalInt('position') ?? 0) <=> ($b->optionalInt('position') ?? 0);
        $options = $product->child('extension_attributes')?->list('bundle_product_options') ?? [];
        usort($options, $position);
        $warnings = [];
        $items = [];
        $slots = [];
        $choice = false;
        foreach ($options as $option) {
            $name = $option->optionalString('title') ?? '';
            $required = ($option->raw()['required'] ?? false) === true;
            $links = $option->list('product_links');
            usort($links, $position);
            if ($links === [] && $required) {
                throw new Unsupported("\"{$title}\" is a Magento bundle whose required option \"{$name}\" has no products, so it can't be bought.");
            }
            foreach ($links as $link) {
                if ($fixed && !Decimal::isZero($link->optionalDecimal('price'))) {
                    throw new Unsupported("\"{$title}\" is a Magento bundle with a fixed price that charges extra for products of its option \"{$name}\"; WooCommerce would sell it without the extra.");
                }
                if (($link->optionalInt('can_change_quantity') ?? 0) !== 0) {
                    $warnings["quantity {$name}"] = "\"{$title}\": Magento lets buyers change how many of its option \"{$name}\" they take; WooCommerce sells the default quantity.";
                }
                $items[] = BundleContract::item(null, $link->string('sku'), self::linkQuantity($link), !$required);
            }
            $choice = $choice || count($links) > 1;
            if (count($links) > 1 && in_array($option->optionalString('type'), self::SEVERAL_CHOICES, true)) {
                foreach ($links as $index => $link) {
                    $slots[] = self::slot($option, "{$name}: {$link->string('sku')}", [$link], true, $discount, "-{$index}");
                }
                if ($required) {
                    $warnings["several {$name}"] = "\"{$title}\": Magento asks for at least one product of its option \"{$name}\"; WooCommerce doesn't insist on one.";
                }
            } elseif ($links !== []) {
                if (count(array_unique(array_map(self::linkQuantity(...), $links))) > 1) {
                    throw new Unsupported("\"{$title}\" is a Magento bundle whose option \"{$name}\" offers its products in different quantities; a WooCommerce composite has one quantity per choice.");
                }
                $slots[] = self::slot($option, $name, $links, !$required, $discount);
            }
        }
        if ($items === []) {
            throw new Unsupported("\"{$title}\" is a Magento bundle with no items.");
        }

        return [
            'bundle' => $choice ? null : BundleContract::bundle($items, $fixed ? BundleContract::FIXED : BundleContract::SUM, $discount),
            'composite' => $choice ? CompositeContract::composite($slots, $fixed ? CompositeContract::FIXED : CompositeContract::PER_ITEM) : null,
            'warnings' => array_values($warnings),
        ];
    }

    /**
     * @param list<Node> $links
     *
     * @return array{key: string, title: string, skus: list<string>, default: ?string, quantity: int, optional: bool, discount: float}
     */
    private static function slot(Node $option, string $title, array $links, bool $optional, float $discount, string $suffix = ''): array
    {
        $default = null;
        foreach ($links as $link) {
            $default ??= ($link->raw()['is_default'] ?? false) === true ? $link->string('sku') : null;
        }

        return CompositeContract::component(
            "option-{$option->int('option_id')}{$suffix}",
            $title === '' ? "Option {$option->int('option_id')}" : $title,
            array_map(static fn(Node $link): string => $link->string('sku'), $links),
            $default,
            self::linkQuantity($links[0]),
            $optional,
            $discount,
        );
    }

    private static function linkQuantity(Node $link): int
    {
        return max(1, (int) round((float) ($link->optionalDecimal('qty') ?? '1')));
    }

    /**
     * A bundle's special price, which Magento keeps as a percentage of its price (80 sells it at 80%); null for none.
     *
     * @param array<string, mixed> $attributes
     */
    private static function bundleSpecial(array $attributes): ?string
    {
        $special = Fields::attribute($attributes, 'special_price');
        if ($special === null || !is_numeric($special)) {
            return null;
        }
        $percent = Decimal::of($special);

        return Decimal::isZero($percent) || Decimal::compare($percent, self::WHOLE_PERCENT) >= 0 ? null : $percent;
    }

    /**
     * A bundle's own price: a fixed price with its special percentage taken, or none when its products price it.
     *
     * @return array{regular_price: string, sale_price: ?string}
     */
    private static function bundlePrice(Node $product): array
    {
        $attributes = Fields::customAttributes($product);
        if (Fields::attribute($attributes, 'price_type') !== self::FIXED_PRICE) {
            return ['regular_price' => '0', 'sale_price' => null];
        }
        $price = $product->optionalDecimal('price') ?? '0';
        $special = self::bundleSpecial($attributes);

        return ['regular_price' => $price, 'sale_price' => $special === null ? null : Decimal::shift(Decimal::product($price, $special), -2)];
    }

    /** The label of the option a child product has for an attribute (the child stores the option's value id). */
    private static function optionLabel(Node $attribute, ?string $value, Node $child): string
    {
        foreach ($attribute->list('options') as $option) {
            if ($value !== null && $option->string('value') === $value) {
                return $option->string('label');
            }
        }
        throw new SourceError("Magento product {$child->int('id')} has no {$attribute->string('attribute_code')} option that its configurable product offers.");
    }

    /** @param array<string, mixed> $attributes */
    private static function cost(array $attributes): ?string
    {
        $cost = Fields::attribute($attributes, 'cost');

        return $cost === null || !is_numeric($cost) || Decimal::isZero(Decimal::of($cost)) ? null : Decimal::of($cost);
    }

    private static function onWebsite(Node $product, Node $store): bool
    {
        $websites = $product->child('extension_attributes')?->ints('website_ids');

        return $websites === null || in_array($store->int('website_id'), $websites, true);
    }

    /** @return list<int> the product's categories, without the store roots */
    private static function categoryIds(Node $product, Node $store): array
    {
        $roots = $store->ints('root_category_ids');
        $ids = [];
        foreach ($product->child('extension_attributes')?->list('category_links') ?? [] as $link) {
            $id = (int) $link->string('category_id');
            if (!in_array($id, $roots, true)) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The enabled gallery images, the base image first, then by position.
     *
     * @return list<array{url: string, alt: ?string}>
     */
    private static function images(Node $product, string $mediaUrl): array
    {
        $entries = array_values(array_filter(
            $product->list('media_gallery_entries'),
            static fn(Node $entry): bool => $entry->string('media_type') === self::IMAGE && ($entry->raw()['disabled'] ?? false) !== true && $entry->optionalString('file') !== null,
        ));
        usort($entries, static fn(Node $a, Node $b): int => [!in_array(self::IMAGE, $a->strings('types'), true), $a->optionalInt('position') ?? 0]
            <=> [!in_array(self::IMAGE, $b->strings('types'), true), $b->optionalInt('position') ?? 0]);

        return array_map(static fn(Node $entry): array => [
            'url' => Fields::productMediaUrl($mediaUrl, $entry->string('file')),
            'alt' => $entry->optionalString('label'),
        ], $entries);
    }

    /** @return array{0: list<array{key: string, label: string, type: string, required: bool, choices: list<array{label: string, price: string, price_type: string}>, price: string, price_type: string, max_length: ?int}>|null, 1: list<string>} its custom options, in their order, and a warning for each that can't be asked for */
    private static function productOptions(Node $product, string $title): array
    {
        $order = static fn(Node $a, Node $b): int => ($a->optionalInt('sort_order') ?? 0) <=> ($b->optionalInt('sort_order') ?? 0);
        $priceType = static fn(Node $priced): string => $priced->optionalString('price_type') === self::PERCENT ? ProductOptionsContract::PERCENT : ProductOptionsContract::FLAT;
        $sources = $product->list('options');
        usort($sources, $order);
        $options = [];
        $unknown = [];
        $warnings = [];
        foreach ($sources as $source) {
            $label = $source->string('title');
            $type = self::OPTION_TYPES[$source->string('type')] ?? null;
            if ($type === null) {
                $unknown[] = $label;
                continue;
            }
            if ($source->string('type') === self::DATE_TIME) {
                $warnings[] = "\"{$title}\": Magento asks for a date and a time for its option \"{$label}\"; WooCommerce asks for the date only.";
            }
            $values = is_array($source->raw()['values'] ?? null) ? $source->list('values') : [];
            usort($values, $order);
            $id = $source->optionalInt('option_id');
            $options[] = ProductOptionsContract::option(
                $id === null ? $label : "option-{$id}",
                $label,
                $type,
                ($source->raw()['is_require'] ?? false) === true,
                array_map(static fn(Node $value): array => ProductOptionsContract::choice($value->string('title'), $value->optionalDecimal('price') ?? '0', $priceType($value)), $values),
                $values === [] ? $source->optionalDecimal('price') ?? '0' : '0',
                $values === [] ? $priceType($source) : ProductOptionsContract::FLAT,
                $source->optionalInt('max_characters'),
            );
        }
        [$options, $refused] = ProductOptionsContract::fit($title, $options, $unknown);

        return [$options, [...$warnings, ...$refused]];
    }

    /** @return array<int, array<array-key, mixed>> child product id → its SKU, status, attributes and stock */
    private static function childDetails(Node $product): array
    {
        $details = [];
        foreach ($product->list('children') as $child) {
            $details[$child->int('id')] = [
                ...Fields::details($child, ['sku', 'status', 'visibility', 'weight', 'updated_at']),
                'stock_item' => $child->child('extension_attributes')?->child('stock_item')?->raw(),
                'custom_attributes' => Fields::customAttributes($child),
            ];
        }

        return $details;
    }

    /**
     * @param list<array<string, mixed>> $variants
     *
     * @return list<string>
     */
    private static function warnings(Node $product, string $title, array $variants, ?string $weightUnit): array
    {
        $warnings = SquareLimits::warnings($title, $variants);
        if ($product->list('tier_prices') !== []) {
            $warnings[] = "\"{$title}\" has tier or customer-group prices; WooCommerce has one price, so they are meta.";
        }
        $attributes = Fields::customAttributes($product);
        if (Fields::attribute($attributes, 'special_from_date') !== null || Fields::attribute($attributes, 'special_to_date') !== null) {
            $warnings[] = "\"{$title}\" has a special price with dates; the sale price is mirrored without them (they are meta).";
        }
        if (($product->child('extension_attributes')?->list('downloadable_product_links') ?? []) !== []) {
            $warnings[] = "\"{$title}\" is downloadable; its files aren't mirrored (its links are meta).";
        }
        if ($weightUnit === null && !Decimal::isZero($product->optionalDecimal('weight'))) {
            $warnings[] = "\"{$title}\" is weighed in a unit WooCommerce has no equivalent of; its weight is meta.";
        }

        return $warnings;
    }

    /**
     * A bundle's one variant: its stock is its items', as Magento keeps none of its own.
     *
     * @param array<string, mixed> $variant
     *
     * @return array<string, mixed>
     */
    private static function bundled(array $variant, Node $node): array
    {
        return [...$variant, ...self::bundlePrice($node), 'manage_stock' => false, 'stock_quantity' => null, 'location_stock' => null, 'backorders' => false];
    }
}
