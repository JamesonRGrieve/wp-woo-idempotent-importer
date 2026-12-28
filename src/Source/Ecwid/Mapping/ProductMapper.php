<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Ecwid\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\ProductOptionsContract;
use IdempotentImporter\Mapping\SquareLimits;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Mapping\VariantAttributes;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Support\Decimal;

/**
 * A product → a WooCommerce product. A product without variations is a simple product; one with variations
 * (`combinations`) is a variable product whose variations are identified by their Ecwid ids (see
 * Fields::variantId) and whose attributes are the options each variation selects. A compare-to (pre-sale)
 * price above the price makes it the regular price and the price the sale price. Stock follows `unlimited`
 * (unlimited: unmanaged) and `quantity`; pre-orders (`ALLOW_PREORDER`) allow backorders. A product that
 * needs no shipping is virtual; one that isn't taxable is untaxed. Weights are in the store's unit (carats
 * have no WooCommerce unit: the weight is then meta). The UPC attribute is the GTIN, the brand attribute the
 * WooCommerce brand. Images are the media images, the main one first, at full size with their alt text. A
 * disabled product is kept private. The old storefront URL redirects to it. The subtitle, every attribute,
 * the options (with their price modifiers), wholesale prices, dimensions, shipping settings, files, purchase
 * limits, subscription and tax settings, related products and the other product and variation details are
 * mirrored as meta. A gift card is Unsupported. Favorites and review counts are volatile and not mirrored.
 */
final class ProductMapper implements Mapper
{
    public const GENERATED_SKU_PREFIX = 'ecwid-';

    private const VERSION = 3;
    private const UPC = 'UPC';
    private const BRAND = 'BRAND';
    private const PREORDER = 'ALLOW_PREORDER';
    private const DETAILS = [
        'subtitle', 'attributes', 'options', 'wholesalePrices', 'dimensions', 'volume', 'shipping', 'files', 'tax',
        'defaultCategoryId', 'productClassId', 'warningLimit', 'minPurchaseQuantity', 'maxPurchaseQuantity',
        'outOfStockVisibilityBehaviour', 'subscriptionSettings', 'isSampleProduct', 'discountsAllowed',
        'externalReferenceId', 'showOnFrontpage', 'relatedProducts', 'compositeComponents', 'url', 'weight', 'sku',
    ];
    private const VARIATION_DETAILS = [
        'combinationNumber', 'attributes', 'wholesalePrices', 'dimensions', 'volume', 'warningLimit',
        'minPurchaseQuantity', 'maxPurchaseQuantity', 'outOfStockVisibilityBehaviour', 'weight',
    ];
    /** Ecwid's option types. Its date field also asks for a time, which the companion's doesn't. */
    private const OPTION_TYPES = [
        'SELECT' => ProductOptionsContract::CHOICE,
        'RADIO' => ProductOptionsContract::CHOICE,
        'SIZE' => ProductOptionsContract::CHOICE,
        'SWATCHES' => ProductOptionsContract::CHOICE,
        'CHECKBOX' => ProductOptionsContract::CHECKBOXES,
        'TEXTFIELD' => ProductOptionsContract::TEXT,
        'TEXTAREA' => ProductOptionsContract::TEXTAREA,
        'DATE' => ProductOptionsContract::DATE,
        'FILES' => ProductOptionsContract::FILE,
    ];
    private const DATE_TYPE = 'DATE';
    private const PERCENT = 'PERCENT';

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
        if (($node->raw()['isGiftCard'] ?? false) === true) {
            throw new Unsupported("\"{$title}\" is a gift card; WooCommerce sells gift cards only through a gift-card plugin.");
        }
        $productId = Fields::sourceId($node);
        $combinations = $node->list('combinations');
        usort($combinations, static fn(Node $a, Node $b): int => [$a->optionalInt('combinationNumber') ?? 0, $a->int('id')] <=> [$b->optionalInt('combinationNumber') ?? 0, $b->int('id')]);
        $simple = $combinations === [];
        $unit = Fields::weightUnit($node->optionalString('weight_unit'));
        $variants = $simple
            ? [$this->variant($node, $node, $productId, null, $title, $unit)]
            : array_map(fn(Node $combination): array => $this->variant($node, $combination, $productId, $combination->int('id'), $title, $unit), $combinations);

