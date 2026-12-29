<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Support;

use IdempotentImporter\Http\HttpResponse;
use IdempotentImporter\Support\Read;
use RuntimeException;

/**
 * A Magento store of any size, as LargeShop is an Ecwid store of any size: its reader keeps every product for as long
 * as a run takes, for the prices of customer groups, which a small store doesn't show. The recorded v1 store is followed
 * by copies of its products (in rounds of all of them, a configurable one with its children), customers and orders, with
 * ids, SKUs, addresses and pictures of their own. An order is by a copied customer, or by a guest where the recorded one
 * is, and for one round of the products. It answers the searches that MagentoReader makes; every other request is
 * answered from the recorded store.
 */
final class LargeMagento implements Responder
{
    /** Copies are numbered from here, clear of the recorded ids; the children of configurable products from FIRST_CHILD. */
    public const FIRST_ID = 1_000_000;
    public const FIRST_CHILD = 2_000_000;
    private const SEARCHES = '#^(/rest/[^/]+/V1/)(products|customers/search|orders|shipments|creditmemos|inventory/source-items)$#D';
    private const NOT_VISIBLE = 1;
    /** An order's lines are numbered `<order id><line's recorded id>`. */
    private const LINES_PER_ORDER = 10_000;
    /** What a copy of a SKU, an address or a picture ends in, before its round. */
    private const ROUND = '-r';

    private readonly FixtureResponder $recorded;

    public function __construct(private readonly int $products, private readonly int $customers, private readonly int $orders)
    {
        $this->recorded = new FixtureResponder('magento', 'v1');
    }

    /** A store described as `<products> <customers> <orders>`, the copies of each. */
    public static function described(string $counts): self
    {
        if (preg_match('/^(\d+) (\d+) (\d+)$/', trim($counts), $parts) !== 1 || (int) $parts[1] < 5 || (int) $parts[2] < 1) {
            throw new RuntimeException("Not '<products, at least 5> <customers, at least 1> <orders>': {$counts}");
        }

        return new self((int) $parts[1], (int) $parts[2], (int) $parts[3]);
    }

