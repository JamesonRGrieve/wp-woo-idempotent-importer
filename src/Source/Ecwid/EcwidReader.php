<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Ecwid;

use DateTimeImmutable;
use IdempotentImporter\Http\HttpTransport;
use IdempotentImporter\Http\RateLimit;
use IdempotentImporter\Http\Sleeper;
use IdempotentImporter\Mapping\TranslationContract;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Ecwid\Mapping\PlanMapper;
use IdempotentImporter\Source\Ecwid\Mapping\TranslationMapper;
use IdempotentImporter\Source\Identity;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\Page;
use IdempotentImporter\Source\Rest\RestClient;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Source\SourceReader;

/**
 * Reads a store from Ecwid's REST API v3 (docs.ecwid.com/api-reference/rest-api): `<host>/api/v3/<store id>/
 * <resource>`, every list a `{total, count, offset, limit, items}` page read by `offset` and `limit` (at most
 * 100). Every node carries its identity as `id` (`gid://ecwid/<Type>/<id>`). Products arrive with their
 * variations (`combinations`) and images, and carry the store's weight unit; orders arrive with their items,
 * refunds and shipments, and carry the store's currency; redirects carry the store's URL. Products,
 * customers, discount coupons, orders and reviews are incremental (`updatedFrom`, a UNIX timestamp, so no
 * zone margin is needed); categories, redirects and promotions (automatic discounts, read after the coupons, as
 * discounts too) are read in full. Ecwid also lists deleted ids
 * (`/<entity>/deleted`), which isn't read: full runs already retire whatever Ecwid no longer has.
 */
final class EcwidReader implements SourceReader
{
    public const API_HOST = 'https://app.ecwid.com';
    public const API_PATH = '/api/v3/';
    /** Lists take at most (and by default) 100 per page. */
    public const PAGE_SIZE = 100;
    public const SINCE_FILTER = 'updatedFrom';
    /** The identity type of a promotion (a coupon's is DiscountCoupon). */
    public const PROMOTION = 'Promotion';
    /**
     * Ecwid accepts up to 600 requests per minute per token; past that every request is refused with a 429
     * and a `Retry-After` cool-down (docs.ecwid.com/api-reference/rest-api/rest-api-overview). Requests are
     * paced under it (one every 0.1 seconds) and a 429 waits out its `Retry-After`. The page names no
     * rate-limit headers, so pacing is by rate alone. A token Ecwid keeps rejecting gets blocked for longer,
     * which is why a rejected token stops the run at once (CredentialsRejected).
     */
    public const REQUESTS_PER_MINUTE = 600;
    public const SECONDS_PER_MINUTE = 60;

    private const STORE_ID_PATTERN = '/^\d+$/';
    private const FIRST_OFFSET = 0;
    private const INCREMENTAL = [Kind::Product, Kind::Customer, Kind::Discount, Kind::Order, Kind::Review];
    /** Kinds read singly at `<resource path>/<id>` (reviews are found by the reviews search). */
    private const SINGLY_READABLE = [Kind::Collection, Kind::Product, Kind::Customer, Kind::Order];
    /**
     * Every list the reader pages: kind → [resource path, identity type, query sent with every request].
     * Products ask for clean URLs (no `#!` hashbang), so their URLs are storefront paths; disabled categories
     * are asked for too.
     */
    private const LISTS = [
        'collection' => ['/categories', 'Category', ['hidden_categories' => true]],
        'product' => ['/products', 'Product', ['cleanUrls' => true]],
        'customer' => ['/customers', 'Customer', []],
        'discount' => ['/discount_coupons', 'DiscountCoupon', []],
        'order' => ['/orders', 'Order', []],
        'url_redirect' => ['/instant-site/redirects', 'Redirect', []],
        'review' => ['/reviews', 'Review', []],
    ];
    /** The query a single read sends: a product asks for its clean URL, as the list does. */
    private const SINGLE_QUERY = ['product' => ['cleanUrls' => true]];
    private const REVIEW_FILTER = 'reviewId';

    /** Promotions are discounts too: their pages follow the coupons', with this before the offset in the cursor. */
    private const PROMOTIONS_CURSOR = 'promotions:';

    private ?Node $profile = null;

    public function __construct(private readonly RestClient $client) {}

