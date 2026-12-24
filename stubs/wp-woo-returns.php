<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// PHPStan stub of the wp-woo-returns companion's public API (its README → PHP API), so the importer is analysed
// against the contract without the plugin installed. Keep it in step with the companion.

declare(strict_types=1);

namespace WooReturns {
    enum Resolution: string
    {
        case None = 'none';
        case Refund = 'refund';
        case Exchange = 'exchange';
        case StoreCredit = 'store_credit';
    }

    enum ReturnStatus: string
    {
        case Requested = 'requested';
        case Approved = 'approved';
        case Rejected = 'rejected';
        case Received = 'received';
        case Completed = 'completed';
        case Cancelled = 'cancelled';
    }

    final readonly class ReturnItem
    {
        public function __construct(
            public ?int $orderItemId,
            public int $quantity,
            public bool $restock = true,
            public ?int $productId = null,
            public string $name = '',
            public ?string $amount = null,
        ) {}
    }

    final readonly class ReturnRequest
    {
        /** @var list<ReturnItem> */
        public array $items;
        /** @var list<int> */
        public array $refundIds;

        /**
         * @param list<ReturnItem> $items
         * @param list<int> $refundIds
         */
        public function __construct(
            public ?int $orderId,
            array $items,
            public ReturnStatus $status = ReturnStatus::Requested,
            public string $reason = '',
            public string $note = '',
            public Resolution $resolution = Resolution::None,
            array $refundIds = [],
            public ?int $exchangeOrderId = null,
            public ?string $externalId = null,
            public ?\DateTimeImmutable $requestedAt = null,
            public ?int $customerId = null,
            public ?string $refundTotal = null,
            public ?string $currency = null,
        ) {
            $this->items = $items;
            $this->refundIds = $refundIds;
        }
    }
}

namespace WooReturns\Wp {
    use WooReturns\ReturnRequest;

    final class Returns
    {
        public static function get(int $id): ?ReturnRequest
        {
            return null;
        }

        public static function find(string $externalId): ?int
        {
            return null;
        }

        /** @return array<int, ReturnRequest> by return ID; none for an id below 1 */
        public static function forOrder(int $orderId): array
        {
            return [];
        }

        /** @throws \InvalidArgumentException */
        public static function save(ReturnRequest $return, ?int $id = null): int
        {
            return 0;
        }

        /** @throws \InvalidArgumentException */
        public static function upsert(string $externalId, ReturnRequest $return): int
        {
            return 0;
        }
    }
}
