<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Companion;

use DateTimeImmutable;
use IdempotentImporter\Mapping\PreorderContract;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Wp\Log;
use IdempotentImporter\Wp\Meta\MetaSync;
use IdempotentImporter\Wp\Meta\WcDataMeta;
use WC_Product;
use WooPreOrders\Payment;
use WooPreOrders\PreOrder;
use WooPreOrders\Wp\PreOrders as PreOrdersApi;

/**
 * Writes a product's or variant's `preorder` settings (Mapping/PreorderContract) into the wp-woo-pre-orders
 * companion, on the product object before the writer saves it, so an unchanged source still writes nothing.
 * Without the companion the settings are kept as `_mirror_preorder` meta and the run warns; they are applied
 * once the companion is active and the product next changes.
 */
final class PreOrders
{
    private const MIRROR_FIELD = '_mirror_preorder';

    public function __construct(private readonly Log $log) {}

    public static function active(): bool
    {
        return class_exists(PreOrdersApi::class);
    }

    /** @param Values|null $preorder the mapped `preorder` field, null when it isn't a pre-order */
    public function apply(WC_Product $product, string $gid, ?Values $preorder): void
    {
        $meta = new WcDataMeta($product);
        if (!self::active()) {
            MetaSync::fields($meta, [self::MIRROR_FIELD => $preorder === null ? null : wp_json_encode($preorder->all())]);
            if ($preorder !== null) {
                $this->log->warning("{$gid}: a pre-order at its source; activate wp-woo-pre-orders to sell it as one (kept as meta).");
            }

            return;
        }
        MetaSync::fields($meta, [self::MIRROR_FIELD => null]);
        $release = $preorder?->nullableString('release_date');
        PreOrdersApi::apply($product, $preorder === null ? null : new PreOrder(
            $release === null ? null : new DateTimeImmutable($release),
            $preorder->nullableString('message'),
            $preorder->nullableInt('limit'),
            $preorder->string('payment') === PreorderContract::ON_RELEASE ? Payment::OnRelease : Payment::Upfront,
            $preorder->bool('ends_on_release'),
        ));
    }
}
