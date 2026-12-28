<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Etsy\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\TranslationContract;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Support\Read;

/**
 * A listing in another of the shop's languages → its translation: the title and the description. A text Etsy has none of
 * keeps the listing's own words. Etsy translates no variation values, so those stay in the listing's language.
 */
final class ListingTranslationMapper implements Mapper
{
    private const VERSION = 1;

    public function __construct(private readonly ListingMapper $listing) {}

    #[\Override]
    public function kind(): Kind
    {
        return Kind::ProductTranslation;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    /**
     * The languages a listing has a title or description in, besides its own.
     *
     * @return list<string>
     */
    public static function languages(Node $listing, string $own): array
    {
        $languages = [];
        foreach (array_map(is_array(...), Read::array($listing->raw()['translations'] ?? null)) as $language => $hasWords) {
            if (is_string($language) && $hasWords && $language !== $own && (self::text($listing, $language, 'title') ?? self::text($listing, $language, 'description')) !== null) {
                $languages[] = $language;
            }
        }

        return $languages;
    }

    #[\Override]
    public function map(Node $node): Desired
    {
        $listing = $node->requiredChild('listing');
        $language = $node->string('language');
        $title = (string) Fields::text(self::text($listing, $language, 'title') ?? $listing->string('title'));

        return new Desired(Kind::ProductTranslation, $node->id(), TranslationContract::translation(
            $listing->id(),
            $node->string('from'),
            $language,
            $title,
            Fields::slug($title),
            Fields::html(self::text($listing, $language, 'description') ?? $listing->string('description')),
            ['title' => null, 'description' => null],
            [],
            TranslationContract::revision($this->listing->map($listing)),
        ));
    }

    private static function text(Node $listing, string $language, string $field): ?string
    {
        $text = $listing->child('translations')?->child($language)?->optionalString($field);

        return $text === null || trim($text) === '' ? null : $text;
    }
}
