<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Writer;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\TranslationContract;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Store\Link;
use IdempotentImporter\Support\Read;
use IdempotentImporter\Wp\Companion\Polylang;
use IdempotentImporter\Wp\Meta\MetaSync;
use IdempotentImporter\Wp\Meta\WcDataMeta;
use IdempotentImporter\Wp\Retirement;
use IdempotentImporter\Wp\Seo;
use WC_Meta_Data;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WooPolylang\Wp\Sync;
use WooPolylang\Wp\Translations;
use WP_Term;

/**
 * A product in another language (Mapping/TranslationContract) → a product of its own, linked to the original through
 * wp-woo-polylang, which keeps price, stock and SKU the same on both from then on. All but the words comes from the
 * original as it stands in WooCommerce: the companion copies either way when one is saved, so a translation written with
 * older values would put them back on the original.
 */
final class ProductTranslationWriter implements Writer
{
    private const CONSUMED = ['of', 'from', 'name', 'slug', 'description_html', 'seo', 'options', 'revision'];
    private const SKU = 'sku';
    /** Meta that says which source object a product mirrors: the translation has its own. */
    private const IDENTITY = [MetaSync::GID, MetaSync::DELETED, '_mirror_variant_gid', '_mirror_gtin'];

    public function __construct(private readonly Targets $targets) {}

    #[\Override]
    public function kind(): Kind
    {
        return Kind::ProductTranslation;
    }

