<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Webflow\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\SellingPlanContract;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;

/**
 * The subscription plan of a SKU (`ec-sku-subscription-plan`) → a selling plan offered on that SKU alone, at the SKU's
 * price: how often it bills and its free trial. Webflow doesn't name plans or limit their billings. A plan Webflow marks
 * inactive or canceled at its payment platform is kept but not offered.
 */
final class PlanMapper implements Mapper
{
    private const VERSION = 1;
    private const PLAN = 'ec-sku-subscription-plan';
    private const ACTIVE = 'active';
    private const INTERVALS = [SellingPlanContract::DAY, SellingPlanContract::WEEK, SellingPlanContract::MONTH, SellingPlanContract::YEAR];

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

    #[\Override]
    public function map(Node $node): Desired
    {
        $data = $node->requiredChild('fieldData');
        $title = $data->optionalString('name') ?? $node->requiredChild('product')->requiredChild('fieldData')->string('name');
        $plan = $data->child(self::PLAN);
        $interval = $plan?->optionalString('interval');
        if ($plan === null || $interval === null || !in_array($interval, self::INTERVALS, true)) {
            throw new Unsupported("\"{$title}\" is sold by subscription, but Webflow doesn't say how often it bills.");
        }
        $count = max(1, $plan->optionalInt('frequency') ?? 1);
        $statuses = array_map(static fn(Node $copy): ?string => $copy->optionalString('status'), $plan->list('plans'));

        return new Desired(Kind::SellingPlan, $node->id(), SellingPlanContract::plan(
            SellingPlanContract::every($interval, $count),
            $interval,
            $count,
            [],
            [Fields::variantId(Fields::sourceId($node))],
            trialDays: max(0, $plan->optionalInt('trial') ?? 0),
            enabled: $statuses === [] || in_array(self::ACTIVE, $statuses, true),
        ));
    }
}
