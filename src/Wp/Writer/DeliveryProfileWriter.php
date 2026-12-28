<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Writer;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Store\Link;
use IdempotentImporter\Wp\Options;
use WC_Shipping_Zone;
use wpdb;
use WPDesk\FS\TableRate\ShippingMethodSingle;

/**
 * The default delivery profile → WooCommerce shipping zones. Rest-of-world rates go to WooCommerce's
 * "locations not covered" zone. Only methods this writer created are ever replaced or removed; methods
 * an operator added by hand stay. A rate for a band of weights or prices is a method of the free Flexible Shipping
 * plugin; without that plugin it is left out and logged, never offered to every order.
 */
final class DeliveryProfileWriter implements Writer
{
    public const OWNED_METHODS_OPTION = 'iim_owned_shipping_methods';
    private const REST_OF_WORLD_ZONE = 0;
    private const ZONE_SEPARATOR = '#';
    private const NO_OBJECT = 0;
    private const BANDED = 'banded';
    private const FLEXIBLE_SHIPPING = 'flexible_shipping_single';
    /** Flexible Shipping rounds the cart's weight to as many decimals as its rules have. */
    private const WEIGHT_DECIMALS = 4;

    public function __construct(private readonly Targets $targets, private readonly wpdb $db) {}

    #[\Override]
    public function kind(): Kind
    {
        return Kind::DeliveryProfile;
    }

    #[\Override]
    public function write(Desired $desired, ?Link $existing): int
    {
        $f = Values::of($desired);
        $kept = [];
        foreach ($f->records('zones') as $zoneValues) {
            $key = $desired->gid . self::ZONE_SEPARATOR . $zoneValues->string('gid');
            if ($zoneValues->bool('rest_of_world') && $zoneValues->strings('locations') === []) {
                $zone = new WC_Shipping_Zone(self::REST_OF_WORLD_ZONE);
                $this->targets->links->save(Kind::ShippingZone, $key, self::REST_OF_WORLD_ZONE);
            } else {
                $zone = $this->zone($key, $zoneValues);
            }
            $this->replaceMethods($key, $zone, $zoneValues->records('methods'));
            $kept[] = $key;
        }
        foreach ($this->targets->links->withPrefix(Kind::ShippingZone, $desired->gid . self::ZONE_SEPARATOR) as $zoneLink) {
            if (!in_array($zoneLink->gid, $kept, true)) {
                $this->replaceMethods($zoneLink->gid, new WC_Shipping_Zone($zoneLink->targetId), []);
            }
        }

        return self::NO_OBJECT;
    }

    #[\Override]
    public function exists(int $targetId): bool
    {
        return true;
    }

    #[\Override]
    public function retire(Link $link): void
    {
        foreach ($this->targets->links->withPrefix(Kind::ShippingZone, $link->gid . self::ZONE_SEPARATOR) as $zoneLink) {
            $this->replaceMethods($zoneLink->gid, new WC_Shipping_Zone($zoneLink->targetId), []);
        }
    }

    private function zone(string $key, Values $zoneValues): WC_Shipping_Zone
    {
        $zone = new WC_Shipping_Zone($this->targets->links->targetId(Kind::ShippingZone, $key) ?? null);
        $zone->set_zone_name($zoneValues->string('name'));
        $zone->clear_locations(['country', 'state']);
        foreach ($zoneValues->strings('locations') as $location) {
            $zone->add_location($location, str_contains($location, ':') ? 'state' : 'country');
        }
        $id = $zone->save();
        $this->targets->links->save(Kind::ShippingZone, $key, $id);

        return $zone;
    }

    /** @param list<Values> $methods */
    private function replaceMethods(string $key, WC_Shipping_Zone $zone, array $methods): void
    {
        $owned = self::ownedMethods();
        foreach ($owned[$key] ?? [] as $instanceId) {
            $zone->delete_shipping_method($instanceId);
        }
        $owned[$key] = [];
        foreach ($methods as $method) {
            $banded = $method->string('type') === self::BANDED;
            if ($banded && !class_exists(ShippingMethodSingle::class)) {
                $this->targets->log->warning("{$method->string('gid')}: \"{$method->string('name')}\" is for a band of order weights or prices; activate Flexible Shipping to offer it, then import again.");
                continue;
            }
            $type = $banded ? self::FLEXIBLE_SHIPPING : $method->string('type');
            $instanceId = $zone->add_shipping_method($type);
            update_option("woocommerce_{$type}_{$instanceId}_settings", $banded ? self::bandedSettings($method) : array_filter([
                'title' => $method->string('name'),
                'cost' => $type === 'flat_rate' ? $method->string('cost') : null,
                'tax_status' => $type === 'flat_rate' ? 'taxable' : null,
                'requires' => $type === 'free_shipping' && $method->nullableString('minimum_amount') !== null ? 'min_amount' : null,
                'min_amount' => $type === 'free_shipping' ? $method->nullableString('minimum_amount') : null,
            ], static fn(?string $value): bool => $value !== null));
            $this->db->update(
                $this->db->prefix . 'woocommerce_shipping_zone_methods',
                ['is_enabled' => $method->bool('enabled') ? 1 : 0],
                ['instance_id' => $instanceId],
                ['%d'],
                ['%d'],
            );
            $owned[$key][] = $instanceId;
        }
        update_option(self::OWNED_METHODS_OPTION, $owned, false);
    }

    /**
     * A Flexible Shipping method with one rule: offered, at its cost, to an order inside every band.
     *
     * @return array<string, string>
     */
    private static function bandedSettings(Values $method): array
    {
        $unit = Options::string('woocommerce_weight_unit', 'kg');
        $conditions = [];
        foreach ($method->records('bands') as $band) {
            $weight = $band->string('by') === 'weight';
            $value = $weight
                ? number_format(wc_get_weight((float) $band->string('value'), $unit, $band->string('unit')), self::WEIGHT_DECIMALS, '.', '')
                : $band->string('value');
            $from = $band->string('limit') === 'from';
            $conditions[] = ['condition_id' => $weight ? 'weight' : 'value', 'min' => $from ? $value : '', 'max' => $from ? '' : $value];
        }

        return [
            'method_title' => $method->string('name'),
            'method_description' => $method->nullableString('description') ?? '',
            'tax_status' => 'taxable',
            'method_free_shipping' => '',
            'method_free_shipping_label' => '',
            'method_calculation_method' => 'sum',
            // The package leaves out what isn't shipped.
            'cart_calculation' => 'package',
            'method_rules' => (string) wp_json_encode([['conditions' => $conditions, 'cost_per_order' => $method->string('cost'), 'additional_costs' => [], 'special_action' => 'none']]),
        ];
    }

    /** @return array<string, list<int>> zone key => shipping method instance ids this writer created */
    private static function ownedMethods(): array
    {
        $owned = [];
        foreach (array_filter(Options::array(self::OWNED_METHODS_OPTION), static fn(mixed $ids): bool => is_array($ids)) as $key => $ids) {
            if (is_string($key)) {
                $owned[$key] = array_values(array_filter($ids, static fn(mixed $id): bool => is_int($id)));
            }
        }

        return $owned;
    }
}
