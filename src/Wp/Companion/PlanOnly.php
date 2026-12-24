<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Companion;

use IdempotentImporter\Wp\Log;
use IdempotentImporter\Wp\Meta\MetaSync;
use IdempotentImporter\Wp\Meta\WcDataMeta;
use WC_Product;
use WooSellingPlans\Wp\Plans;

/**
 * Tells the wp-woo-selling-plans companion that a product or variant is sold by subscription only (`plan_only`,
 * Mapping/SellingPlanContract), on the product object before the writer saves it. A product made so in WordPress is left
 * alone: only what this wrote before is undone. Without the companion WooCommerce sells it once, so the run warns.
 */
final class PlanOnly
{
    /** Marks a product its source sells by subscription only. */
    private const FIELD = '_mirror_plan_only';

    public function __construct(private readonly Log $log) {}

    public function apply(WC_Product $product, string $gid, bool $only): void
    {
        $marked = $product->get_meta(self::FIELD, true, 'edit') === '1';
        MetaSync::fields(new WcDataMeta($product), [self::FIELD => $only ? '1' : null]);
        if (!class_exists(Plans::class)) {
            if ($only) {
                $this->log->warning("{$gid}: sold by subscription only at its source; WooCommerce sells it once until wp-woo-selling-plans is active.");
            }

            return;
        }
        if ($only || $marked) {
            Plans::applyOnly($product, $only);
        }
    }
}
