<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\SquareOnline;

use DateTimeImmutable;
use DateTimeZone;
use IdempotentImporter\Http\HttpTransport;
use IdempotentImporter\Http\Sleeper;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Identity;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\Page;
use IdempotentImporter\Source\Rest\RestClient;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Source\SourceReader;
use IdempotentImporter\Source\SquareOnline\Mapping\ItemMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\PlanMapper;

/**
 * Reads the seller's account from the Square API (cursor paging everywhere). Every node carries its
 * identity as `id` (`gid://square_online/<Type>/<Square id>`). Catalog items arrive with the objects they
 * reference — images, categories, item options and modifier lists — and their in-stock counts at the main location (the
 * location Square Online sells from), injected as `image_objects`, `category_objects`, `option_objects`,
 * `modifier_list_objects` and `inventory_counts`. Orders are searched location by location (Square takes at most ten per search)
 * and carry `variation_items` (each line's variation id → its item id), since a line names only the
 * variation. Return orders (itemized returns, and the return half of exchanges) are read from the same
 * searches as `Return` nodes. Every kind is incremental: catalog objects by `begin_time` (deleted ones included, so they are
 * retired, never re-created), stock by `updated_after` (the items whose counts changed are re-read),
 * customers and orders by `updated_at`.
 */
final class SquareOnlineReader implements SourceReader
{
    public const API_BASE = 'https://connect.squareup.com';
    /** SearchCatalogObjects takes up to 1000; 100 keeps one page's follow-up requests small. */
    public const CATALOG_PAGE_SIZE = 100;
    /** ListCustomers / SearchCustomers take 1–100. */
    public const CUSTOMER_PAGE_SIZE = 100;
    /** ListCustomerGroups takes 1–50. */
    public const GROUP_PAGE_SIZE = 50;
    /** SearchOrders takes up to 1000 (default 500). */
    public const ORDER_PAGE_SIZE = 100;
    /** Each page's order templates are read in one request, which takes up to 100. */
    public const SUBSCRIPTION_PAGE_SIZE = 100;
    /** SearchOrders takes at most ten location ids. */
    public const LOCATIONS_PER_ORDER_SEARCH = 10;
    /** Draft orders are unsubmitted carts and API drafts, never part of the store's history. */
    public const ORDER_STATES = ['OPEN', 'COMPLETED', 'CANCELED'];
    public const STOCK_STATE = 'IN_STOCK';

    private const ME = 'me';
    private const ACTIVE = 'ACTIVE';
    private const PRODUCT_SET = 'PRODUCT_SET';
    private const PHASE_ITEMS = 'items';
    private const PHASE_STOCK = 'stock';
    private const CURSOR_SEPARATOR = ':';
    private const RFC3339 = 'Y-m-d\TH:i:s\Z';
    private const TYPES = ['ITEM' => 'Item', 'CATEGORY' => 'Category'];

    private ?Node $merchant = null;
    /** @var list<Node>|null */
    private ?array $locations = null;
    /** @var array<string, string>|null customer group id → name, read once when a customer is in one */
    private ?array $groups = null;

    public function __construct(private readonly RestClient $client) {}

