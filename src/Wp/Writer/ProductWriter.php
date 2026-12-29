<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Writer;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Store\Link;
use IdempotentImporter\Wp\Companion\Bundles;
use IdempotentImporter\Wp\Companion\CatalogMode;
use IdempotentImporter\Wp\Companion\Composites;
use IdempotentImporter\Wp\Companion\PlanOnly;
use IdempotentImporter\Wp\Companion\PreOrders;
use IdempotentImporter\Wp\Companion\ProductOptions;
use IdempotentImporter\Wp\Companion\StockLocations;
use IdempotentImporter\Wp\CurrencyPrices;
use IdempotentImporter\Wp\CustomFieldValues;
use IdempotentImporter\Wp\GlobalAttributes;
use IdempotentImporter\Wp\Meta\MetaSync;
use IdempotentImporter\Wp\Meta\WcDataMeta;
use IdempotentImporter\Wp\Options;
use IdempotentImporter\Wp\Retirement;
use IdempotentImporter\Wp\Seo;
use IdempotentImporter\Wp\Terms;
use WC_Data_Exception;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;

/**
 * Products and their variations, attributes, images, categories, tags and brand. A product with no known
 * creation time (`published_at` and `created_at` null, as for Square catalog items) is dated when it is
 * first mirrored.
 */
final class ProductWriter implements Writer
{
    public const PRODUCT_TYPE_ATTRIBUTE = 'Product type';
    private const BRAND_TAXONOMY = 'product_brand';
    private const TAG_TAXONOMY = 'product_tag';
    private const DEFAULT_WEIGHT_UNIT = 'kg';
    /** WooCommerce's Cost of Goods field; the cost is always also kept as `_mirror_unit_cost` meta. */
    private const COST_OF_GOODS_FEATURE = 'cost_of_goods_sold';
    /** Mapped fields stored in native WooCommerce fields; the rest are mirrored as meta. */
    private const CONSUMED = [
        'title', 'slug', 'description_html', 'status', 'catalog_visibility', 'published_at', 'created_at',
        'tags', 'collections', 'images', 'attributes', 'variants', 'simple', 'seo', 'catalog', 'preorder', 'bundle',
        'composite', 'product_options', 'plan_only',
    ];