    public static function connect(string $apiHost, string $storeId, #[\SensitiveParameter] string $secretToken, HttpTransport $transport, Sleeper $sleeper): self
    {
        if (preg_match(self::STORE_ID_PATTERN, $storeId) !== 1) {
            throw new SourceError('Ecwid is not configured: enter the store ID (a number).');
        }
        $authorizer = new EcwidAuthorizer($secretToken);
        $rateLimit = new RateLimit(requestsPerSecond: RateLimit::perPeriod(self::REQUESTS_PER_MINUTE, self::SECONDS_PER_MINUTE));

        return new self(new RestClient('Ecwid', rtrim($apiHost, '/') . self::API_PATH . $storeId, $authorizer, $transport, $sleeper, $rateLimit));
    }

    #[\Override]
    public function shop(): Node
    {
        $profile = $this->profile();

        return self::identified('Shop', $profile->requiredChild('generalInfo')->int('storeId'), $profile->raw());
    }

    #[\Override]
    public function page(Kind $kind, ?string $cursor, ?DateTimeImmutable $since, string $filter): Page
    {
        if ($kind === Kind::Discount && str_starts_with($cursor ?? '', self::PROMOTIONS_CURSOR)) {
            return $this->promotions(self::offset(substr((string) $cursor, strlen(self::PROMOTIONS_CURSOR))));
        }
        if ($kind === Kind::SellingPlan) {
            return $this->plans(self::offset($cursor));
        }
        if ($kind === Kind::CollectionTranslation || $kind === Kind::ProductTranslation) {
            return $this->translations($kind === Kind::ProductTranslation ? Kind::Product : Kind::Collection, self::offset($cursor));
        }
        if ($kind === Kind::Subscription) {
            return $this->subscriptions(self::offset($cursor));
        }
        [$path, $type, $query] = self::LISTS[$kind->value] ?? throw new SourceError("Ecwid has no {$kind->value}.");
        if ($since !== null && $this->isIncremental($kind)) {
            $query[self::SINCE_FILTER] = $since->getTimestamp();
        }
        [$items, $next] = $this->listed($path, $query, self::offset($cursor));
        if ($next === null && $kind === Kind::Discount) {
            $next = self::PROMOTIONS_CURSOR . self::FIRST_OFFSET;
        }

        return new Page(array_map(fn(Node $item): Node => $this->assemble($kind, $type, $item), $items), $next !== null, $next);
    }

    /** One page of products, as each way the ones sold by subscription recur. */
    private function plans(int $offset): Page
    {
        [$path, , $query] = self::LISTS[Kind::Product->value];
        [$products, $next] = $this->listed($path, $query, $offset);
        $nodes = [];
        foreach ($products as $product) {
            foreach (PlanMapper::charges($product) as $charge) {
                $gid = PlanMapper::gid($product->int('id'), $charge->string('recurringInterval'), $charge->optionalInt('recurringIntervalCount') ?? 1);
                $nodes[] = new Node(['id' => $gid, 'product' => $product->raw(), 'charge' => $charge->raw()], $gid);
            }
        }

        return new Page($nodes, $next !== null, $next);
    }

    /** One page of categories or products, once for each other language of the store they are named in. */
    private function translations(Kind $translated, int $offset): Page
    {
        $languages = $this->profile()->child('languages');
        $own = $languages?->optionalString('defaultLanguage');
        $enabled = $languages?->raw()['enabledLanguages'] ?? null;
        if ($own === null || !is_array($enabled) || count($enabled) < 2) {
            return new Page([], false, null);
        }
        [$path, $type, $query] = self::LISTS[$translated->value] ?? throw new SourceError("Ecwid has no {$translated->value}.");
        [$items, $next] = $this->listed($path, $query, $offset);
        $nodes = [];
        foreach ($items as $item) {
            $original = $this->assemble($translated, $type, $item);
            foreach (TranslationMapper::languages($original, array_values(array_filter($enabled, is_string(...))), $own) as $language) {
                $gid = TranslationContract::gid($original->id(), $language);
                $nodes[] = new Node(['id' => $gid, 'item' => $original->raw(), 'language' => $language, 'from' => $own], $gid);
            }
        }

        return new Page($nodes, $next !== null, $next);
    }

    /** One page of subscriptions, with the currency the store charges in. */
    private function subscriptions(int $offset): Page
    {
        [$items, $next] = $this->listed('/subscriptions', [], $offset);
        $currency = $this->profile()->requiredChild('formatsAndUnits')->string('currency');

        return new Page(array_map(static fn(Node $item): Node => self::identified('Subscription', $item->int('subscriptionId'), [...$item->raw(), 'currency' => $currency]), $items), $next !== null, $next);
    }

    private function promotions(int $offset): Page
    {
        [$items, $next] = $this->listed('/promotions', [], $offset);
        $nodes = array_map(fn(Node $item): Node => $this->assemble(Kind::Discount, self::PROMOTION, $item), $items);

        return new Page($nodes, $next !== null, $next === null ? null : self::PROMOTIONS_CURSOR . $next);
    }

    /**
     * One page of a list, and the offset of the next one (null on the last).
     *
     * @param array<string, scalar> $query
     *
     * @return array{0: list<Node>, 1: ?string}
     */
    private function listed(string $path, array $query, int $offset): array
    {
        $response = $this->required($path, [...$query, 'offset' => $offset, 'limit' => self::PAGE_SIZE]);
        $items = $response->list('items');
        $next = $offset + count($items);

        return [$items, $items !== [] && $next < $response->int('total') ? (string) $next : null];
    }

    #[\Override]
    public function node(Kind $kind, string $gid): ?Node
    {
        $id = substr($gid, strrpos($gid, '/') + 1);
        if ($kind === Kind::Review) {
            return $this->review($id);
        }
        [$path, $type] = self::LISTS[$kind->value] ?? throw new SourceError("Ecwid has no {$kind->value}.");
        if (!in_array($kind, self::SINGLY_READABLE, true)) {
            throw new SourceError("Ecwid can't read a single {$kind->value}.");
        }
        if ($kind !== Kind::Order && preg_match(self::STORE_ID_PATTERN, $id) !== 1) {
            throw new SourceError("Not an Ecwid identity: {$gid}");
        }
        $item = $this->client->get($path . '/' . rawurlencode($id), self::SINGLE_QUERY[$kind->value] ?? []);

        return $item === null ? null : $this->assemble($kind, $type, $item);
    }

    #[\Override]
    public function isIncremental(Kind $kind): bool
    {
        return in_array($kind, self::INCREMENTAL, true);
    }

    /** A review, found by the reviews search (Ecwid documents no single-review read). */
    private function review(string $id): ?Node
    {
        foreach ($this->required('/reviews', [self::REVIEW_FILTER => $id])->list('items') as $review) {
            if (self::sourceId($review) === $id) {
                return self::identified('Review', $id, $review->raw());
            }
        }

        return null;
    }

    /** An item with its identity and what its mapper needs from the store profile. */
    private function assemble(Kind $kind, string $type, Node $item): Node
    {
        $raw = $item->raw();
        $formats = fn(): Node => $this->profile()->requiredChild('formatsAndUnits');
        $raw = match ($kind) {
            Kind::Product => [...$raw, 'weight_unit' => $formats()->optionalString('weightUnit')],
            Kind::Order => [...$raw, 'currency' => $formats()->string('currency')],
            Kind::UrlRedirect => [...$raw, 'store_url' => $this->profile()->requiredChild('generalInfo')->optionalString('storeUrl')],
            default => $raw,
        };

        return self::identified($type, self::sourceId($item), $raw);
    }

    private function profile(): Node
    {
        return $this->profile ??= $this->required('/profile');
    }

    /** @param array<string, scalar> $query */
    private function required(string $path, array $query = []): Node
    {
        return $this->client->get($path, $query) ?? throw new SourceError("Ecwid has no {$path} for this store.");
    }

    private static function offset(?string $cursor): int
    {
        return $cursor === null || $cursor === '' ? self::FIRST_OFFSET : max(self::FIRST_OFFSET, (int) $cursor);
    }

    /** An item's Ecwid id: a number for most objects, a string for an order (with its prefix) or a redirect. */
    private static function sourceId(Node $item): string
    {
        $id = $item->raw()['id'] ?? null;
        if (is_int($id) || (is_string($id) && $id !== '')) {
            return (string) $id;
        }

        throw new SourceError('An Ecwid object has no id.');
    }

    /** @param array<array-key, mixed> $raw */
    private static function identified(string $type, int|string $id, array $raw): Node
    {
        $gid = Identity::of(EcwidAdapter::ID, $type, $id);

        return new Node([...$raw, 'id' => $gid], $gid);
    }
}
