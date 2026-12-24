<?php

// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The parts of wp-woo-polylang's PHP API the importer calls, for static analysis only.

declare(strict_types=1);

namespace WooPolylang {
    final class Languages
    {
        public function match(string $code): ?string {}
    }
}

namespace WooPolylang\Wp {
    final class Translations
    {
        public static function languages(): \WooPolylang\Languages {}

        /** @return array<string, int> */
        public static function of(int $postId): array {}

        /** @return array<string, int> */
        public static function ofTerm(int $termId): array {}

        /** @param array<string, int> $posts */
        public static function link(array $posts): bool {}

        /** @param array<string, int> $terms */
        public static function linkTerms(array $terms): bool {}
    }

    final class Sync
    {
        public static function fromProduct(int $id): bool {}

        /** @return array<string, mixed> */
        public static function values(\WC_Product $product): array {}
    }
}