    public function __construct(
        private readonly Targets $targets,
        private readonly CatalogMode $catalogMode,
        private readonly PreOrders $preOrders,
        private readonly Bundles $bundles,
        private readonly Composites $composites,
        private readonly StockLocations $stockLocations,
        private readonly ProductOptions $productOptions,
        private readonly PlanOnly $planOnly,
    ) {}

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Product;
    }

    #[\Override]
    public function write(Desired $desired, ?Link $existing): int
    {
        $f = Values::of($desired);
        $simple = $f->bool('simple');
        $variants = $f->records('variants');
        $categoryIds = $this->targets->settings->syncs(Kind::Collection)
            ? $this->targets->requireAll(Kind::Collection, $f->strings('collections')) : null;
        $targetId = $existing === null ? 0 : $existing->targetId;
        $product = $simple ? new WC_Product_Simple($targetId) : new WC_Product_Variable($targetId);
        $product->set_name($f->string('title'));
        $product->set_slug($f->string('slug'));
        $product->set_description($this->targets->html->prepare($f->string('description_html')));
        $product->set_status($f->string('status'));
        $product->set_catalog_visibility($f->string('catalog_visibility'));
        $createdAt = $f->nullableString('published_at') ?? $f->nullableString('created_at');
        if ($createdAt !== null) {
            $product->set_date_created($createdAt);
        }
        if ($categoryIds !== null) {
            $product->set_category_ids($categoryIds);
        }
        $product->set_tag_ids(Terms::idsByName(self::TAG_TAXONOMY, $f->strings('tags')));
        $this->images($product, $f->records('images'));
        $this->variationImages($product->get_id(), $variants);
        $product->set_attributes($this->attributes($f));
        if ($simple && isset($variants[0])) {
            $this->variantFields($product, $variants[0], $desired->gid);
        }
        $this->catalogMode->apply($product, $desired->gid, self::catalog($f->record('catalog'), $simple ? ($variants[0] ?? null) : null));
        $this->preOrders->apply($product, $desired->gid, $f->record('preorder') ?? ($simple ? ($variants[0] ?? null)?->record('preorder') : null));
        $this->bundles->apply($product, $desired->gid, $f->record('bundle'));
        $this->composites->apply($product, $desired->gid, $f->record('composite'));
        $this->productOptions->apply($product, $desired->gid, $f->records('product_options'));
        $this->planOnly->apply($product, $desired->gid, $f->raw('plan_only') === true || ($simple && isset($variants[0]) && $variants[0]->raw('plan_only') === true));
        if ($simple) {
            $this->stockLocations->apply($product, $desired->gid, $variants[0] ?? null);
        }
        $meta = new WcDataMeta($product);
        CustomFieldValues::posts('product', 'Imported product fields')->apply($meta, $f);
        MetaSync::mirror($meta, $desired->gid, $f, self::CONSUMED);
        Seo::write($meta, $f->seo());
        $id = $product->save();
        if ($existing === null) {
            // At once: a process that dies among the variations would otherwise leave a product that nobody knows of.
            $this->targets->links->save(Kind::Product, $desired->gid, $id);
        }
        $this->brand($id, $f->nullableString('brand'));
        if ($simple && isset($variants[0])) {
            $this->targets->links->save(Kind::Variant, $variants[0]->string('gid'), $id);
        } else {
            $this->variations($id, $variants);
        }

        return $id;
    }

    #[\Override]
    public function exists(int $targetId): bool
    {
        return wc_get_product($targetId) instanceof WC_Product;
    }

    #[\Override]
    public function retire(Link $link): void
    {
        $product = wc_get_product($link->targetId);
        Retirement::wcObject($product instanceof WC_Product ? $product : null);
    }

    /** @param list<Values> $images featured image first, then the gallery */
    private function images(WC_Product $product, array $images): void
    {
        $ids = array_map(
            fn(Values $image): int => $this->targets->media->inTime($image->string('url'), $image->nullableString('alt'), $product->get_id()),
            $images,
        );
        $product->set_image_id($ids[0] ?? '');
        $product->set_gallery_image_ids(array_slice($ids, 1));
    }

    /**
     * Adds the variations' pictures before the product is written: a step may end between two of them, but not later.
     *
     * @param list<Values> $variants
     */
    private function variationImages(int $productId, array $variants): void
    {
        foreach ($variants as $variant) {
            $image = $variant->nullableString('image');
            if ($image !== null) {
                $this->targets->media->inTime($image, null, $productId);
            }
        }
    }

    /** @return list<WC_Product_Attribute> */
    private function attributes(Values $f): array
    {
        $attributes = [];
        foreach ($f->records('attributes') as $option) {
            $attributes[] = GlobalAttributes::attribute($option->string('name'), $option->strings('values'), $option->int('position'), true);
        }
        $type = $f->nullableString('product_type');
        if ($type !== null) {
            $attributes[] = GlobalAttributes::attribute(self::PRODUCT_TYPE_ATTRIBUTE, [$type], count($attributes) + 1, false);
        }

        return $attributes;
    }

    /**
     * Writes every variant as a variation and disables (never deletes) variations Shopify no longer has.
     *
     * @param list<Values> $variants
     */
    private function variations(int $productId, array $variants): void
    {
        $kept = [];
        foreach ($variants as $variant) {
            $gid = $variant->string('gid');
            $variation = new WC_Product_Variation($this->targets->links->targetId(Kind::Variant, $gid) ?? 0);
            $variation->set_parent_id($productId);
            $variation->set_status('publish');
            $variation->set_menu_order($variant->int('position'));
            $attributes = [];
            foreach ($variant->stringMap('options') as $name => $value) {
                $attributes[GlobalAttributes::taxonomyName($name)] = GlobalAttributes::valueSlug($name, $value);
            }
            $variation->set_attributes($attributes);
            $image = $variant->nullableString('image');
            $variation->set_image_id($image === null ? '' : $this->targets->media->attachment($image, null, $productId));
            $this->variantFields($variation, $variant, $gid);
            $this->catalogMode->apply($variation, $gid, $variant->record('catalog'));
            $this->preOrders->apply($variation, $gid, $variant->record('preorder'));
            $this->stockLocations->apply($variation, $gid, $variant);
            $this->planOnly->apply($variation, $gid, $variant->raw('plan_only') === true);
            $id = $variation->save();
            $kept[] = $id;
            $this->targets->links->save(Kind::Variant, $gid, $id);
        }
        $product = wc_get_product($productId);
        foreach ($product instanceof WC_Product ? $product->get_children() : [] as $childId) {
            if (!in_array($childId, $kept, true)) {
                $orphan = new WC_Product_Variation($childId);
                $orphan->set_status('private');
                Retirement::mark(new WcDataMeta($orphan));
                $orphan->save();
            }
        }
    }

    /** The commerce fields of one variant (weight unit in WooCommerce's units), on a simple product or a variation. */
    private function variantFields(WC_Product $product, Values $variant, string $ownerGid): void
    {
        $this->unique($ownerGid, 'SKU', static fn() => $product->set_sku($variant->nullableString('sku') ?? ''));
        $gtin = $variant->nullableString('gtin');
        $this->unique($ownerGid, 'GTIN', static fn() => $product->set_global_unique_id($gtin ?? ''));
        $product->set_regular_price($variant->string('regular_price'));
        $product->set_sale_price($variant->nullableString('sale_price') ?? '');
        $product->set_virtual($variant->bool('virtual'));
        $product->set_tax_status($variant->bool('taxable') ? 'taxable' : 'none');
        $manageStock = $variant->bool('manage_stock');
        $product->set_manage_stock($manageStock);
        $product->set_backorders($variant->bool('backorders') ? 'yes' : 'no');
        if ($manageStock) {
            $product->set_stock_quantity($variant->nullableInt('stock_quantity') ?? 0);
        } else {
            $product->set_stock_status('instock');
        }
        $weight = $variant->record('weight');
        $product->set_weight($weight === null ? '' : (string) wc_get_weight(
            (float) $weight->string('value'),
            Options::string('woocommerce_weight_unit', self::DEFAULT_WEIGHT_UNIT),
            $weight->string('unit'),
        ));
        $cost = $variant->nullableString('cost');
        if (FeaturesUtil::feature_is_enabled(self::COST_OF_GOODS_FEATURE)) {
            $product->set_cogs_value($cost === null ? null : (float) $cost);
        }
        $meta = new WcDataMeta($product);
        CurrencyPrices::apply($meta, $variant);
        MetaSync::fields($meta, [
            '_mirror_variant_gid' => $variant->string('gid'),
            '_mirror_gtin' => $gtin,
            '_mirror_unit_cost' => $cost,
            '_mirror_origin_country' => $variant->nullableString('origin_country'),
            '_mirror_origin_province' => $variant->nullableString('origin_province'),
            '_mirror_hs_code' => $variant->nullableString('hs_code'),
        ]);
        if ($product instanceof WC_Product_Variation) {
            MetaSync::metafields($meta, $variant->metafields());
        }
    }

    /**
     * A simple product is its one variant, so the variant's flags (BigCommerce: purchasing disabled on the base
     * variant) join the product's: a hidden price or blocked purchase on either holds.
     */
    private static function catalog(?Values $product, ?Values $variant): ?Values
    {
        $own = $variant?->record('catalog');
        if ($product === null || $own === null) {
            return $product ?? $own;
        }
        $priceHidden = $product->bool('price_hidden') || $own->bool('price_hidden');
        $purchasable = $product->bool('purchasable') && $own->bool('purchasable');

        return new Values([
            'price_hidden' => $priceHidden,
            'price_label' => $priceHidden ? ($own->nullableString('price_label') ?? $product->nullableString('price_label')) : null,
            'purchasable' => $purchasable,
            'purchase_message' => $purchasable ? null : ($own->nullableString('purchase_message') ?? $product->nullableString('purchase_message')),
            'hidden' => false,
        ]);
    }

    /** Sets a field WooCommerce requires to be unique; a clash is reported (and the field left empty). */
    private function unique(string $gid, string $field, callable $set): void
    {
        try {
            $set();
        } catch (WC_Data_Exception $e) {
            $this->targets->log->warning("{$gid}: {$field} not set: {$e->getMessage()}");
        }
    }

    /** Vendor → WooCommerce Brands (core since 9.6); it is also mirrored as meta. */
    private function brand(int $productId, ?string $brand): void
    {
        if (taxonomy_exists(self::BRAND_TAXONOMY)) {
            wp_set_object_terms($productId, $brand === null ? [] : Terms::idsByName(self::BRAND_TAXONOMY, [$brand]), self::BRAND_TAXONOMY);
        }
    }
}
