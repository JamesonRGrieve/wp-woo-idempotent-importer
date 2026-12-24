<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// PHPStan stub of the wp-woo-quotes companion's public API (its README → Importers), so the importer is analysed
// against the contract without the plugin installed. Keep it in step with the companion.

declare(strict_types=1);

namespace Quotes {
    enum Kind: string
    {
        case Product = 'product';
        case Text = 'text';
        case Shipping = 'shipping';
    }

    enum Status: string
    {
        case Draft = 'draft';
        case Sent = 'sent';
        case Accepted = 'accepted';
        case Declined = 'declined';
        case Expired = 'expired';
    }

    final readonly class Line
    {
        /** @param array<int, float> $taxes */
        public function __construct(
            public Kind $kind,
            public int $product,
            public string $name,
            public float $quantity,
            public float $price,
            public float $total,
            public bool $taxable = true,
            public string $class = '',
            public array $taxes = [],
        ) {}
    }

    final readonly class Quote
    {
        /**
         * @param array<string, string> $address
         * @param list<Line> $lines
         */
        public function __construct(
            public int $id,
            public string $number,
            public int $version,
            public Status $stored,
            public int $customer,
            public array $address,
            public string $currency,
            public int $issued,
            public int $expires,
            public string $note,
            public string $origin,
            public string $secret,
            public int $order,
            public array $lines,
        ) {}
    }
}

namespace Quotes\Wp {
    use Quotes\Quote;

    final class Quotes
    {
        /** @throws \InvalidArgumentException without an origin */
        public static function copy(Quote $quote): int {}

        /** @phpstan-impure */
        public static function find(int $id): ?Quote {}
    }

    final readonly class Totals
    {
        /** @param array<int, float> $taxes */
        private function __construct(public float $net, public array $taxes, public float $tax, public float $total) {}

        public static function of(Quote $quote): self {}
    }
}
