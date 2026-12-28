<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Writer;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Store\Link;
use InvalidArgumentException;
use WooSellingPlans\Interval;
use WooSellingPlans\Plan;
use WooSellingPlans\Wp\Plans;

/**
 * Selling plans (Mapping/SellingPlanContract) → plans of the wp-woo-selling-plans companion, keyed by the plan's gid.
 * Every product a plan is offered on must already be mirrored; until it is, the plan is deferred to the next run. Without
 * the companion nothing in WooCommerce can hold a plan: it is reported as not mirrored, and written by the first full run
 * after activation. A retired plan is no longer offered; subscriptions already on it carry their own schedule and go on.
 */
final class SellingPlanWriter implements Writer
{
    public function __construct(private readonly Targets $targets) {}

    #[\Override]
    public function kind(): Kind
    {
        return Kind::SellingPlan;
    }

    #[\Override]
    public function write(Desired $desired, ?Link $existing): int
    {
        if (!self::active()) {
            throw new Unsupported('a selling plan; activate wp-woo-selling-plans to sell by subscription.');
        }
        $f = Values::of($desired);
        $discount = $f->raw('discount');
        $fixed = $f->nullableString('fixed_price');
        try {
            return Plans::upsert($desired->gid, new Plan(
                $f->string('name'),
                Interval::from($f->string('interval')),
                $f->int('count'),
                $f->int('trial_days'),
                is_float($discount) || is_int($discount) ? (float) $discount : 0.0,
                $fixed === null ? null : (float) $fixed,
                $f->nullableInt('max_cycles'),
                [
                    ...$this->targets->requireAll(Kind::Product, $f->strings('products')),
                    ...$this->targets->requireAll(Kind::Variant, $f->strings('variants')),
                ],
                $f->bool('enabled'),
                $desired->gid,
            ));
        } catch (InvalidArgumentException $e) {
            throw new SourceError("{$desired->gid}: wp-woo-selling-plans refused it: {$e->getMessage()}");
        }
    }

    #[\Override]
    public function exists(int $targetId): bool
    {
        return self::active() && Plans::get($targetId) !== null;
    }

    #[\Override]
    public function retire(Link $link): void
    {
        $plan = self::active() ? Plans::get($link->targetId) : null;
        if ($plan === null || !$plan->enabled) {
            return;
        }
        Plans::save(new Plan($plan->name, $plan->interval, $plan->count, $plan->trialDays, $plan->discount, $plan->fixedPrice, $plan->maxCycles, $plan->productIds, false, $plan->externalId), $link->targetId);
    }

    private static function active(): bool
    {
        return class_exists(Plans::class);
    }
}
