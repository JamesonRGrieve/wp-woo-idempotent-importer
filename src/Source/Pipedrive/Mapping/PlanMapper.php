<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Pipedrive\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\SellingPlanContract;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;

/** How a product is billed (`billing_frequency`, for `billing_frequency_cycles` billings) → its selling plan, at its price. */
final class PlanMapper implements Mapper
{
    private const VERSION = 1;
    private const ONE_TIME = 'one-time';
    private const FREQUENCIES = [
        'weekly' => [SellingPlanContract::WEEK, 1],
        'monthly' => [SellingPlanContract::MONTH, 1],
        'quarterly' => [SellingPlanContract::MONTH, 3],
        'semi-annually' => [SellingPlanContract::MONTH, 6],
        'annually' => [SellingPlanContract::YEAR, 1],
    ];

    #[\Override]
    public function kind(): Kind
    {
        return Kind::SellingPlan;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    /** Whether a product is billed again and again, so sold on its plan only. */
    public static function recurs(Node $product): bool
    {
        return ($product->optionalString('billing_frequency') ?? self::ONE_TIME) !== self::ONE_TIME;
    }

    #[\Override]
    public function map(Node $node): Desired
    {
        $frequency = $node->string('billing_frequency');
        [$interval, $count] = self::FREQUENCIES[$frequency] ?? throw new Unsupported("\"{$node->string('name')}\" is billed {$frequency}, which no selling plan can.");

        return new Desired(Kind::SellingPlan, $node->id(), SellingPlanContract::plan(
            SellingPlanContract::every($interval, $count),
            $interval,
            $count,
            [Fields::id('Product', Fields::sourceId($node))],
            [],
            maxCycles: $node->optionalInt('billing_frequency_cycles'),
            enabled: ($node->raw()['is_deleted'] ?? false) !== true,
        ));
    }
}
