<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Shopify\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Support\Decimal;

/**
 * Delivery profile → WooCommerce shipping zones. A flat price becomes flat rate; a zero price becomes
 * free shipping, with a minimum order amount when Shopify sets one. A rate for a band of order weights or prices
 * is a `banded` method, which needs Flexible Shipping (Wp\Writer\DeliveryProfileWriter). Carrier-calculated rates
 * are reported, not approximated.
 */
final class DeliveryProfileMapper implements Mapper
{
    private const VERSION = 2;
    private const RATE_DEFINITION = 'DeliveryRateDefinition';
    private const PRICE_FIELD = 'TOTAL_PRICE';
    private const WEIGHT_FIELD = 'TOTAL_WEIGHT';
    private const AT_LEAST = 'GREATER_THAN_OR_EQUAL_TO';
    private const AT_MOST = 'LESS_THAN_OR_EQUAL_TO';

    #[\Override]
    public function kind(): Kind
    {
        return Kind::DeliveryProfile;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    #[\Override]
    public function map(Node $node): Desired
    {
        if (!$node->bool('default')) {
            throw new Unsupported("Delivery profile \"{$node->string('name')}\" applies to specific products; WooCommerce zones are store-wide (needs shipping classes or a table-rate plugin).");
        }
        $zones = [];
        $warnings = [];
        foreach ($node->list('profileLocationGroups') as $group) {
            foreach ($group->list('locationGroupZones') as $groupZone) {
                $zone = $groupZone->requiredChild('zone');
                $methods = [];
                foreach ($groupZone->list('methodDefinitions') as $method) {
                    $mapped = self::method($method);
                    if (is_string($mapped)) {
                        $warnings[] = "Shipping zone \"{$zone->string('name')}\": {$mapped}";
                    } else {
                        $methods[] = $mapped;
                    }
                }
                $zones[] = ['gid' => $zone->id(), 'name' => $zone->string('name'), ...self::locations($zone), 'methods' => $methods];
            }
        }

        return new Desired(Kind::DeliveryProfile, $node->id(), ['name' => $node->string('name'), 'zones' => $zones], [], $warnings);
    }

    /** @return array{rest_of_world: bool, locations: list<string>} WooCommerce zone locations: "CA" or "CA:AB" */
    private static function locations(Node $zone): array
    {
        $restOfWorld = false;
        $locations = [];
        foreach ($zone->list('countries') as $country) {
            $code = $country->requiredChild('code');
            if ($code->bool('restOfWorld')) {
                $restOfWorld = true;
                continue;
            }
            $countryCode = $code->string('countryCode');
            $provinces = $country->list('provinces');
            if ($provinces === []) {
                $locations[] = $countryCode;
            }
            foreach ($provinces as $province) {
                $locations[] = $countryCode . ':' . $province->string('code');
            }
        }

        return ['rest_of_world' => $restOfWorld, 'locations' => $locations];
    }

    /** @return array<string, mixed>|string the method, or why it can't be mirrored */
    private static function method(Node $method): array|string
    {
        $name = $method->string('name');
        $rate = $method->requiredChild('rateProvider');
        if ($rate->typename() !== self::RATE_DEFINITION) {
            return "\"{$name}\" uses carrier-calculated rates.";
        }
        $price = $rate->requiredChild('price')->decimal('amount');
        $bands = [];
        foreach ($method->list('methodConditions') as $condition) {
            $criteria = $condition->requiredChild('conditionCriteria');
            $field = $condition->string('field');
            $operator = $condition->string('operator');
            if (!in_array($field, [self::PRICE_FIELD, self::WEIGHT_FIELD], true) || !in_array($operator, [self::AT_LEAST, self::AT_MOST], true)) {
                return "\"{$name}\" has a condition ({$field} {$operator}) that no shipping method here can express.";
            }
            $weight = $field === self::WEIGHT_FIELD;
            $bands[] = [
                'by' => $weight ? 'weight' : 'price',
                'limit' => $operator === self::AT_LEAST ? 'from' : 'to',
                'value' => $criteria->decimal($weight ? 'value' : 'amount'),
                'unit' => $weight ? (Fields::WEIGHT_UNITS[$criteria->string('unit')] ?? Fields::DEFAULT_WEIGHT_UNIT) : null,
            ];
        }
        $free = Decimal::isZero($price);
        // WooCommerce's own free shipping knows one condition: a minimum amount.
        $minimum = $free && count($bands) === 1 && $bands[0]['by'] === 'price' && $bands[0]['limit'] === 'from' ? $bands[0]['value'] : null;
        $banded = $bands !== [] && $minimum === null;

        return [
            'gid' => $method->id(),
            'name' => $name,
            'description' => $method->optionalString('description'),
            'enabled' => $method->bool('active'),
            'type' => $banded ? 'banded' : ($free ? 'free_shipping' : 'flat_rate'),
            'cost' => $price,
            'minimum_amount' => $minimum,
            'bands' => $banded ? $bands : [],
        ];
    }
}
