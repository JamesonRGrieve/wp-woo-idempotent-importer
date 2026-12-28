<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\BigCommerce;

use IdempotentImporter\Source\Rest\RequestAuthorizer;
use IdempotentImporter\Source\SourceError;

/**
 * BigCommerce requests as a store-level API account: its access token in `X-Auth-Token`. The token is
 * static (it lives until the account is deleted), so there is nothing to renew. B2B Edition's API is one host for every
 * store, so it is told the store too.
 */
final readonly class BigCommerceAuthorizer implements RequestAuthorizer
{
    public const TOKEN_HEADER = 'X-Auth-Token';

    public const STORE_HEADER = 'X-Store-Hash';

    public function __construct(#[\SensitiveParameter] private string $accessToken, private ?string $storeHash = null)
    {
        if ($accessToken === '') {
            throw new SourceError('BigCommerce is not configured: enter the API account access token.');
        }
    }

    #[\Override]
    public function headers(): array
    {
        return [self::TOKEN_HEADER => $this->accessToken, ...($this->storeHash === null ? [] : [self::STORE_HEADER => $this->storeHash])];
    }

    #[\Override]
    public function renew(): bool
    {
        return false;
    }
}
