<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

use IdempotentImporter\Support\Read;

/** Shopify's rich text (a tree of nodes) as HTML: paragraphs, headings, lists, links, bold and italic. */
final class RichText
{
    private const MAX_HEADING = 6;

    /** @return string|null null when it isn't a rich text document */
    public static function html(mixed $document): ?string
    {
        return is_array($document) && ($document['type'] ?? null) === 'root' ? self::children($document) : null;
    }

    /** @param array<array-key, mixed> $node */
    private static function children(array $node): string
    {
        return implode('', array_map(self::node(...), Read::arrays($node['children'] ?? null)));
    }

    /** @param array<array-key, mixed> $node */
    private static function node(array $node): string
    {
        $heading = 'h' . self::level($node['level'] ?? null);
        $list = ($node['listType'] ?? null) === 'ordered' ? 'ol' : 'ul';

        return match ($node['type'] ?? null) {
            'text' => self::text($node),
            'link' => self::link($node),
            'paragraph' => '<p>' . self::children($node) . '</p>',
            'heading' => "<{$heading}>" . self::children($node) . "</{$heading}>",
            'list' => "<{$list}>" . self::children($node) . "</{$list}>",
            'list-item' => '<li>' . self::children($node) . '</li>',
            default => self::children($node),
        };
    }

    /** @param array<array-key, mixed> $node */
    private static function text(array $node): string
    {
        $html = nl2br(self::escape(Read::string($node['value'] ?? null) ?? ''), false);
        $html = ($node['italic'] ?? null) === true ? "<em>{$html}</em>" : $html;

        return ($node['bold'] ?? null) === true ? "<strong>{$html}</strong>" : $html;
    }

    /** @param array<array-key, mixed> $node */
    private static function link(array $node): string
    {
        $url = Read::string($node['url'] ?? null) ?? '';
        $html = self::children($node);

        // Any other scheme (javascript:, data:) loses its link and keeps its words.
        return preg_match('~^(https?://|mailto:|tel:|/|#)~i', $url) === 1 ? '<a href="' . self::escape($url) . "\">{$html}</a>" : $html;
    }

    private static function level(mixed $level): int
    {
        return is_int($level) ? max(1, min(self::MAX_HEADING, $level)) : 2;
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