    public static function connect(string $apiBase, #[\SensitiveParameter] string $accessToken, HttpTransport $transport, Sleeper $sleeper): self
    {
        return new self(new RestClient('Square', $apiBase, new SquareOnlineAuthorizer($accessToken), $transport, $sleeper));
    }

    #[\Override]
    public function shop(): Node
    {
        $merchant = $this->merchant();
        $sites = $this->required('/v2/sites')->list('sites');

        return self::identified('Merchant', $merchant->string('id'), [
            ...$merchant->raw(),
            'locations' => array_map(static fn(Node $location): array => $location->raw(), $this->locations()),
            'sites' => array_map(static fn(Node $site): array => $site->raw(), $sites),
        ]);
    }

    #[\Override]
    public function page(Kind $kind, ?string $cursor, ?DateTimeImmutable $since, string $filter): Page
    {
        return match ($kind) {
            Kind::Collection => $this->categories($cursor, $since),
            Kind::Product => $this->items($cursor, $since),
            Kind::SellingPlan => $this->plans($cursor),
            Kind::Customer => $this->customers($cursor, $since),
            Kind::Order => $this->orders($cursor, $since, false),
            Kind::Return => $this->orders($cursor, $since, true),
            Kind::Subscription => $this->subscriptions($cursor),
            Kind::Discount => $this->pricingRules($cursor, $since),
            default => throw new SourceError("Square Online has no {$kind->value}."),
        };
    }

    #[\Override]
    public function node(Kind $kind, string $gid): ?Node
    {
        $id = rawurlencode(Identity::sourceId($gid));

        return match ($kind) {
            Kind::Product => $this->catalogObject($id, 'ITEM'),
            Kind::Collection => $this->catalogObject($id, 'CATEGORY'),
            Kind::Customer => $this->customer($id),
            Kind::Order => $this->orderById($id, false),
            Kind::Return => $this->orderById($id, true),
            Kind::Discount => $this->pricingRule($id),
            default => throw new SourceError("Square Online can't read a single {$kind->value}."),
        };
    }

    #[\Override]
    public function isIncremental(Kind $kind): bool
    {
        return in_array($kind, [Kind::Collection, Kind::Product, Kind::Customer, Kind::Order, Kind::Return, Kind::Discount], true);
    }

    /** The location Square Online sells from: the seller's main location, else its first active one. */
    public function mainLocationId(): string
    {
        $main = $this->merchant()->optionalString('main_location_id');
        if ($main !== null) {
            return $main;
        }
        foreach ($this->locations() as $location) {
            if ($location->optionalString('status') === self::ACTIVE) {
                return $location->string('id');
            }
        }

        throw new SourceError('The Square account has no active location.');
    }

    private function categories(?string $cursor, ?DateTimeImmutable $since): Page
    {
        $search = $this->catalogSearch('CATEGORY', $cursor, $since);
        $related = self::byId($search->list('related_objects'));
        $categories = $search->list('objects');
        $related = $this->withMissing($related, self::references($categories));
        $nodes = array_map(fn(Node $category): Node => $this->assembled($category, $related, []), $categories);
        $next = $search->optionalString('cursor');

        return new Page($nodes, $next !== null, $next);
    }

    /**
     * Items. A full run reads every item; an incremental run reads the items changed since $since (deleted
     * ones included), then the items whose stock changed since then. The cursor is "<phase>:<Square cursor>".
     */
    private function items(?string $cursor, ?DateTimeImmutable $since): Page
    {
        [$phase, $squareCursor] = array_pad(explode(self::CURSOR_SEPARATOR, $cursor ?? self::PHASE_ITEMS, 2), 2, '');
        if ($phase === self::PHASE_STOCK && $since !== null) {
            return $this->restocked($squareCursor === '' ? null : $squareCursor, $since);
        }
        $search = $this->catalogSearch('ITEM', $squareCursor === '' ? null : $squareCursor, $since);
        $nodes = $this->assembleItems($search->list('objects'), self::byId($search->list('related_objects')));
        $next = $search->optionalString('cursor');
        if ($next !== null) {
            return new Page($nodes, true, self::PHASE_ITEMS . self::CURSOR_SEPARATOR . $next);
        }

        return new Page($nodes, $since !== null, $since === null ? null : self::PHASE_STOCK . self::CURSOR_SEPARATOR);
    }

    /** One page of stock counts changed since $since at any location, as the items they belong to. */
    private function restocked(?string $cursor, DateTimeImmutable $since): Page
    {
        $counts = $this->required('/v2/inventory/counts/batch-retrieve', [
            'states' => [self::STOCK_STATE],
            'updated_after' => self::time($since),
            ...self::cursor($cursor),
        ]);
        $variationIds = self::unique(array_map(static fn(Node $count): ?string => $count->optionalString('catalog_object_id'), $counts->list('counts')));
        $itemIds = [];
        if ($variationIds !== []) {
            foreach ($this->batch($variationIds, false)->list('objects') as $variation) {
                $itemIds[] = $variation->child('item_variation_data')?->optionalString('item_id');
            }
        }
        $itemIds = self::unique($itemIds);
        $nodes = [];
        if ($itemIds !== []) {
            $items = $this->batch($itemIds, true);
            $nodes = $this->assembleItems($items->list('objects'), self::byId($items->list('related_objects')));
        }
        $next = $counts->optionalString('cursor');

        return new Page($nodes, $next !== null, $next === null ? null : self::PHASE_STOCK . self::CURSOR_SEPARATOR . $next);
    }

    /**
     * @param list<Node> $items
     * @param array<string, Node> $related
     *
     * @return list<Node>
     */
    private function assembleItems(array $items, array $related): array
    {
        $live = array_values(array_filter($items, static fn(Node $item): bool => !self::isDeleted($item)));
        $related = $this->withMissing($related, self::references($live));
        $counts = $this->stock($live);

        return array_map(fn(Node $item): Node => $this->assembled($item, $related, $counts), $items);
    }

    /**
     * A catalog object with the objects it references, by kind, and (for an item) its variations' counts.
     * A deleted object is passed on as Square sent it: it is retired.
     *
     * @param array<string, Node> $related
     * @param array<string, list<array<array-key, mixed>>> $counts by variation id
     */
    private function assembled(Node $object, array $related, array $counts): Node
    {
        $id = $object->string('id');
        $type = self::TYPES[$object->string('type')] ?? throw new SourceError("Square catalog object {$id} is not an item or a category.");
        if (self::isDeleted($object)) {
            return self::identified($type, $id, $object->raw());
        }
        $referenced = static fn(string $kind): array => array_values(array_map(
            static fn(Node $node): array => $node->raw(),
            array_filter(
                array_map(static fn(string $ref): ?Node => $related[$ref] ?? null, self::references([$object])),
                static fn(?Node $node): bool => $node !== null && $node->string('type') === $kind && !self::isDeleted($node),
            ),
        ));
        $extra = ['image_objects' => $referenced('IMAGE')];
        if ($type === 'Item') {
            $variationCounts = [];
            foreach ($object->child('item_data')?->list('variations') ?? [] as $variation) {
                $variationCounts = [...$variationCounts, ...($counts[$variation->string('id')] ?? [])];
            }
            $extra += [
                'category_objects' => $referenced('CATEGORY'),
                'option_objects' => $referenced('ITEM_OPTION'),
                'modifier_list_objects' => $referenced('MODIFIER_LIST'),
                'inventory_counts' => $variationCounts,
                'main_location_id' => $this->mainLocationId(),
                'locations' => array_map(static fn(Node $location): array => ['id' => $location->string('id'), 'name' => $location->optionalString('name')], $this->locations()),
            ];
        }

        return self::identified($type, $id, [...$object->raw(), ...$extra]);
    }

    /**
     * In-stock counts at every location of every variation of these items.
     *
     * @param list<Node> $items
     *
     * @return array<string, list<array<array-key, mixed>>> by variation id
     */
    private function stock(array $items): array
    {
        $variationIds = [];
        foreach ($items as $item) {
            foreach ($item->child('item_data')?->list('variations') ?? [] as $variation) {
                $variationIds[] = $variation->string('id');
            }
        }
        $variationIds = self::unique($variationIds);
        $counts = [];
        $cursor = null;
        while ($variationIds !== []) {
            $page = $this->required('/v2/inventory/counts/batch-retrieve', [
                'catalog_object_ids' => $variationIds,
                'states' => [self::STOCK_STATE],
                ...self::cursor($cursor),
            ]);
            foreach ($page->list('counts') as $count) {
                $counts[$count->string('catalog_object_id')][] = $count->raw();
            }
            $cursor = $page->optionalString('cursor');
            if ($cursor === null) {
                break;
            }
        }

        return $counts;
    }

    private function customers(?string $cursor, ?DateTimeImmutable $since): Page
    {
        $page = $since === null
            ? $this->client->get('/v2/customers', [
                'limit' => self::CUSTOMER_PAGE_SIZE,
                'sort_field' => 'CREATED_AT',
                'sort_order' => 'ASC',
                ...self::cursor($cursor),
            ])
            : $this->client->query('/v2/customers/search', [
                'limit' => self::CUSTOMER_PAGE_SIZE,
                'query' => [
                    'filter' => ['updated_at' => ['start_at' => self::time($since)]],
                    'sort' => ['field' => 'CREATED_AT', 'order' => 'ASC'],
                ],
                ...self::cursor($cursor),
            ]);
        $page ??= throw new SourceError('Square has no customers endpoint for this account.');
        $nodes = array_map(fn(Node $customer): Node => self::identified('Customer', $customer->string('id'), $this->withGroups($customer)), $page->list('customers'));
        $next = $page->optionalString('cursor');

        return new Page($nodes, $next !== null, $next);
    }

    private function customer(string $id): ?Node
    {
        $customer = $this->client->get("/v2/customers/{$id}")?->child('customer');

        return $customer === null ? null : self::identified('Customer', $customer->string('id'), $this->withGroups($customer));
    }

    /**
     * A customer, with the groups they are in as `groups` (`{id, name}`). One made since the groups were read is left out until the next run.
     *
     * @return array<array-key, mixed>
     */
    private function withGroups(Node $customer): array
    {
        $groups = [];
        foreach ($customer->strings('group_ids') as $id) {
            $name = $this->groups()[$id] ?? null;
            if ($name !== null) {
                $groups[] = ['id' => $id, 'name' => $name];
            }
        }

        return $groups === [] ? $customer->raw() : [...$customer->raw(), 'groups' => $groups];
    }

    /** @return array<string, string> */
    private function groups(): array
    {
        if ($this->groups === null) {
            $this->groups = [];
            $cursor = null;
            do {
                $page = $this->client->get('/v2/customers/groups', ['limit' => self::GROUP_PAGE_SIZE, ...self::cursor($cursor)]);
                foreach ($page?->list('groups') ?? [] as $group) {
                    $this->groups[$group->string('id')] = $group->string('name');
                }
                $cursor = $page?->optionalString('cursor');
            } while ($cursor !== null);
        }

        return $this->groups;
    }

    /**
     * Orders (sales, and the sale half of exchanges) or, with $returns, return orders (itemized returns and
     * the return half of exchanges), ten locations at a time; the cursor is "<location group>:<Square cursor>".
     * Both read the same searches: a return order with no sale lines is only a return.
     */
    private function orders(?string $cursor, ?DateTimeImmutable $since, bool $returns): Page
    {
        $groups = array_chunk(self::unique(array_map(static fn(Node $location): string => $location->string('id'), $this->locations())), self::LOCATIONS_PER_ORDER_SEARCH);
        [$group, $squareCursor] = array_pad(explode(self::CURSOR_SEPARATOR, $cursor ?? '0', 2), 2, '');
        $group = (int) $group;
        if (!isset($groups[$group])) {
            return new Page([], false, null);
        }
        $filter = ['state_filter' => ['states' => self::ORDER_STATES]];
        if ($since !== null) {
            $filter['date_time_filter'] = ['updated_at' => ['start_at' => self::time($since)]];
        }
        $search = $this->required('/v2/orders/search', [
            'location_ids' => $groups[$group],
            'limit' => self::ORDER_PAGE_SIZE,
            'query' => ['filter' => $filter, 'sort' => ['sort_field' => $since === null ? 'CREATED_AT' : 'UPDATED_AT', 'sort_order' => 'ASC']],
            ...self::cursor($squareCursor === '' ? null : $squareCursor),
        ]);
        $found = array_values(array_filter($search->list('orders'), static fn(Node $order): bool => $returns ? self::isReturn($order) : self::isSale($order)));
        $nodes = $returns ? array_map(self::returned(...), $found) : $this->withVariationItems($found);
        $next = $search->optionalString('cursor');
        if ($next !== null) {
            return new Page($nodes, true, $group . self::CURSOR_SEPARATOR . $next);
        }
        $following = $group + 1;

        return new Page($nodes, isset($groups[$following]), isset($groups[$following]) ? $following . self::CURSOR_SEPARATOR : null);
    }

    /** One order as a sale or, with $returns, as a return (null when it isn't one). */
    private function orderById(string $id, bool $returns): ?Node
    {
        $order = $this->client->get("/v2/orders/{$id}")?->child('order');
        if ($order === null) {
            return null;
        }
        if ($returns) {
            return self::isReturn($order) ? self::returned($order) : null;
        }

        return self::isSale($order) ? $this->withVariationItems([$order])[0] : null;
    }

    /** A sale: it sells something, or returns nothing (an empty or amount-only order is still an order). */
    private static function isSale(Node $order): bool
    {
        return $order->list('line_items') !== [] || $order->list('returns') === [];
    }

    private static function isReturn(Node $order): bool
    {
        return $order->list('returns') !== [];
    }

    private static function returned(Node $order): Node
    {
        return self::identified('Return', $order->string('id'), $order->raw());
    }

    /**
     * Orders identified, each with the item every line's variation belongs to (a line names only the
     * variation). A variation Square no longer has is left out: that line keeps its name but no product.
     *
     * @param list<Node> $orders
     *
     * @return list<Node>
     */
    private function withVariationItems(array $orders): array
    {
        $variationIds = [];
        foreach ($orders as $order) {
            foreach ($order->list('line_items') as $line) {
                $variationIds[] = $line->optionalString('catalog_object_id');
            }
        }
        $variationIds = self::unique($variationIds);
        $items = [];
        if ($variationIds !== []) {
            foreach ($this->batch($variationIds, false)->list('objects') as $variation) {
                $itemId = $variation->child('item_variation_data')?->optionalString('item_id');
                if ($itemId !== null && !self::isDeleted($variation)) {
                    $items[$variation->string('id')] = $itemId;
                }
            }
        }

        return array_map(static function (Node $order) use ($items): Node {
            $lines = [];
            foreach ($order->list('line_items') as $line) {
                $variationId = $line->optionalString('catalog_object_id');
                if ($variationId !== null && isset($items[$variationId])) {
                    $lines[$variationId] = $items[$variationId];
                }
            }

            return self::identified('Order', $order->string('id'), [...$order->raw(), 'variation_items' => $lines]);
        }, $orders);
    }

    /**
     * Pricing rules (Square's automatic discounts), each with its discount, its product sets and the type of every
     * catalog object those sets name (`products`: id → ITEM, ITEM_VARIATION or CATEGORY).
     */
    /**
     * One page of subscription plans, as one node per plan variation: what is sold. Each carries its plan's name, the
     * items it is offered on now (`eligible_items`: the plan's own, those in its categories, or all of them), the
     * discounts its phases name (`discount_objects`) and whether it is sold at the main location (`offered`). Read in
     * full every run, as an item joining a category changes a plan without touching it.
     */
    private function plans(?string $cursor): Page
    {
        $search = $this->catalogSearch('SUBSCRIPTION_PLAN', $cursor, null);
        $nodes = [];
        foreach ($search->list('objects') as $plan) {
            $data = $plan->requiredChild('subscription_plan_data');
            $variations = array_values(array_filter($data->list('subscription_plan_variations'), static fn(Node $variation): bool => !self::isDeleted($variation)));
            if ($variations === []) {
                continue;
            }
            $itemIds = $data->strings('eligible_item_ids');
            $discountIds = [];
            foreach ($variations as $variation) {
                foreach ($variation->requiredChild('subscription_plan_variation_data')->list('phases') as $phase) {
                    array_push($discountIds, ...($phase->child('pricing')?->strings('discount_ids') ?? []));
                }
            }
            $objects = array_filter($this->withMissing([], self::unique([...$itemIds, ...$discountIds])), static fn(Node $object): bool => !self::isDeleted($object));
            $items = array_filter(
                array_map(static fn(string $id): ?Node => $objects[$id] ?? null, $itemIds),
                static fn(?Node $item): bool => $item !== null && in_array($item->child('item_data')?->optionalString('product_type') ?? ItemMapper::DEFAULT_PRODUCT_TYPE, ItemMapper::PRODUCT_TYPES, true),
            );
            $categories = $data->strings('eligible_category_ids');
            $all = ($data->raw()['all_items'] ?? false) === true;
            $eligible = self::unique([
                ...array_map(static fn(Node $item): string => $item->string('id'), array_values($items)),
                ...($all || $categories !== [] ? $this->itemIds($all ? [] : $categories) : []),
            ]);
            foreach ($variations as $variation) {
                $nodes[] = self::identified('SubscriptionPlanVariation', $variation->string('id'), [
                    ...$variation->raw(),
                    'plan_name' => $data->optionalString('name'),
                    'eligible_items' => $eligible,
                    'discount_objects' => array_values(array_map(static fn(Node $object): array => $object->raw(), array_filter($objects, static fn(Node $object): bool => $object->string('type') === 'DISCOUNT'))),
                    'offered' => $this->atMainLocation($plan) && $this->atMainLocation($variation),
                ]);
            }
        }
        $next = $search->optionalString('cursor');

        return new Page($nodes, $next !== null, $next);
    }

    /**
     * One page of subscriptions at every location, each with its plan variation (`plan`, with the discounts its phases
     * name) and the order its billings copy (`template`), which names the items. Square can't list only the changed ones.
     */
    private function subscriptions(?string $cursor): Page
    {
        $search = $this->required('/v2/subscriptions/search', ['limit' => self::SUBSCRIPTION_PAGE_SIZE, ...self::cursor($cursor)]);
        $subscriptions = $search->list('subscriptions');
        $plans = $this->withMissing([], self::unique(array_map(static fn(Node $subscription): ?string => $subscription->optionalString('plan_variation_id'), $subscriptions)));
        $discountIds = [];
        foreach ($plans as $plan) {
            foreach ($plan->child('subscription_plan_variation_data')?->list('phases') ?? [] as $phase) {
                array_push($discountIds, ...($phase->child('pricing')?->strings('discount_ids') ?? []));
            }
        }
        $discounts = array_values(array_map(static fn(Node $discount): array => $discount->raw(), array_filter($this->withMissing([], self::unique($discountIds)), static fn(Node $discount): bool => !self::isDeleted($discount))));
        $templateIds = self::unique(array_map(self::templateId(...), $subscriptions));
        $templates = $templateIds === [] ? [] : self::byId($this->required('/v2/orders/batch-retrieve', ['order_ids' => $templateIds])->list('orders'));
        $nodes = [];
        foreach ($subscriptions as $subscription) {
            $plan = $plans[$subscription->optionalString('plan_variation_id') ?? ''] ?? null;
            $nodes[] = self::identified('Subscription', $subscription->string('id'), [
                ...$subscription->raw(),
                'plan' => $plan === null ? null : [...$plan->raw(), 'discount_objects' => $discounts],
                'template' => ($templates[self::templateId($subscription) ?? ''] ?? null)?->raw(),
            ]);
        }
        $next = $search->optionalString('cursor');

        return new Page($nodes, $next !== null, $next);
    }

    /** The order the billings of a subscription's last phase copy. */
    private static function templateId(Node $subscription): ?string
    {
        $phases = PlanMapper::phases($subscription);
        $last = array_pop($phases);

        return $last?->optionalString('order_template_id');
    }

    /**
     * The items in these categories (every item for none) that can be products.
     *
     * @param list<string> $categories
     *
     * @return list<string>
     */
    private function itemIds(array $categories): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->required('/v2/catalog/search-catalog-items', [
                'product_types' => ItemMapper::PRODUCT_TYPES,
                'limit' => self::CATALOG_PAGE_SIZE,
                ...($categories === [] ? [] : ['category_ids' => $categories]),
                ...self::cursor($cursor),
            ]);
            array_push($ids, ...array_map(static fn(Node $item): string => $item->string('id'), $page->list('items')));
            $cursor = $page->optionalString('cursor');
        } while ($cursor !== null);

