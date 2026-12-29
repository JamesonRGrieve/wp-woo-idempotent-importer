<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp;

use IdempotentImporter\Http\HttpTransport;
use IdempotentImporter\Mapping\HtmlImages;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Store\LinkStore;
use IdempotentImporter\Sync\OutOfTime;
use IdempotentImporter\Sync\StepTime;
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
        private readonly PictureMemory $memory,
        private readonly StepTime $time,
        private readonly Log $log,
    ) {}

    /**
     * The same for an object of which nothing is written yet, so that the step can end here when its time is up.
     *
     * @throws OutOfTime
     */
    public function inTime(string $url, ?string $alt = null, int $parentId = 0): int
    {
        if ($this->existing($url) === null) {
            $this->time->beforePicture(microtime(true));
        }

        return $this->attachment($url, $alt, $parentId);
    }

    public function attachment(string $url, ?string $alt = null, int $parentId = 0): int
    {
        $existing = $this->existing($url);
        if ($existing !== null) {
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
        $this->links->save(Kind::Media, self::key($url), $id);
        $this->time->pictureAdded();

        return $id;
    }

    private function existing(string $url): ?int
    {
        $id = $this->links->targetId(Kind::Media, self::key($url));

        return $id !== null && get_post($id) !== null ? $id : null;
    }

    /**
     * The local URL of a Shopify-hosted file, copying it in first if needed: for text that is made ready before it is written.
     *
     * @throws OutOfTime
     */
    public function localUrl(string $url): string
    {
        $local = wp_get_attachment_url($this->inTime($url));

        return is_string($local) ? $local : $url;
    }

    /** PHP's own memory, raised the way WordPress does it for pictures: the filter `image_memory_limit` can keep it at WP_MAX_MEMORY_LIMIT. */
    public static function memory(): PictureMemory
    {
        return new PictureMemory(
            static fn(): int => wp_convert_hr_to_bytes((string) ini_get('memory_limit')),
            static fn(): int => memory_get_usage(true),
            static function (int $limit): void {
                $raise = static fn(int|string $allowed): int => max(wp_convert_hr_to_bytes((string) $allowed), $limit);
                add_filter('image_memory_limit', $raise);
                wp_raise_memory_limit('image');
                remove_filter('image_memory_limit', $raise);
            },
            static fn(int $limit): string|false => ini_set('memory_limit', (string) $limit),
        );
    }

    private function add(string $name, string $file, int $parentId): int|WP_Error
    {
        $fits = $this->memory->reserve(self::memoryFor($file));
        // Without an editor WordPress keeps the picture as it is, and doesn't open it.
        $editors = static fn(array $editors): array => $fits ? $editors : [];
        add_filter('wp_image_editors', $editors, PHP_INT_MAX);
        try {
            $id = media_handle_sideload(['name' => $name, 'tmp_name' => $file], $parentId);
        } finally {
            remove_filter('wp_image_editors', $editors, PHP_INT_MAX);
            $this->memory->release();
        }
        if (!$fits && is_int($id)) {
            $this->log->warning("Picture {$id}, \"{$name}\", has no smaller sizes: PHP's memory limit leaves too little room to make them. With a higher limit, \"wp media regenerate {$id}\" makes them.");
        }

        return $id;
    }

    /** What WordPress takes of PHP's memory for a picture: nothing with Imagick, which has a limit of its own, and nothing for another file. */
    private static function memoryFor(string $file): int
    {
        $size = wp_getimagesize($file);
        if ($size === false || !is_a((string) _wp_image_editor_choose(['mime_type' => $size['mime']]), WP_Image_Editor_GD::class, true)) {
            return 0;
        }

        return PictureMemory::needed($size[0], $size[1], $size['mime'], (int) filesize($file));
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
