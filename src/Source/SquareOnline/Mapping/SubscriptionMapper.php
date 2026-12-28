<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\SquareOnline\Mapping;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\SubscriptionContract;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Support\Decimal;

/**
 * A Square subscription → a subscription contract on the items of its order template. A plan with a price of its own
 * charges that (or the subscription's own override) for its one item; a plan at the items' prices charges each line's
 * price less its discount. Billing dates are days in the subscription's timezone; the next one follows the day it is
 * charged through. Square's card isn't readable, so none comes along. A subscription that names no item (a service) has
 * nothing WooCommerce can renew: Unsupported.
 */
final class SubscriptionMapper implements Mapper
{
    private const VERSION = 1;
    private const STATES = [
        'PENDING' => SubscriptionContract::OPEN,
        'ACTIVE' => SubscriptionContract::OPEN,
        'PAUSED' => SubscriptionContract::OPEN,
        'CANCELED' => SubscriptionContract::CANCELLED,
        'DEACTIVATED' => SubscriptionContract::CANCELLED,
        'COMPLETED' => SubscriptionContract::EXPIRED,
    ];
    private const PRICE_PLACES = 6;
    private const PERCENT = 100.0;

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Subscription;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    #[\Override]
    public function map(Node $node): Desired
    {
        $id = Fields::squareId($node);
        $plan = $node->child('plan') ?? throw new Unsupported("Square no longer has the plan of subscription {$id}.");
        $data = $plan->requiredChild('subscription_plan_variation_data');
        $name = $data->string('name');
        $phases = PlanMapper::phases($data);
        $phase = array_pop($phases) ?? throw new Unsupported("\"{$name}\" has no phases, so nothing says how often subscription {$id} bills.");
        [$interval, $count] = PlanMapper::cadence($name, $phase);
        $status = $node->string('status');
        $state = self::STATES[$status] ?? throw new SourceError("Square subscription {$id} has the unknown status {$status}.");
        $template = $node->child('template');
        $sold = $template?->list('line_items') ?? [];
        if ($template === null || $sold === []) {
            throw new Unsupported("Subscription {$id} to \"{$name}\" names no item, so there is no product to renew.");
        }

        $timezone = self::timezone($node);
        $start = self::day($node->string('start_date'), $timezone);
        $through = $node->optionalString('charged_through_date');
        $next = $through === null ? $start : self::day($through, $timezone)->modify('+1 day');
        $ended = $node->optionalString('completed_date') ?? $node->optionalString('canceled_date');
        $planId = $node->string('plan_variation_id');

        return new Desired(Kind::Subscription, $node->id(), SubscriptionContract::contract(
            $state,
            Fields::id('Customer', $node->string('customer_id')),
            Fields::id('SubscriptionPlanVariation', $planId),
            $interval,
            $count,
            $phase->optionalInt('periods'),
            count($node->strings('invoice_ids')),
            self::iso($next),
            $node->optionalInt('monthly_billing_anchor_date') ?? (int) $start->format('j'),
            self::iso($start),
            $state === SubscriptionContract::OPEN || $ended === null ? null : self::iso(self::day($ended, $timezone)),
            self::currency($id, $sold),
            self::lines($id, $name, $node, $plan, $phase, $sold),
        ));
    }

    /**
     * @param list<Node> $sold
     *
     * @return list<array{variant_gid: string, quantity: int, unit_price: string}>
     */
    private static function lines(string $id, string $name, Node $node, Node $plan, Node $phase, array $sold): array
    {
        $own = PlanMapper::price($phase);
        $own = $own === null ? null : Fields::money($node, 'price_override_money') ?? $own;
        if ($own !== null && count($sold) > 1) {
            throw new Unsupported("Subscription {$id} to \"{$name}\" has one price for several items; a contract prices each.");
        }
        $percent = $own === null ? PlanMapper::discount($name, $plan, $phase) : 0.0;
        $lines = [];
        foreach ($sold as $line) {
            $variation = $line->optionalString('catalog_object_id') ?? throw new Unsupported("Subscription {$id} to \"{$name}\" bills a custom amount, which is no product.");
            $quantity = Fields::wholeQuantity($line->string('quantity'), "Subscription {$id}");
            $lines[] = SubscriptionContract::line(
                Fields::variationId($variation),
                $quantity,
                Decimal::of(round($own === null ? self::net($line, $quantity, $percent) : (float) $own / (float) $quantity, self::PRICE_PLACES)),
            );
        }

        return $lines;
    }

    /** What one unit costs with its modifiers: less the line's own discount, else the plan's percentage. */
    private static function net(Node $line, int $quantity, float $percent): float
    {
        $gross = Fields::money($line, 'gross_sales_money');
        $unit = $gross === null ? (float) Fields::moneyOrZero($line, 'base_price_money') : (float) $gross / (float) $quantity;
        $discount = (float) Fields::moneyOrZero($line, 'total_discount_money');

        return $discount > 0.0 ? $unit - $discount / (float) $quantity : $unit * (self::PERCENT - $percent) / self::PERCENT;
    }

    /** @param list<Node> $sold */
    private static function currency(string $id, array $sold): string
    {
        $first = $sold[0] ?? null;

        return $first?->child('base_price_money')?->optionalString('currency') ?? throw new SourceError("The order Square subscription {$id} copies has no prices.");
    }

    private static function timezone(Node $node): DateTimeZone
    {
        try {
            $timezone = $node->optionalString('timezone');

            return new DateTimeZone($timezone === null || $timezone === '' ? 'UTC' : $timezone);
        } catch (Exception) {
            return new DateTimeZone('UTC');
        }
    }

    private static function day(string $date, DateTimeZone $timezone): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable("{$date} 00:00:00", $timezone);
        } catch (Exception) {
            throw new SourceError("Square sent the date \"{$date}\", which isn't one.");
        }
    }

    private static function iso(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
