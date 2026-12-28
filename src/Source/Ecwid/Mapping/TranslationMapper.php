<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Ecwid\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\Slugs;
use IdempotentImporter\Mapping\TranslationContract;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;

/**
 * A category or product in another of the store's languages (`…Translated`) → its translation. A text without a
 * translation keeps the store's own words, as Ecwid's storefront does.
 */
final class TranslationMapper implements Mapper
{
    private const VERSION = 1;
    /** Ecwid spells a category's this way. */
    private const CATEGORY_SEO_DESCRIPTION = 'seoDecriptionTranslated';
    private const SEO_DESCRIPTION = 'seoDescriptionTranslated';

    /** @param Mapper $original maps what is translated: a category or a product */
    public function __construct(private readonly Kind $kind, private readonly Mapper $original) {}

    #[\Override]
    public function kind(): Kind
    {
        return $this->kind;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    /**
     * The languages, of those the store has on, that something is named in besides the store's own.
     *
     * @param list<string> $enabled
     *
     * @return list<string>
     */
    public static function languages(Node $item, array $enabled, string $own): array
    {
        return array_values(array_filter($enabled, static fn(string $language): bool => $language !== $own && self::text($item, 'nameTranslated', $language) !== null));
    }

    #[\Override]
    public function map(Node $node): ?Desired
    {
        $item = $node->requiredChild('item');
        $language = $node->string('language');
        $original = $this->original->map($item);
        if ($original === null) {
            return null;
        }
        $category = $this->kind === Kind::CollectionTranslation;
        $name = self::text($item, 'nameTranslated', $language) ?? $item->string('name');
        $slug = Slugs::fromTitle($name);

        return new Desired($this->kind, $node->id(), TranslationContract::translation(
            $item->id(),
            $node->string('from'),
            $language,
            $name,
            $category ? TranslationContract::termSlug($slug, $language) : $slug,
            self::text($item, 'descriptionTranslated', $language) ?? $item->optionalString('description') ?? '',
            [
                'title' => self::text($item, 'seoTitleTranslated', $language),
                'description' => self::text($item, $category ? self::CATEGORY_SEO_DESCRIPTION : self::SEO_DESCRIPTION, $language),
            ],
            $category ? [] : self::options($item, $language),
            TranslationContract::revision($original),
        ));
    }

    /** @return array<string, array<string, string>> */
    private static function options(Node $product, string $language): array
    {
        $options = [];
        foreach ($product->list('combinations') as $combination) {
            foreach ($combination->list('options') as $option) {
                $value = self::text($option, 'valueTranslated', $language);
                if ($value !== null) {
                    $options[$option->string('name')][$option->string('value')] = $value;
                }
            }
        }

        return $options;
    }

    private static function text(Node $node, string $field, string $language): ?string
    {
        $text = $node->child($field)?->optionalString($language);

        return $text === null || trim($text) === '' ? null : $text;
    }
}