    #[\Override]
    public function write(Desired $desired, ?Link $existing): int
    {
        $f = Values::of($desired);
        [$from, $language] = Polylang::languages($f);
        $of = $f->string('of');
        $originalId = $this->targets->require(Kind::Product, $of);
        $original = wc_get_product($originalId);
        if (!$original instanceof WC_Product) {
            throw new UnresolvedDependency("product {$of} is no longer in WooCommerce.");
        }
        $id = $existing === null ? 0 : $existing->targetId;
        $variable = $original instanceof WC_Product_Variable;
        $product = $variable ? new WC_Product_Variable($id) : new WC_Product_Simple($id);
        $values = self::values($original, $f, $from, $language);
        $product->set_name($f->string('name'));
        $product->set_slug($f->string('slug'));
        $product->set_description($this->targets->html->prepare($f->string('description_html')));
        $product->set_status($original->get_status('edit'));
        $product->set_catalog_visibility($original->get_catalog_visibility('edit'));
        $product->set_date_created($original->get_date_created('edit')?->getTimestamp());
        $product->set_image_id($original->get_image_id('edit'));
        $product->set_gallery_image_ids($original->get_gallery_image_ids('edit'));
        $product->set_category_ids(Polylang::terms($original->get_category_ids('edit'), $language));
        $product->set_attributes(self::attributes($original, $values));
        $this->shared($original, $product, $language);
        self::copyMeta($original, $product);
        $meta = new WcDataMeta($product);
        MetaSync::mirror($meta, $desired->gid, $f, self::CONSUMED);
        Seo::write($meta, $f->seo());
        $id = $product->save();
        $variations = $variable ? $this->variations($original, $id, $values, $language) : [];
        Polylang::link($originalId, $from, $id, $language);
        foreach ($variations as $variation) {
            Sync::fromProduct($variation);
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

    /**
     * The original's option values in the language.
     *
     * @return array<string, array<string, WP_Term>> attribute taxonomy → the original value's slug → its translation
     */
    private static function values(WC_Product $original, Values $f, string $from, string $language): array
    {
        $words = [];
        foreach (array_map(Read::array(...), Read::array($f->raw('options'))) as $name => $translated) {
            $words[mb_strtolower((string) $name)] = $translated;
        }
        $values = [];
        foreach ($original->get_attributes('edit') as $attribute) {
            if (!$attribute instanceof WC_Product_Attribute || !$attribute->is_taxonomy()) {
                continue;
            }
            $taxonomy = $attribute->get_name();
            $known = $words[mb_strtolower(wc_attribute_label($taxonomy))] ?? [];
            foreach (array_filter($attribute->get_terms() ?? [], static fn(mixed $term): bool => $term instanceof WP_Term) as $term) {
                $values[$taxonomy][$term->slug] = Polylang::value($term, $from, $language, TranslationContract::termSlug($term->slug, $language), Read::string($known[$term->name] ?? null));
            }
        }

        return $values;
    }

    /**
     * @param array<string, array<string, WP_Term>> $values
     *
     * @return list<WC_Product_Attribute>
     */
    private static function attributes(WC_Product $original, array $values): array
    {
        $attributes = [];
        foreach ($original->get_attributes('edit') as $attribute) {
            if (!$attribute instanceof WC_Product_Attribute) {
                continue;
            }
            $own = clone $attribute;
            if (isset($values[$attribute->get_name()])) {
                $own->set_options(array_values(array_map(static fn(WP_Term $term): int => $term->term_id, $values[$attribute->get_name()])));
            }
            $attributes[] = $own;
        }

        return $attributes;
    }

    /**
     * Writes a variation for each of the original's, and disables (never deletes) those it no longer has.
     *
     * @param array<string, array<string, WP_Term>> $values
     *
     * @return list<int> the original's variations
     */
    private function variations(WC_Product $original, int $productId, array $values, string $language): array
    {
        $originals = [];
        $kept = [];
        foreach ($original->get_children() as $childId) {
            $from = wc_get_product($childId);
            if (!$from instanceof WC_Product_Variation) {
                continue;
            }
            $known = wc_get_product(Translations::of($childId)[$language] ?? 0);
            $variation = $known instanceof WC_Product_Variation && $known->get_parent_id() === $productId ? $known : new WC_Product_Variation();
            $variation->set_parent_id($productId);
            $variation->set_status($from->get_status('edit'));
            $variation->set_menu_order($from->get_menu_order('edit'));
            $variation->set_image_id($from->get_image_id('edit'));
            $attributes = [];
            foreach (array_map(Read::string(...), $from->get_attributes('edit')) as $name => $value) {
                $name = (string) $name;
                $value ??= '';
                $attributes[$name] = isset($values[$name][$value]) ? $values[$name][$value]->slug : $value;
            }
            $variation->set_attributes($attributes);
            $this->shared($from, $variation, $language);
            self::copyMeta($from, $variation);
            $kept[] = $variation->save();
            $originals[] = $childId;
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

        return $originals;
    }

    /**
     * What the companion keeps the same on both. WooCommerce refuses a SKU twice until the two are linked, so a new
     * translation goes without one, and the companion gives it the original's when they are.
     */
    private function shared(WC_Product $original, WC_Product $translation, string $language): void
    {
        $props = array_map(static fn(mixed $value): mixed => $value ?? '', Sync::values($original));
        if ((Translations::of($original->get_id())[$language] ?? 0) !== $translation->get_id() || $translation->get_id() === 0) {
            unset($props[self::SKU]);
        }
        $result = $translation->set_props($props);
        if (is_wp_error($result)) {
            $this->targets->log->warning("Product {$original->get_id()} in {$language}: {$result->get_error_message()}");
        }
    }

    /** The original's meta (what the other companions keep on a product), but for its identity and its SEO texts. */
    private static function copyMeta(WC_Product $original, WC_Product $translation): void
    {
        $wanted = self::meta($original);
        foreach (array_keys(array_diff_key(self::meta($translation), $wanted)) as $key) {
            $translation->delete_meta_data($key);
        }
        foreach (array_keys($wanted) as $key) {
            $translation->update_meta_data($key, is_array($wanted[$key]) ? $wanted[$key] : Read::scalar($wanted[$key]) ?? '');
        }
    }

    /** @return array<string, mixed> */
    private static function meta(WC_Product $product): array
    {
        $values = [];
        foreach (array_filter($product->get_meta_data(), static fn(mixed $meta): bool => $meta instanceof WC_Meta_Data) as $meta) {
            $data = $meta->get_data();
            $key = Read::string($data['key'] ?? null);
            if ($key !== null && !in_array($key, [...self::IDENTITY, ...Seo::KEYS], true)) {
                $values = array_replace($values, [$key => $data['value'] ?? '']);
            }
        }

        return $values;
    }
}
