<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Companion;

use DateTimeImmutable;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Wp\Log;
use IdempotentImporter\Wp\Writer\Targets;
use WooDiscountRules\Adjustment;
use WooDiscountRules\Effect;
use WooDiscountRules\Rule;
use WooDiscountRules\Wp\Rules;

/**
 * Writes a discount's `rules` (Mapping/DiscountRuleContract) into the wp-woo-discount-rules companion, one rule per
 * entry, keyed `<discount gid>#rule-<n>` so a re-run updates them in place and writes nothing when unchanged; rules
 * the source no longer has are trashed. Without the companion the rules are kept in an option and the run warns
 * that WooCommerce doesn't give the discount; they are written once the companion is active and the discount next
 * changes.
 */
final class DiscountRules
{
    public const PENDING_OPTION = 'idempotent_importer_pending_discount_rules';
    private const KEY = '#rule-';

    public function __construct(private readonly Targets $targets, private readonly Log $log) {}

    public static function active(): bool
    {
        return class_exists(Rules::class);
    }

    /** @param list<Values> $rules the mapped `rules`, empty when the discount is only coupons */
    public function apply(string $gid, array $rules): void
    {
        if (!self::active()) {
            $pending = get_option(self::PENDING_OPTION, []);
            $pending = is_array($pending) ? $pending : [];
            $wanted = $rules === [] ? null : wp_json_encode(array_map(static fn(Values $rule): array => $rule->all(), $rules));
            if (($pending[$gid] ?? null) !== $wanted) {
                if ($wanted === null) {
                    unset($pending[$gid]);
                } else {
                    $pending[$gid] = $wanted;
                }
                update_option(self::PENDING_OPTION, $pending, false);
            }
            if ($rules !== []) {
                $this->log->warning("{$gid}: a discount WooCommerce coupons can't give; activate wp-woo-discount-rules to apply it (kept in the " . self::PENDING_OPTION . ' option).');
            }

            return;
        }
        foreach (array_values($rules) as $index => $rule) {
            $externalId = $gid . self::KEY . $index;
            Rules::upsert($externalId, $this->rule($rule, $externalId));
        }
        $this->removeFrom($gid, count($rules));
    }

    /** Trashes every rule of the discount (it was removed at its source). */
    public function retire(string $gid): void
    {
        if (self::active()) {
            $this->removeFrom($gid, 0);
        }
    }

    private function removeFrom(string $gid, int $first): void
    {
        for ($index = $first; Rules::find($gid . self::KEY . $index) !== null; ++$index) {
            Rules::remove($gid . self::KEY . $index);
        }
    }

    private function rule(Values $rule, string $externalId): Rule
    {
        return new Rule(
            name: $rule->string('name'),
            effect: Effect::from($rule->string('effect')),
            adjustment: Adjustment::from($rule->string('adjustment')),
            value: self::float($rule, 'value') ?? 0.0,
            exclusive: $rule->bool('exclusive'),
            code: $rule->nullableString('code'),
            from: self::time($rule->nullableString('starts_at')),
            until: self::time($rule->nullableString('ends_at')),
            products: [
                ...$this->targets->requireAll(Kind::Product, $rule->strings('product_gids')),
                ...$this->targets->requireAll(Kind::Variant, $rule->strings('variant_gids')),
            ],
            categories: $this->targets->requireAll(Kind::Collection, $rule->strings('collection_gids')),
            minQuantity: $rule->int('min_quantity'),
            minSubtotal: self::float($rule, 'min_subtotal') ?? 0.0,
            cap: self::float($rule, 'cap'),
            usageLimit: $rule->nullableInt('usage_limit'),
            customerLimit: $rule->nullableInt('customer_limit'),
            externalId: $externalId,
        );
    }

    private static function float(Values $values, string $key): ?float
    {
        $value = $values->raw($key);

        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? (float) $value : null;
    }

    private static function time(?string $iso): ?DateTimeImmutable
    {
        return $iso === null ? null : new DateTimeImmutable($iso);
    }
}
