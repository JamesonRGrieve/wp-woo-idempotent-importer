<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\BigCommerce;

use IdempotentImporter\Source\Identity;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\Page;
use IdempotentImporter\Source\Rest\RestClient;
use IdempotentImporter\Source\SourceError;

/**
 * BigCommerce's GraphQL Admin API (`/stores/<hash>/graphql`, the same token): the default storefront's languages, the
 * words of categories, products and option values in each, and returns. Its ids are paths
 * (`bc/store/<resource>/<id>`); the last part is the id the REST API gives.
 */
final class AdminApi
{
    public const PATH = '/graphql';
    /** The most a list of translations gives. */
    public const PAGE_SIZE = 50;
    public const CATEGORIES = 'CATEGORIES';
    public const PRODUCTS = 'PRODUCTS';
    public const OPTION_VALUES = 'PRODUCT_OPTION_VALUES';

    private const RESOURCES = [self::CATEGORIES => 'category', self::PRODUCTS => 'product', self::OPTION_VALUES => 'productOptionValue'];
    private const ID_PREFIX = 'bc/store/';
    /** The storefront every store starts with. */
    private const CHANNEL = self::ID_PREFIX . 'channel/1';
    private const ACTIVE = 'ACTIVE';

    /** @var array{default: string, others: list<string>}|null */
    private ?array $languages = null;

    /** @param RestClient $client the store's */
    public function __construct(private readonly RestClient $client) {}

    /** @return array{default: string, others: list<string>} the storefront's own language and the other active ones; '' and none when it lists none */
    public function languages(): array
    {
        if ($this->languages === null) {
            $languages = ['default' => '', 'others' => []];
            foreach ($this->all(AdminOperations::LOCALES, 'locales', ['channelId' => self::CHANNEL]) as $locale) {
                if ($locale->bool('isDefault')) {
                    $languages['default'] = $locale->string('code');
                } elseif ($locale->string('status') === self::ACTIVE) {
                    $languages['others'][] = $locale->string('code');
                }
            }
            $this->languages = $languages;
        }

        return $this->languages;
    }

    /**
     * What is translated of some resources; one with nothing translated is left out.
     *
     * @param self::CATEGORIES|self::PRODUCTS|self::OPTION_VALUES $type
     * @param list<int> $ids
     *
     * @return array<int, array<string, string>> id → field name → its words in that language
     */
    public function translations(string $type, array $ids, string $language): array
    {
        $prefix = self::ID_PREFIX . self::RESOURCES[$type] . '/';
        $translations = [];
        foreach (array_chunk($ids, self::PAGE_SIZE) as $chunk) {
            $filters = [
                'resourceType' => $type,
                'channelId' => self::CHANNEL,
                'localeId' => self::ID_PREFIX . 'locale/' . $language,
                'resourceIds' => array_map(static fn(int $id): string => $prefix . $id, $chunk),
            ];
            foreach ($this->all(AdminOperations::TRANSLATIONS, 'translations', $filters) as $resource) {
                foreach ($resource->list('fields') as $field) {
                    $words = $field->optionalString('translation');
                    if ($words !== null) {
                        $translations[self::number($resource->string('resourceId'))][$field->string('fieldName')] = $words;
                    }
                }
            }
        }

        return $translations;
    }

    /** A page of returns, oldest first, with their order's id as `order_id` and each item's order line as `line_id`. */
    public function returns(?string $cursor): Page
    {
        $page = $this->page(AdminOperations::RETURNS, 'returns', [], $cursor);

        return new Page(array_map(static function (Node $return): Node {
            $id = $return->string('id');
            $gid = Identity::of(BigCommerceAdapter::ID, 'Return', substr($id, (int) strrpos("/{$id}", '/')));

            return new Node([
                ...$return->raw(),
                'id' => $gid,
                'order_id' => self::number($return->string('orderId')),
                'items' => array_map(static fn(Node $item): array => [...$item->raw(), 'line_id' => self::number($item->string('orderLineItemId'))], $return->list('items')),
            ], $gid);
        }, $page->nodes), $page->hasNextPage, $page->endCursor);
    }

    /**
     * @param array<string, mixed> $variables
     *
     * @return list<Node>
     */
    private function all(string $operation, string $field, array $variables): array
    {
        $nodes = [];
        $cursor = null;
        do {
            $page = $this->page($operation, $field, $variables, $cursor);
            $nodes = [...$nodes, ...$page->nodes];
            $cursor = $page->endCursor;
        } while ($page->hasNextPage);

        return $nodes;
    }

    /** @param array<string, mixed> $variables */
    private function page(string $operation, string $field, array $variables, ?string $cursor): Page
    {
        $variables = [...$variables, 'first' => self::PAGE_SIZE, ...($cursor === null || $cursor === '' ? [] : ['after' => $cursor])];
        $answer = $this->client->query(self::PATH, ['operationName' => $operation, 'query' => AdminOperations::document($operation), 'variables' => $variables])
            ?? throw new SourceError('BigCommerce has no GraphQL Admin API for this store.');
        $errors = is_array($answer->raw()['errors'] ?? null) ? $answer->list('errors') : [];
        if ($errors !== []) {
            throw new SourceError("BigCommerce refused {$operation}: " . implode('; ', array_map(static fn(Node $error): string => $error->optionalString('message') ?? 'error', $errors)));
        }
        $list = $answer->requiredChild('data')->requiredChild('store')->requiredChild($field);
        $info = $list->requiredChild('pageInfo');
        $next = $info->optionalString('endCursor');
        $more = $info->bool('hasNextPage') && $next !== null;

        return new Page(array_map(static fn(Node $edge): Node => $edge->requiredChild('node'), $list->list('edges')), $more, $more ? $next : null);
    }

    private static function number(string $id): int
    {
        return preg_match('/(?:^|\/)(\d+)$/', $id, $match) === 1 ? (int) $match[1] : throw new SourceError("Not a BigCommerce id: {$id}");
    }
}
