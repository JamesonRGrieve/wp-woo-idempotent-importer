<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp;

use IdempotentImporter\Http\HttpTransport;
use IdempotentImporter\Mapping\HtmlImages;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Store\LinkStore;
use WP_Error;
use WP_Image_Editor_GD;

/**
 * Copies Shopify-hosted files into the media library once each. A file is identified by its URL without
 * the cache-busting query, so the same image used by a product, a page and the Files section is one
 * attachment. A photo too large for PHP's memory limit is added as it came, without WordPress's smaller sizes.
 */
final class MediaLibrary
{
    public const DOWNLOAD_TIMEOUT_SECONDS = 120;
    public const MAX_BYTES = 200 * 1024 * 1024;
    public const SOURCE_URL_META = '_mirror_source_url';
    private const KEY_PREFIX = 'media:';

    public function __construct(
        private readonly LinkStore $links,
        private readonly HttpTransport $transport,
        private readonly Log $log,
    ) {}

    public function attachment(string $url, ?string $alt = null, int $parentId = 0): int
    {
        $key = self::key($url);
        $existing = $this->links->targetId(Kind::Media, $key);
        if ($existing !== null && get_post($existing) !== null) {
            $this->setAlt($existing, $alt);

            return $existing;
        }
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $file = $this->transport->download($url, self::DOWNLOAD_TIMEOUT_SECONDS, self::MAX_BYTES);
        $name = basename((string) parse_url(HtmlImages::identity($url), PHP_URL_PATH));
        $id = $this->add($name, $file, $parentId);
        if (is_wp_error($id)) {
            wp_delete_file($file);
            throw new SourceError("Could not add {$name} to the media library: " . $id->get_error_message());
        }
        update_post_meta($id, self::SOURCE_URL_META, HtmlImages::identity($url));
        $this->setAlt($id, $alt);
        $this->links->save(Kind::Media, $key, $id);

        return $id;
    }

    /** The local URL of a Shopify-hosted file, copying it in first if needed. */
    public function localUrl(string $url): string
    {
        $local = wp_get_attachment_url($this->attachment($url));

        return is_string($local) ? $local : $url;
    }

    private function add(string $name, string $file, int $parentId): int|WP_Error
    {
        $upload = ['name' => $name, 'tmp_name' => $file];
        $before = (string) ini_get('memory_limit');
        if (self::hasRoomFor($file)) {
            $id = media_handle_sideload($upload, $parentId);
            // Back to the site's own limit, unless more than that is in use: PHP refuses it then, with a warning.
            if (ini_get('memory_limit') !== $before && memory_get_usage(true) < wp_convert_hr_to_bytes($before)) {
                ini_set('memory_limit', $before);
            }

            return $id;
        }
        // Without an editor WordPress keeps the picture as it is, and doesn't open it.
        $none = static fn(): array => [];
        add_filter('wp_image_editors', $none, PHP_INT_MAX);
        try {
            $id = media_handle_sideload($upload, $parentId);
        } finally {
            remove_filter('wp_image_editors', $none, PHP_INT_MAX);
        }
        if (is_int($id)) {
            $this->log->warning("Picture {$id}, \"{$name}\", has no smaller sizes: PHP's memory limit leaves too little room to make them. With a higher limit, \"wp media regenerate {$id}\" makes them.");
        }

        return $id;
    }

    /** Whether WordPress can open the picture within PHP's memory limit, raised for it where the site and its host allow that. */
    private static function hasRoomFor(string $file): bool
    {
        $size = wp_getimagesize($file);
        // Imagick has a limit of its own, outside PHP's.
        if ($size === false || !is_a((string) _wp_image_editor_choose(['mime_type' => $size['mime']]), WP_Image_Editor_GD::class, true)) {
            return true;
        }
        $limit = PictureMemory::limit(self::memoryLimit(), memory_get_usage(true), PictureMemory::needed($size[0], $size[1], $size['mime'], (int) filesize($file)));
        if ($limit === null || $limit === self::memoryLimit()) {
            return $limit !== null;
        }
        $raise = static fn(int|string $allowed): int => max(wp_convert_hr_to_bytes((string) $allowed), $limit);
        add_filter('image_memory_limit', $raise);
        wp_raise_memory_limit('image');
        remove_filter('image_memory_limit', $raise);

        return self::memoryLimit() >= $limit;
    }

    private static function memoryLimit(): int
    {
        return wp_convert_hr_to_bytes((string) ini_get('memory_limit'));
    }

    private function setAlt(int $attachmentId, ?string $alt): void
    {
        $alt ??= '';
        if (get_post_meta($attachmentId, '_wp_attachment_image_alt', true) !== $alt) {
            update_post_meta($attachmentId, '_wp_attachment_image_alt', wp_slash($alt));
        }
    }

    private static function key(string $url): string
    {
        return self::KEY_PREFIX . hash('sha256', HtmlImages::identity($url));
    }
}
