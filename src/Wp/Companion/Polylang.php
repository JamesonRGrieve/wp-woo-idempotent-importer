<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Companion;

use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Source\SourceError;
use WooPolylang\Wp\Translations;
use WP_Term;

/**
 * The languages of a site with the wp-woo-polylang companion, and links between translations. Linking replaces a whole
 * group, so every link here repeats the languages already linked.
 */
final class Polylang
{
    public static function active(): bool
    {
        return class_exists(Translations::class) && function_exists('pll_languages_list');
    }

    /**
     * The site's own codes for the language a translation is from and the one it is in.
     *
     * @return array{0: string, 1: string}
     */
    public static function languages(Values $translation): array
    {
        if (!self::active()) {
            throw new Unsupported('a translation; activate wp-woo-polylang and Polylang to mirror it.');
        }
        $languages = Translations::languages();
        $codes = [];
        foreach (['from', 'language'] as $field) {
            $code = $translation->string($field);
            $codes[] = $languages->match($code) ?? throw new Unsupported("a translation; the site has no language \"{$code}\" in Polylang.");
        }
        if ($codes[0] === $codes[1]) {
            throw new Unsupported("a translation; the site has one language, \"{$codes[0]}\", for both \"{$translation->string('from')}\" and \"{$translation->string('language')}\".");
        }

        return [$codes[0], $codes[1]];
    }

    public static function link(int $original, string $from, int $translation, string $language): void
    {
        Translations::link([...[$from => $original], ...Translations::of($original), ...[$from => $original, $language => $translation]]);
    }

    public static function linkTerm(int $original, string $from, int $translation, string $language): void
    {
        Translations::linkTerms([...[$from => $original], ...Translations::ofTerm($original), ...[$from => $original, $language => $translation]]);
    }

    /**
     * The terms in a language, those without a translation left out.
     *
     * @param array<array-key, mixed> $termIds
     *
     * @return list<int>
     */
    public static function terms(array $termIds, string $language): array
    {
        $translated = array_map(static fn(mixed $id): ?int => is_numeric($id) ? Translations::ofTerm((int) $id)[$language] ?? null : null, $termIds);

        return array_values(array_filter($translated, static fn(?int $id): bool => $id !== null));
    }

    /** An option value in a language, made when it isn't there yet; named as the source does, else as the original. */
    public static function value(WP_Term $original, string $from, string $language, string $slug, ?string $name): WP_Term
    {
        $known = Translations::ofTerm($original->term_id)[$language] ?? null;
        $term = $known === null ? get_term_by('slug', $slug, $original->taxonomy) : get_term($known, $original->taxonomy);
        if (!$term instanceof WP_Term) {
            $made = wp_insert_term($name ?? $original->name, $original->taxonomy, ['slug' => $slug]);
            if (is_wp_error($made)) {
                throw new SourceError("Could not save the option value \"{$original->name}\" in {$language}: {$made->get_error_message()}");
            }
            $term = get_term($made['term_id'], $original->taxonomy);
            if (!$term instanceof WP_Term) {
                throw new SourceError("Could not save the option value \"{$original->name}\" in {$language}.");
            }
        } elseif ($name !== null && $term->name !== $name) {
            wp_update_term($term->term_id, $original->taxonomy, ['name' => $name]);
        }
        self::linkTerm($original->term_id, $from, $term->term_id, $language);

        return $term;
    }
}