        [$options, $optionWarnings] = self::productOptions($node, $title, $combinations);

        return new Desired(Kind::Product, $node->id(), [
            'title' => $title,
            'slug' => Fields::slug($node, $title),
            'description_html' => $node->optionalString('description') ?? '',
            'status' => ($node->raw()['enabled'] ?? true) === false ? 'private' : 'publish',
            'catalog_visibility' => 'visible',
            'published_at' => null,
            'created_at' => Fields::time($node, 'created'),
            'tags' => [],
            'collections' => array_map(Fields::categoryId(...), $node->ints('categoryIds')),
            'images' => self::images($node),
            'attributes' => $simple ? [] : VariantAttributes::fromVariants($variants),
            'variants' => $variants,
            'simple' => $simple,
            'seo' => ['title' => $node->optionalString('seoTitle'), 'description' => $node->optionalString('seoDescription')],
            'brand' => Fields::attribute($node, self::BRAND),
            'product_options' => $options,
            'plan_only' => PlanMapper::only($node),
            'product' => [...$node->only(self::DETAILS), 'weight_unit' => $node->optionalString('weight_unit')],
            'variation_details' => array_combine(
                array_map(static fn(Node $combination): string => (string) $combination->int('id'), $combinations),
                array_map(static fn(Node $combination): array => $combination->only(self::VARIATION_DETAILS), $combinations),
            ),
        ], Fields::legacyPaths($node->optionalString('url')), [...self::warnings($node, $title, $variants, $unit), ...$optionWarnings]);
    }

    /**
     * One variant: the product itself (no variations) or one of its variations, which falls back to the
     * product for what it doesn't set (price, stock policy, weight, pre-orders).
     *
     * @return array<string, mixed>
     */
    private function variant(Node $product, Node $source, string $productId, ?int $combinationId, string $title, ?string $unit): array
    {
        $options = [];
        foreach ($combinationId === null ? [] : $source->list('options') as $option) {
            $options[$option->string('name')] = $option->string('value');
        }
        $sku = $source->optionalString('sku');
        if ($sku === null && $this->generateMissingSkus) {
            $sku = self::GENERATED_SKU_PREFIX . ($combinationId ?? $productId);
        }
        $price = ($combinationId === null ? PlanMapper::oncePrice($product) : null) ?? $source->optionalDecimal('price') ?? $product->decimal('price');
        $compareTo = Fields::setAmount($source, 'compareToPrice');
        [$regular, $sale] = $compareTo !== null && Decimal::compare($compareTo, $price) > 0 ? [$compareTo, $price] : [$price, null];
        $unlimited = $source->raw()['unlimited'] ?? $product->raw()['unlimited'] ?? true;
        $weight = Fields::setAmount($source, 'weight') ?? ($combinationId === null ? null : Fields::setAmount($product, 'weight'));
        $outOfStock = $source->optionalString('outOfStockVisibilityBehaviour') ?? $product->optionalString('outOfStockVisibilityBehaviour');

        return [
            'gid' => Fields::variantId($productId, $combinationId),
            'title' => $options === [] ? $title : implode(' / ', $options),
            'position' => $source->optionalInt('combinationNumber') ?? 1,
            'sku' => $sku,
            'gtin' => Fields::attribute($source, self::UPC),
            'regular_price' => $regular,
            'sale_price' => $sale,
            'cost' => $combinationId === null ? Fields::setAmount($product, 'costPrice') : null,
            'weight' => $unit === null || $weight === null ? null : ['value' => Decimal::normalise($weight), 'unit' => $unit],
            'virtual' => ($product->raw()['isShippingRequired'] ?? true) === false,
            'taxable' => ($product->child('tax')?->raw()['taxable'] ?? true) !== false,
            'manage_stock' => $unlimited !== true,
            'stock_quantity' => $unlimited === true ? null : $source->optionalInt('quantity') ?? 0,
            'backorders' => $outOfStock === self::PREORDER,
            'image' => $combinationId === null ? null : $source->optionalString('originalImageUrl'),
            'options' => $options,
            'origin_country' => null,
            'origin_province' => null,
            'hs_code' => null,
            'meta' => [],
        ];
    }

    /**
     * The media images, the main one first, at full size with their alt text; else the main image alone.
     *
     * @return list<array{url: string, alt: ?string}>
     */
    private static function images(Node $product): array
    {
        $images = $product->child('media')?->list('images') ?? [];
        usort($images, static fn(Node $a, Node $b): int => self::isMain($b) <=> self::isMain($a));
        $mapped = array_map(static fn(Node $image): array => ['url' => $image->string('imageOriginalUrl'), 'alt' => $image->child('alt')?->optionalString('main')], $images);
        $main = $product->optionalString('originalImageUrl');

        return $mapped === [] && $main !== null ? [['url' => $main, 'alt' => null]] : $mapped;
    }

    private static function isMain(Node $image): bool
    {
        return ($image->raw()['isMain'] ?? false) === true;
    }

    /**
     * The options that make no variation: all of a product without variations, else those its variations don't name. Ecwid
     * gives options no id, so an option is told apart by its name.
     *
     * @param list<Node> $combinations
     *
     * @return array{0: list<array{key: string, label: string, type: string, required: bool, choices: list<array{label: string, price: string, price_type: string}>, price: string, price_type: string, max_length: ?int}>|null, 1: list<string>}
     */
    private static function productOptions(Node $product, string $title, array $combinations): array
    {
        $varying = [];
        foreach ($combinations as $combination) {
            foreach ($combination->list('options') as $option) {
                $varying[$option->string('name')] = true;
            }
        }
        $options = [];
        $unknown = [];
        $warnings = [];
        foreach (is_array($product->raw()['options'] ?? null) ? $product->list('options') : [] as $option) {
            $name = $option->string('name');
            if (isset($varying[$name])) {
                continue;
            }
            $source = $option->optionalString('type') ?? '';
            $type = self::OPTION_TYPES[$source] ?? null;
            if ($type === null) {
                $unknown[] = $name;
                continue;
            }
            if ($source === self::DATE_TYPE) {
                $warnings[] = "\"{$title}\": Ecwid asks for a date and a time for its option \"{$name}\"; WooCommerce asks for the date only.";
            }
            $choices = in_array($type, [ProductOptionsContract::CHOICE, ProductOptionsContract::CHECKBOXES], true) && is_array($option->raw()['choices'] ?? null) ? $option->list('choices') : [];
            $options[] = ProductOptionsContract::option($name, $name, $type, ($option->raw()['required'] ?? false) === true, array_map(
                static fn(Node $choice): array => ProductOptionsContract::choice(
                    $choice->string('text'),
                    $choice->optionalDecimal('priceModifier') ?? '0',
                    $choice->optionalString('priceModifierType') === self::PERCENT ? ProductOptionsContract::PERCENT : ProductOptionsContract::FLAT,
                ),
                $choices,
            ));
        }
        [$options, $refused] = ProductOptionsContract::fit($title, $options, $unknown);

        return [$options, [...$warnings, ...$refused]];
    }

    /**
     * What WooCommerce can't hold of the product.
     *
     * @param list<array<string, mixed>> $variants
     *
     * @return list<string>
     */
    private static function warnings(Node $product, string $title, array $variants, ?string $unit): array
    {
        $warnings = SquareLimits::warnings($title, $variants);
        if ($unit === null && Fields::setAmount($product, 'weight') !== null) {
            $warnings[] = "\"{$title}\" is weighed in " . ($product->optionalString('weight_unit') ?? 'no unit') . ', which WooCommerce has no unit for; its weight is meta.';
        }
        if (is_array($product->raw()['wholesalePrices'] ?? null) && $product->raw()['wholesalePrices'] !== []) {
            $warnings[] = "\"{$title}\" has wholesale price tiers; WooCommerce has no tiered prices without a plugin, so they are meta.";
        }

        return $warnings;
    }
}
