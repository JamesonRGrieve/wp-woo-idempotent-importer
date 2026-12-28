<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;

/**
 * The translation of a category or product whose source serves the whole object once per language: the reader gives it as
 * `original` and `translated`, both mapped by the object's own mapper, and what the words of the two differ in is the
 * translation. One whose words are all the original's is none (its source falls back to them).
 */
final class PairTranslationMapper implements Mapper
{
    private const VERSION = 1;

    /** @param Mapper $object maps what is translated: a category or a product */
    public function __construct(private readonly Kind $kind, private readonly Mapper $object) {}

    /** The node this maps, of the same object read in two languages. */
    public static function node(Node $original, string $from, Node $translated, string $language): Node
    {
        $gid = TranslationContract::gid($original->id(), $language);

        return new Node(['id' => $gid, 'original' => $original->raw(), 'translated' => $translated->raw(), 'from' => $from, 'language' => $language], $gid);
    }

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

    #[\Override]
    public function map(Node $node): ?Desired
    {
        $original = $this->object->map($node->requiredChild('original'));
        $translated = $this->object->map($node->requiredChild('translated'));
        if ($original === null || $translated === null) {
            return null;
        }
        $category = $this->kind === Kind::CollectionTranslation;
        $name = $category ? 'name' : 'title';
        $from = Values::of($original);
        $to = Values::of($translated);
        $options = $category ? [] : self::options($from, $to);
        $words = static fn(Values $of): array => [$of->string($name), $of->string('description_html'), $of->seo()];
        if ($words($from) === $words($to) && $options === []) {
            return null;
        }
        $language = $node->string('language');
        $slug = $to->string('slug');

        return new Desired($this->kind, $node->id(), TranslationContract::translation(
            $original->gid,
            $node->string('from'),
            $language,
            $to->string($name),
            $category ? TranslationContract::termSlug($slug, $language) : $slug,
            $to->string('description_html'),
            $to->seo(),
            $options,
            TranslationContract::revision($original),
        ));
    }

    /**
     * The option values that read differently, paired by variant and by the options' order (their names are translated too).
     *
     * @return array<string, array<string, string>>
     */
    private static function options(Values $from, Values $to): array
    {
        $translated = [];
        foreach ($to->records('variants') as $variant) {
            $translated[$variant->string('gid')] = array_values($variant->stringMap('options'));
        }
        $options = [];
        foreach ($from->records('variants') as $variant) {
            $position = 0;
            foreach ($variant->stringMap('options') as $name => $value) {
                $other = $translated[$variant->string('gid')][$position++] ?? $value;
                if ($other !== $value) {
                    $options[$name][$value] = $other;
                }
            }
        }

        return $options;
    }
}