        return $ids;
    }

    /** Whether a catalog object is sold at the main location; Square disables a plan by removing it from locations. */
    private function atMainLocation(Node $object): bool
    {
        $main = $this->mainLocationId();

        return ($object->raw()['present_at_all_locations'] ?? false) === true
            ? !in_array($main, $object->strings('absent_at_location_ids'), true)
            : in_array($main, $object->strings('present_at_location_ids'), true);
    }

    private function pricingRules(?string $cursor, ?DateTimeImmutable $since): Page
    {
        $search = $this->catalogSearch('PRICING_RULE', $cursor, $since);
        $rules = $search->list('objects');
        $nodes = $this->assembledRules($rules, self::byId($search->list('related_objects')));
        $next = $search->optionalString('cursor');

        return new Page($nodes, $next !== null, $next);
    }

    private function pricingRule(string $id): ?Node
    {
        $response = $this->client->get("/v2/catalog/object/{$id}", ['include_related_objects' => true]);
        $object = $response?->child('object');
        if ($response === null || $object === null || $object->string('type') !== 'PRICING_RULE' || self::isDeleted($object)) {
            return null;
        }

        return $this->assembledRules([$object], self::byId($response->list('related_objects')))[0];
    }

    /**
     * @param list<Node> $rules
     * @param array<string, Node> $related
     *
     * @return list<Node>
     */
    private function assembledRules(array $rules, array $related): array
    {
        $references = [];
        foreach ($rules as $rule) {
            $data = $rule->child('pricing_rule_data');
            $references = [...$references, ...array_filter([
                $data?->optionalString('discount_id'), $data?->optionalString('match_products_id'),
                $data?->optionalString('apply_products_id'), $data?->optionalString('exclude_products_id'),
                ...($data?->strings('time_period_ids') ?? []),
            ])];
        }
        $related = $this->withMissing($related, self::unique($references));
        // A set of two sets (buy X get Y) names its products a level further down.
        $products = self::productsOf($references, $related);
        $related = $this->withMissing($related, self::unique($products));
        $related = $this->withMissing($related, self::unique(self::productsOf($products, $related)));

        $timezone = $this->mainTimezone();

        return array_map(static function (Node $rule) use ($related, $timezone): Node {
            $id = $rule->string('id');
            if (self::isDeleted($rule)) {
                return self::identified('PricingRule', $id, $rule->raw());
            }
            $data = $rule->child('pricing_rule_data');
            $object = static fn(?string $ref): ?array => $ref === null || !isset($related[$ref]) || self::isDeleted($related[$ref]) ? null : $related[$ref]->raw();
            $sets = [];
            foreach (['match_products_id' => 'match_set', 'apply_products_id' => 'apply_set', 'exclude_products_id' => 'exclude_set'] as $field => $key) {
                $sets[$key] = $object($data?->optionalString($field));
            }
            $types = $inner = [];
            $named = self::productsOf(array_filter([$data?->optionalString('match_products_id'), $data?->optionalString('apply_products_id'), $data?->optionalString('exclude_products_id')]), $related);
            foreach ([...$named, ...self::productsOf($named, $related)] as $product) {
                if (isset($related[$product]) && !self::isDeleted($related[$product])) {
                    $types[$product] = $related[$product]->string('type');
                    if ($types[$product] === self::PRODUCT_SET) {
                        $inner[$product] = $related[$product]->raw();
                    }
                }
            }

            $periods = array_map($object, $data?->strings('time_period_ids') ?? []);

            return self::identified('PricingRule', $id, [
                ...$rule->raw(),
                'time_periods' => array_values(array_filter($periods, static fn(?array $period): bool => $period !== null)),
                'discount_object' => $object($data?->optionalString('discount_id')),
                ...$sets,
                'products' => $types,
                'inner_sets' => $inner,
                'timezone' => $timezone,
            ]);
        }, $rules);
    }

    /**
     * What the product sets among these objects name: items, variations, categories or further sets.
     *
     * @param array<array-key, string> $ids
     * @param array<string, Node> $related
     *
     * @return list<string>
     */
    private static function productsOf(array $ids, array $related): array
    {
        $products = [];
        foreach ($ids as $id) {
            $set = $related[$id] ?? null;
            if ($set !== null && $set->string('type') === self::PRODUCT_SET && !self::isDeleted($set)) {
                $data = $set->child('product_set_data');
                $products = [...$products, ...($data?->strings('product_ids_any') ?? []), ...($data?->strings('product_ids_all') ?? [])];
            }
        }

        return $products;
    }

    /** The main location's timezone: a pricing rule's dates and times are the seller's local ones. */
    private function mainTimezone(): ?string
    {
        $main = $this->mainLocationId();
        foreach ($this->locations() as $location) {
            if ($location->string('id') === $main) {
                return $location->optionalString('timezone');
            }
        }

        return null;
    }

    private function catalogObject(string $id, string $type): ?Node
    {
        $response = $this->client->get("/v2/catalog/object/{$id}", ['include_related_objects' => true]);
        $object = $response?->child('object');
        if ($response === null || $object === null || $object->string('type') !== $type || self::isDeleted($object)) {
            return null;
        }
        $related = self::byId($response->list('related_objects'));

        return $type === 'ITEM'
            ? $this->assembleItems([$object], $related)[0]
            : $this->assembled($object, $this->withMissing($related, self::references([$object])), []);
    }

    private function catalogSearch(string $type, ?string $cursor, ?DateTimeImmutable $since): Node
    {
        $body = ['object_types' => [$type], 'include_related_objects' => true, 'limit' => self::CATALOG_PAGE_SIZE];
        if ($since !== null) {
            $body += ['begin_time' => self::time($since), 'include_deleted_objects' => true];
        }

        return $this->required('/v2/catalog/search', [...$body, ...self::cursor($cursor)]);
    }

    /**
     * Catalog objects by id (and, with $related, the objects they reference).
     *
     * @param list<string> $ids
     */
    private function batch(array $ids, bool $related): Node
    {
        return $this->required('/v2/catalog/batch-retrieve', ['object_ids' => $ids, 'include_related_objects' => $related]);
    }

    /**
     * $related plus any of $ids it lacks, read in one batch (Square's related objects don't include item
     * options, and may leave out variation images).
     *
     * @param array<string, Node> $related
     * @param list<string> $ids
     *
     * @return array<string, Node>
     */
    private function withMissing(array $related, array $ids): array
    {
        $missing = array_values(array_filter($ids, static fn(string $id): bool => !isset($related[$id])));

        return $missing === [] ? $related : [...$related, ...self::byId($this->batch($missing, false)->list('objects'))];
    }

    /**
     * The ids of the images, categories, item options and modifier lists catalog objects reference, sorted.
     *
     * @param list<Node> $objects
     *
     * @return list<string>
     */
    private static function references(array $objects): array
    {
        $ids = [];
        foreach ($objects as $object) {
            $category = $object->child('category_data');
            if ($category !== null) {
                $ids = [...$ids, ...$category->strings('image_ids')];
            }
            $item = $object->child('item_data');
            if ($item === null) {
                continue;
            }
            $ids = [...$ids, ...$item->strings('image_ids')];
            foreach ($item->list('categories') as $category) {
                $ids[] = $category->string('id');
            }
            foreach ($item->list('item_options') as $option) {
                $ids[] = $option->optionalString('item_option_id');
            }
            foreach ($item->list('modifier_list_info') as $modifiers) {
                $ids[] = $modifiers->optionalString('modifier_list_id');
            }
            foreach ($item->list('variations') as $variation) {
                $ids = [...$ids, ...($variation->child('item_variation_data')?->strings('image_ids') ?? [])];
            }
        }

        return self::unique($ids);
    }

    private function merchant(): Node
    {
        return $this->merchant ??= $this->required('/v2/merchants/' . self::ME)->requiredChild('merchant');
    }

    /** @return list<Node> */
    private function locations(): array
    {
        return $this->locations ??= $this->required('/v2/locations')->list('locations');
    }

    /**
     * A GET (no body) or a JSON POST query (a body) that must answer.
     *
     * @param array<string, mixed>|null $body
     */
    private function required(string $path, ?array $body = null): Node
    {
        $response = $body === null ? $this->client->get($path) : $this->client->query($path, $body);

        return $response ?? throw new SourceError("Square has no {$path} for this account.");
    }

    /** @return array{cursor?: string} */
    private static function cursor(?string $cursor): array
    {
        return $cursor === null || $cursor === '' ? [] : ['cursor' => $cursor];
    }

    /**
     * @param list<Node> $objects
     *
     * @return array<string, Node>
     */
    private static function byId(array $objects): array
    {
        $byId = [];
        foreach ($objects as $object) {
            $byId[$object->string('id')] = $object;
        }

        return $byId;
    }

    /**
     * @param list<?string> $ids
     *
     * @return list<string> distinct, sorted, without nulls
     */
    private static function unique(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn(?string $id): bool => $id !== null && $id !== '')));
        sort($ids, SORT_STRING);

        return $ids;
    }

    private static function isDeleted(Node $object): bool
    {
        return ($object->raw()['is_deleted'] ?? false) === true;
    }

    private static function time(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format(self::RFC3339);
    }

    /** @param array<array-key, mixed> $raw */
    private static function identified(string $type, string $id, array $raw): Node
    {
        $gid = Identity::of(SquareOnlineAdapter::ID, $type, $id);

        return new Node([...$raw, 'id' => $gid], $gid);
    }
}
