<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\BigCommerce;

/**
 * The GraphQL operations the adapter sends to BigCommerce's Admin API, by operation name: what its REST API doesn't
 * have. Each is validated against the reference (tests/schemas/bigcommerce-admin.graphql), and every fixture is
 * executed back through its operation (tools/validate-bigcommerce.php). All are read-only.
 */
final class AdminOperations
{
    public const LOCALES = 'Locales';
    public const TRANSLATIONS = 'Translations';
    public const RETURNS = 'Returns';

    private const PAGE_INFO = 'pageInfo { hasNextPage endCursor }';

    /** @return array<string, string> operation name → document */
    public static function all(): array
    {
        return [
            self::LOCALES => 'query Locales($channelId: ID!, $first: Int!, $after: String) {
  store {
    locales(input: { channelId: $channelId }, first: $first, after: $after) {
      ' . self::PAGE_INFO . '
      edges { node { code status isDefault } }
    }
  }
}',
            self::TRANSLATIONS => 'query Translations($resourceType: TranslationResourceType!, $channelId: ID!, $localeId: ID!, $resourceIds: [ID!]!, $first: Int!, $after: String) {
  store {
    translations(filters: { resourceType: $resourceType, channelId: $channelId, localeId: $localeId, resourceIds: $resourceIds }, first: $first, after: $after) {
      ' . self::PAGE_INFO . '
      edges { node { resourceId fields { fieldName translation } } }
    }
  }
}',
            self::RETURNS => 'query Returns($first: Int!, $after: String) {
  store {
    returns(sort: DATE_SUBMITTED_ASC, first: $first, after: $after) {
      ' . self::PAGE_INFO . '
      edges { node {
        id rma orderId status dateSubmitted note
        items { orderLineItemId quantity status reasonSnapshot { name { forMerchant } } resolution { outcome merchantName } }
      } }
    }
  }
}',
        ];
    }

    public static function document(string $operation): string
    {
        return self::all()[$operation] ?? throw new \LogicException("No BigCommerce operation {$operation}.");
    }
}
