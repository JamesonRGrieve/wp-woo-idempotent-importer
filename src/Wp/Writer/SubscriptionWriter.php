<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Writer;

use DateTimeImmutable;
use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\SubscriptionContract;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Store\Link;
use InvalidArgumentException;
use WooSellingPlans\Contract;
use WooSellingPlans\ContractLine;
use WooSellingPlans\ContractStatus;
use WooSellingPlans\Interval;
use WooSellingPlans\Wp\Contracts;

/**
 * Subscriptions (Mapping/SubscriptionContract) → contracts of the wp-woo-selling-plans companion, keyed by the
 * subscription's gid. The source still bills an open one, so it is written on hold: it never bills here and the customer
 * can't start it; the shop resumes it once the source has stopped. The copy is kept in step only while it is held: one
 * the shop resumed, or ended, is WooCommerce's, and a later change (or its cancellation at the source, which is how a
 * move ends) doesn't touch it. No card comes along, so its first renewal is an invoice the customer pays.
 */
final class SubscriptionWriter implements Writer
{
    public function __construct(private readonly Targets $targets) {}

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Subscription;
    }

    #[\Override]
    public function write(Desired $desired, ?Link $existing): int
    {
        if (!self::active()) {
            throw new Unsupported('a subscription; activate wp-woo-selling-plans to keep it.');
        }
        $id = $existing === null ? Contracts::find($desired->gid) : $existing->targetId;
        $current = $id === null ? null : Contracts::get($id);
        if ($id !== null && $current !== null && !$current->held) {
            return $id;
        }
        $f = Values::of($desired);
        $plan = $f->nullableString('plan_gid');
        $status = match ($f->string('state')) {
            SubscriptionContract::OPEN => ContractStatus::Paused,
            SubscriptionContract::EXPIRED => ContractStatus::Expired,
            default => ContractStatus::Cancelled,
        };
        try {
            return Contracts::upsert($desired->gid, new Contract(
                $this->targets->require(Kind::Customer, $f->string('customer_gid')),
                array_map(fn(Values $line): ContractLine => new ContractLine(
                    $this->targets->require(Kind::Variant, $line->string('variant_gid')),
                    $line->int('quantity'),
                    (float) $line->string('unit_price'),
                ), $f->records('lines')),
                Interval::from($f->string('interval')),
                $f->int('count'),
                new DateTimeImmutable($f->string('next_billing_at')),
                $status,
                $plan === null ? 0 : $this->targets->links->targetId(Kind::SellingPlan, $plan) ?? 0,
                $f->nullableInt('max_cycles'),
                $f->int('cycles'),
                anchorDay: $f->nullableInt('anchor_day'),
                currency: $f->string('currency'),
                externalId: $desired->gid,
                startedAt: self::time($f->nullableString('started_at')),
                endedAt: self::time($f->nullableString('ended_at')),
                held: $status === ContractStatus::Paused,
            ));
        } catch (InvalidArgumentException $e) {
            throw new SourceError("{$desired->gid}: wp-woo-selling-plans refused it: {$e->getMessage()}");
        }
    }

    #[\Override]
    public function exists(int $targetId): bool
    {
        return self::active() && Contracts::get($targetId) !== null;
    }

    #[\Override]
    public function retire(Link $link): void
    {
        $contract = self::active() ? Contracts::get($link->targetId) : null;
        if ($contract !== null && $contract->held) {
            Contracts::save($contract->cancel(new DateTimeImmutable()), $link->targetId);
        }
    }

    private static function time(?string $time): ?DateTimeImmutable
    {
        return $time === null ? null : new DateTimeImmutable($time);
    }

    private static function active(): bool
    {
        return class_exists(Contracts::class);
    }
}
