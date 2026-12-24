<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Companion;

use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Wp\Log;
use IdempotentImporter\Wp\Meta\MetaSync;
use IdempotentImporter\Wp\Meta\WpMeta;
use IdempotentImporter\Wp\Writer\Targets;
use IdempotentImporter\Wp\Writer\UnresolvedDependency;
use WooB2bCompanies\Catalog;
use WooB2bCompanies\Group;
use WooB2bCompanies\PriceList;
use WooB2bCompanies\Terms;
use WooB2bCompanies\Wp\Store;

/**
 * Writes a customer's `b2b_group` (Mapping/B2bContract) into the wp-woo-b2b-companies companion: the group, its
 * price list and its catalog, each upserted by the group's source id (so every member names the same records
 * and a re-run writes nothing), and the customer put in it. A customer no longer in a group is taken out of the
 * one this importer put them in. Each priced product and catalog category must already be mirrored; until then
 * the customer is deferred to the next run. Without the companion the group is kept as `_mirror_b2b_group` user
 * meta and the run warns.
 */
final class B2bCompanies
{
    private const MIRROR_FIELD = '_mirror_b2b_group';
    /** User meta: the group this importer put the customer in, so only that membership is ever undone. */
    private const MIRRORED_GROUP = '_mirror_b2b_group_id';

    public function __construct(private readonly Targets $targets, private readonly Log $log) {}

    public static function active(): bool
    {
        return class_exists(Store::class);
    }

    /** @throws UnresolvedDependency when a priced product or a catalog category isn't mirrored yet */
    public function apply(int $userId, string $gid, ?Values $group): void
    {
        $meta = WpMeta::user($userId);
        if (!self::active()) {
            MetaSync::fields($meta, [self::MIRROR_FIELD => $group === null ? null : wp_json_encode($group->all())]);
            if ($group !== null) {
                $this->log->warning("{$gid}: in a customer group at its source; activate wp-woo-b2b-companies to give them its prices (kept as meta).");
            }

            return;
        }
        MetaSync::fields($meta, [self::MIRROR_FIELD => null]);
        $mirrored = get_user_meta($userId, self::MIRRORED_GROUP, true);
        $mirroredId = is_numeric($mirrored) ? (int) $mirrored : 0;
        if ($group === null) {
            if ($mirroredId > 0) {
                Store::setGroup($userId, 0);
                delete_user_meta($userId, self::MIRRORED_GROUP);
            }

            return;
        }
        $groupId = $this->group($group);
        Store::setGroup($userId, $groupId);
        if ($mirroredId !== $groupId) {
            update_user_meta($userId, self::MIRRORED_GROUP, (string) $groupId);
        }
    }

    private function group(Values $group): int
    {
        $external = $group->string('gid');
        $name = $group->string('name');
        $prices = [];
        foreach ($group->records('prices') as $price) {
            $amount = $price->raw('price');
            $variant = $price->nullableString('variant_gid');
            $productId = $variant === null ? $this->targets->require(Kind::Product, $price->string('product_gid')) : $this->targets->require(Kind::Variant, $variant);
            $prices[$productId] = is_int($amount) || is_float($amount) ? (float) $amount : 0.0;
        }
        $raw = $group->raw('discount');
        $discount = is_int($raw) || is_float($raw) ? (float) $raw : 0.0;
        $priceList = $prices === [] && $discount <= 0.0
            ? 0
            : Store::upsert(Store::PRICE_LIST, $external, new PriceList($name, $discount, $prices, $external));
        $catalog = $group->record('catalog');
        $catalogId = $catalog === null ? 0 : Store::upsert(Store::CATALOG, $external, new Catalog(
            $name,
            [],
            $this->targets->requireAll(Kind::Collection, $catalog->strings('collection_gids')),
            $external,
        ));

        return Store::upsert(Store::GROUP, $external, new Group($name, new Terms(null, $group->bool('tax_exempt'), $priceList, $catalogId), $external));
    }
}
