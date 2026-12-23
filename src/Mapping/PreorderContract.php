<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

/**
 * The `preorder` field of a mapped product or variant: the source's pre-order settings, enforced in
 * WooCommerce by the wp-woo-pre-orders companion. Null when it isn't a pre-order.
 *
 * - `release_date`: ISO 8601 in UTC, or null.
 * - `message`: shown instead of the stock text; `{date}` stands for the release date.
 * - `limit`: units that may be pre-ordered in all, or null.
 * - `payment`: `upfront` or `on_release`.
 * - `ends_on_release`: whether it sells normally from its release date on.
 */
final class PreorderContract
{
    public const UPFRONT = 'upfront';
    public const ON_RELEASE = 'on_release';
    public const DATE_PLACEHOLDER = '{date}';

    /**
     * @return array{release_date: ?string, message: ?string, limit: ?int, payment: string, ends_on_release: bool}
     */
    public static function preorder(
        ?string $releaseDate = null,
        ?string $message = null,
        ?int $limit = null,
        string $payment = self::UPFRONT,
        bool $endsOnRelease = true,
    ): array {
        $message = $message === null ? '' : trim($message);

        return [
            'release_date' => $releaseDate,
            'message' => $message === '' ? null : $message,
            'limit' => $limit !== null && $limit > 0 ? $limit : null,
            'payment' => $payment,
            'ends_on_release' => $endsOnRelease,
        ];
    }
}