    public function respond(string $method, string $url, string $body): HttpResponse
    {
        if ($method !== 'GET' || preg_match(self::SEARCHES, (string) parse_url($url, PHP_URL_PATH), $parts) !== 1) {
            return $this->recorded->respond($method, $url, $body);
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $criteria = Read::array($query['searchCriteria'] ?? null);
        $filter = Read::arrays(Read::arrays($criteria['filterGroups'] ?? null)[0]['filters'] ?? null)[0] ?? [];
        $field = Read::string($filter['field'] ?? null);
        $values = explode(',', Read::string($filter['value'] ?? null) ?? '');
        $store = (string) preg_replace('#(/rest/[^/]+/V1/).*$#', '$1', $url);
        $found = match ($parts[2]) {
            'products' => $this->foundProducts($store, isset($query['fields']), $field, $values),
            'customers/search' => $this->foundCustomers($store),
            'orders' => $this->foundOrders($store, $field === 'entity_id' ? $values : null),
            'shipments' => $this->shipments($store, $values),
            'creditmemos' => [], // as in the recorded store
            default => $this->stock($store, $values),
        };
        $size = max(1, Read::int($criteria['pageSize'] ?? null));
        $page = max(1, Read::int($criteria['currentPage'] ?? null));
        $items = array_map(static fn(callable $make): array => $make(), array_slice($found, ($page - 1) * $size, $size));

        return new HttpResponse(200, json_encode(['items' => $items, 'total_count' => count($found)], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * What a search finds, each made only when its page is asked for.
     *
     * @param list<string> $values
     *
     * @return list<callable(): array<array-key, mixed>>
     */
    private function foundProducts(string $store, bool $forPrices, ?string $field, array $values): array
    {
        [$shown, $children] = $forPrices ? $this->split($this->search($store . 'products', ['fields' => 'items[id,sku,type_id,status,visibility,price,tier_prices,custom_attributes,extension_attributes[website_ids,configurable_product_links]],search_criteria,total_count']))
            : [$this->search($store . 'products', self::filter('visibility', '1', 'neq')), $this->search($store . 'products', self::filter('entity_id', '121,122', 'in'))];
        $found = [];
        foreach ([...$shown, ...$children] as $product) {
            $found[Read::int($product['id'] ?? null)] = static fn(): array => $product;
        }
        for ($index = 0; $index < $this->products; ++$index) {
            $found[self::FIRST_ID + $index] = fn(): array => $this->copied($shown[$index % count($shown)], $shown, $children, intdiv($index, count($shown)));
        }
        for ($round = 0; $round < intdiv($this->products, count($shown)); ++$round) {
            foreach ($children as $sort => $child) {
                $found[self::FIRST_CHILD + $round * count($children) + $sort] = fn(): array => $this->copied($child, $shown, $children, $round);
            }
        }
        if ($field === 'entity_id') {
            return array_values(array_intersect_key($found, array_flip(array_map(intval(...), $values))));
        }

        return $forPrices ? array_values($found) : array_values(array_filter(
            $found,
            static fn(int $id): bool => $id < self::FIRST_CHILD && !in_array($id, array_column($children, 'id'), true),
            ARRAY_FILTER_USE_KEY,
        ));
    }

    /**
     * @param list<array<array-key, mixed>> $products
     *
     * @return array{list<array<array-key, mixed>>, list<array<array-key, mixed>>} those shown in the catalog, and the children of others
     */
    private function split(array $products): array
    {
        $isChild = static fn(array $product): bool => ($product['visibility'] ?? null) === self::NOT_VISIBLE;

        return [array_values(array_filter($products, static fn(array $product): bool => !$isChild($product))), array_values(array_filter($products, $isChild))];
    }

    /**
     * A product, or an order's line, as the round's copies of the recorded products have it.
     *
     * @param array<array-key, mixed> $data
     * @param list<array<array-key, mixed>> $shown
     * @param list<array<array-key, mixed>> $children
     *
     * @return array<array-key, mixed>
     */
    private function copied(array $data, array $shown, array $children, int $round): array
    {
        $ids = [];
        foreach ([[$shown, self::FIRST_ID], [$children, self::FIRST_CHILD]] as [$products, $first]) {
            foreach (array_column($products, 'id') as $sort => $id) {
                $ids[Read::int($id)] = $first + $round * count($products) + $sort;
            }
        }
        if (isset($data['type_id'], $data['id'])) { // a product; other things have ids of their own
            $data['id'] = $ids[Read::int($data['id'])] ?? $data['id'];
        }

        return self::renamed($data, $ids, self::ROUND . $round);
    }

    /**
     * @param array<array-key, mixed> $data
     * @param array<int, int> $ids recorded product id → the copy's
     *
     * @return array<array-key, mixed>
     */
    private static function renamed(array $data, array $ids, string $end): array
    {
        if (($data['attribute_code'] ?? null) === 'url_key' && is_string($data['value'] ?? null)) {
            $data['value'] .= $end;
        }
        foreach ($data as $name => $value) {
            $data[$name] = match (true) {
                $name === 'configurable_product_links' => array_map(static fn(mixed $id): int => $ids[Read::int($id)] ?? Read::int($id), array_values(Read::array($value))),
                is_array($value) => self::renamed($value, $ids, $end),
                $name === 'product_id' => $ids[Read::int($value)] ?? $value,
                $name === 'sku' && is_string($value) => $value . $end,
                is_string($value) && str_ends_with($value, '.png') => substr($value, 0, -strlen('.png')) . "{$end}.png",
                default => $value,
            };
        }

        return $data;
    }

    /** @return list<callable(): array<array-key, mixed>> */
    private function foundCustomers(string $store): array
    {
        $recorded = $this->search($store . 'customers/search', []);
        $found = array_map(static fn(array $customer): callable => static fn(): array => $customer, $recorded);
        for ($index = 0; $index < $this->customers; ++$index) {
            $found[] = static function () use ($recorded, $index): array {
                $id = self::FIRST_ID + $index;
                $customer = $recorded[$index % count($recorded)];
                $customer['addresses'] = array_map(static fn(array $address): array => [...$address, 'customer_id' => $id], Read::arrays($customer['addresses'] ?? null));

                return [...$customer, 'id' => $id, 'email' => self::email($id)];
            };
        }

        return $found;
    }

    /**
     * @param list<string>|null $ids only these
     *
     * @return list<callable(): array<array-key, mixed>>
     */
    private function foundOrders(string $store, ?array $ids): array
    {
        $recorded = $this->recordedOrders($store);
        [$shown, $children] = [$this->search($store . 'products', self::filter('visibility', '1', 'neq')), $this->search($store . 'products', self::filter('entity_id', '121,122', 'in'))];
        $found = [];
        foreach ($recorded as $order) {
            $found[Read::int($order['entity_id'] ?? null)] = static fn(): array => $order;
        }
        for ($index = 0; $index < $this->orders; ++$index) {
            $found[self::FIRST_ID + $index] = function () use ($recorded, $index, $shown, $children): array {
                $id = self::FIRST_ID + $index;
                $customer = self::FIRST_ID + $index % $this->customers;
                $order = self::numbered($this->copied($recorded[$index % count($recorded)], $shown, $children, $index % intdiv($this->products, count($shown))), $id, self::email($customer));
                if (isset($order['customer_id'])) { // a guest's order has none
                    $order['customer_id'] = $customer;
                }

                return [...$order, 'entity_id' => $id, 'increment_id' => "L{$id}", 'customer_email' => self::email($customer)];
            };
        }

        return array_values($ids === null ? $found : array_intersect_key($found, array_flip(array_map(intval(...), $ids))));
    }

    /**
     * The shipments of these orders: a copy has those of the order it follows.
     *
     * @param list<string> $ids
     *
     * @return list<callable(): array<array-key, mixed>>
     */
    private function shipments(string $store, array $ids): array
    {
        $orders = array_column($this->recordedOrders($store), 'entity_id');
        $recorded = $this->search($store . 'shipments', self::filter('order_id', '501,502', 'in'));
        $found = [];
        foreach (array_map(intval(...), $ids) as $id) {
            $follows = $id < self::FIRST_ID ? $id : $orders[($id - self::FIRST_ID) % count($orders)];
            foreach ($recorded as $shipment) {
                if (($shipment['order_id'] ?? null) !== $follows) {
                    continue;
                }
                $found[] = static fn(): array => $id < self::FIRST_ID ? $shipment : [...self::numbered($shipment, $id, ''), 'entity_id' => $id, 'increment_id' => "S{$id}"];
            }
        }

        return $found;
    }

    /**
     * An order or shipment with its lines numbered for it, and an email address where it has one.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private static function numbered(array $data, int $order, string $email): array
    {
        foreach ($data as $name => $value) {
            $data[$name] = match (true) {
                is_array($value) => self::numbered($value, $order, $email),
                in_array($name, ['item_id', 'parent_item_id', 'order_item_id'], true) && is_int($value) => $order * self::LINES_PER_ORDER + $value,
                $name === 'order_id' => $order,
                $name === 'email' && is_string($value) => $email,
                default => $value,
            };
        }

        return $data;
    }

    /**
     * What each of these SKUs has at the stock sources: a copy as much as the product it follows.
     *
     * @param list<string> $skus
     *
     * @return list<callable(): array<array-key, mixed>>
     */
    private function stock(string $store, array $skus): array
    {
        $recorded = $this->search($store . 'inventory/source-items', self::filter('sku', 'MAG-KETTLE-1,MAG-JACKET,MAG-JACKET-RED,MAG-JACKET-NAVY,MAG-APRON-1,MAG-PRINT-1,MAG-PICNIC-SET', 'in'));
        $found = [];
        foreach ($skus as $sku) {
            $follows = preg_replace('/' . self::ROUND . '\d+$/D', '', $sku);
            foreach ($recorded as $item) {
                if (($item['sku'] ?? null) === $follows) {
                    $found[] = static fn(): array => [...$item, 'sku' => $sku];
                }
            }
        }

        return $found;
    }

    /** @return list<array<array-key, mixed>> */
    private function recordedOrders(string $store): array
    {
        return $this->search($store . 'orders', self::filter('store_id', '1,2', 'in'));
    }

    /** @return array<string, string> a search as MagentoReader writes it */
    private static function filter(string $field, string $value, string $condition): array
    {
        $prefix = 'searchCriteria[filterGroups][0][filters][0]';

        return ["{$prefix}[field]" => $field, "{$prefix}[value]" => $value, "{$prefix}[conditionType]" => $condition];
    }

    /**
     * @param array<string, string> $query
     *
     * @return list<array<array-key, mixed>> what the recorded store finds
     */
    private function search(string $url, array $query): array
    {
        $response = $this->recorded->respond('GET', $url . '?' . http_build_query([...$query, 'searchCriteria[currentPage]' => '1'], '', '&', PHP_QUERY_RFC3986), '');
        $items = Read::arrays(Read::array(json_decode($response->body, true, 512, JSON_THROW_ON_ERROR))['items'] ?? null);
        if ($items === []) {
            throw new RuntimeException("The recorded store finds nothing: {$url}");
        }

        return $items;
    }

    private static function email(int $customer): string
    {
        return "customer-{$customer}@example.com";
    }
}
