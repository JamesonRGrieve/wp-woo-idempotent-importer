<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

/**
 * The fields of a mapped translation (Kind::CollectionTranslation, Kind::ProductTranslation), held in WooCommerce by the
 * wp-woo-polylang companion as a second category or product, linked to the one it translates. Only the words are here:
 * everything else is taken from the mirrored original when the translation is written.
 */
final class TranslationContract
{
    /** What of a product's variants changes without its translations changing: the companion keeps these in step. */
    private const SHARED = ['manage_stock' => null, 'stock_quantity' => null, 'backorders' => null, 'regular_price' => null, 'sale_price' => null];

    /**
     * @param string $of the gid of the category or product it translates
     * @param string $from the language of the original
     * @param string $language the language of the translation; both as the source writes them (`fr`, `fr-CA`)
     * @param string $slug a category's, which must differ from its original's; a product's may not
     * @param array{title: ?string, description: ?string} $seo
     * @param array<string, array<string, string>> $options option name → value → the value in the language
     * @param string $revision changes when something of the original does that its translation repeats
     *
     * @return array<string, mixed>
     */
    public static function translation(string $of, string $from, string $language, string $name, string $slug, string $description, array $seo, array $options = [], string $revision = ''): array
    {
        return [
            'of' => $of,
            'from' => $from,
            'language' => $language,
            'name' => $name,
            'slug' => $slug,
            'description_html' => $description,
            'seo' => $seo,
            'options' => $options,
            'revision' => $revision,
        ];
    }

    /** The identity of a translation: its original's, with the language. */
    public static function gid(string $of, string $language): string
    {
        return "{$of}@{$language}";
    }

    /** The slug of a category or option value in a language. WordPress gives no two of them the same one. */
    public static function termSlug(string $slug, string $language): string
    {
        return $slug . '-' . strtolower(str_replace('_', '-', $language));
    }

    /** The revision of a mapped original, without its stock and prices. */
    public static function revision(Desired $original): string
    {
        $fields = $original->fields;
        $variants = $fields['variants'] ?? [];
        $fields['variants'] = array_map(static fn(mixed $variant): mixed => is_array($variant) ? [...$variant, ...self::SHARED] : $variant, is_array($variants) ? $variants : []);

        return Hasher::hash(new Desired($original->kind, $original->gid, $fields), 0);
    }
}
