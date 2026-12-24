<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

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
        $children = $node['children'] ?? null;
        $html = '';
        foreach (is_array($children) ? $children : [] as $child) {
            $html .= is_array($child) ? self::node($child) : '';
        }

        return $html;
    }

    /** @param array<array-key, mixed> $node */
    private static function node(array $node): string
    {
        $level = $node['level'] ?? null;
        $heading = 'h' . (is_int($level) ? max(1, min(self::MAX_HEADING, $level)) : 2);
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
        $value = $node['value'] ?? null;
        $html = is_string($value) ? nl2br(self::escape($value), false) : '';
        $html = ($node['italic'] ?? null) === true ? "<em>{$html}</em>" : $html;

        return ($node['bold'] ?? null) === true ? "<strong>{$html}</strong>" : $html;
    }

    /** @param array<array-key, mixed> $node */
    private static function link(array $node): string
    {
        $url = $node['url'] ?? null;
        $html = self::children($node);

        // Any other scheme (javascript:, data:) loses its link and keeps its words.
        return is_string($url) && preg_match('~^(https?://|mailto:|tel:|/|#)~i', $url) === 1 ? '<a href="' . self::escape($url) . "\">{$html}</a>" : $html;
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
