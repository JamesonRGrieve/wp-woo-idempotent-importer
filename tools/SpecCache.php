<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tools;

use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Every source's published API documents (the catalog the REST fixtures are validated against), cached
 * locally by `composer specs`. URLs are pinned: a versioned document, a repository commit, or (for an
 * unversioned URL) the document's SHA-256.
 */
final class SpecCache
{
    public const FETCH_TIMEOUT_SECONDS = 120;

    private const BIGCOMMERCE_BASE = 'https://docs.bigcommerce.com/openapi/';
    /**
     * The BigCommerce documents the adapter reads: name → [path under BIGCOMMERCE_BASE, SHA-256]. BigCommerce
     * publishes one OpenAPI 3 YAML document per API area and version at an unversioned URL, so each is pinned to
     * the bytes fetched on 2026-12-22 (wishlists: 2026-12-24; inventory, price lists and B2B Edition: 2026-12-25). (Their earlier JSON documents, at `<name>.json`, were withdrawn; every
     * operation they held is in these, checked path by path.) Their paths are relative to a server of
     * `…/stores/{store_hash}/v2|v3` (B2B Edition's: `…/api/v3/io`), so that prefix is stripped from request paths.
     */
    private const BIGCOMMERCE_DOCUMENTS = [
        'admin-management-store-information-v2' => ['management/store-information.v2.yaml', 'f53eaa6107288f25b109ae308640de3d32e9cc7b4ac674ca6b11269e3b22e411'],
        'admin-catalog-category-trees' => ['catalog-category-trees/category-trees.v3.yaml', '0aa993e504dd90ab871d2b307e427e7f61c461654964ea52fac8899fc1759538'],
        'admin-catalog-products' => ['catalog-products/products.v3.yaml', 'b5471243e5050ae71b8d41944d6f49734f2e39db4bbaa12c0a2c9f9029290086'],
        'admin-catalog-product-variants' => ['catalog-product-variants/product-variants.v3.yaml', '3a806f4fb390dccd74ce02f4db1adfd0eeafbf1fd50137bb5c54190a201d4d7a'],
        'admin-catalog-brands' => ['catalog-brands/brands.v3.yaml', '55336d2313b2ac1b863b853ef2e2e2b0f449acb17edabcb285d2b64ff89de1f4'],
        'admin-management-customers-v3' => ['management/customers.v3.yaml', 'a4a3e79b3b94ab08e5803c27dd8252b8f04d2cb52e90618dac8b94ab37a90ce7'],
        'admin-management-customers-v2' => ['management/customers.v2.yaml', 'be9d6eae8db4c5dbae00179795bf28d087f962c1bd9a71177578d99d9971e13d'],
        'admin-management-wishlists' => ['management/wishlists.v3.yaml', '4830dda82b122ed05ac5464a3c2b7f86a02d40d94d80096eb70efcbdcb8faedb'],
        'admin-management-inventory' => ['management/inventory.v3.yaml', '1065e733335a9d996888d62aa42d5ffa8040080a733c66b552aee2dd409459ce'],
        'admin-management-price-lists' => ['management/price-lists.v3.yaml', '68be75e5d27d7a4f667a6da2063460622dcebda0104bf6c4e3ed8b1b6aa9c642'],
        'b2b-management-company' => ['b2b-management/company.yaml', 'c9807a00f63366f5e93f68892c7740d1ea33847fa58b15f31217c76488e22e10'],
        'b2b-management-address' => ['b2b-management/address.yaml', '162d15001ad6404d4621f1b53f91892a94a8fe2c14e1c719d606a13238afa56c'],
        'b2b-management-user' => ['b2b-management/user.yaml', '9678db30593c46f77bfefe2a744d23365b654dae456e1a3c23185027e86ee21c'],
        'admin-content-marketing' => ['content/marketing.v2.yaml', '6065eecf69c4ccb77b2f318b5ddf05d1eaf05bc856045375032914b02a934a02'],
        'admin-management-promotions' => ['management/promotions.v3.yaml', 'da17aae6ba0c092d38513840ffb64acabca2c97d54cdd0e487e1e3228f56143c'],
        'admin-management-orders' => ['management/orders.v2.yaml', '0a2421b896a0e6e1b6c70f71204a26bf77fdf89d1862ce8ae46b632ca11c27b1'],
        'admin-management-order-operations' => ['management/orders.v3.yaml', '087f813dcb0b431f6996f37a0922121a983944937d37e3d64d59e1a933271aab'],
        'admin-content-pages' => ['content/pages.v3.yaml', '08cc6d5dd01a915ce91c96dc7d2ccdaed73570aee99b5d8844e22c1aa9aff5d9'],
        'admin-content-store-content' => ['content/store-content.v2.yaml', 'bdeff30aa6c28f256a23d5fe9bc3a9203fd76dc6c5df5532f153943423cede3a'],
        'admin-management-redirects' => ['content/redirects.v3.yaml', '23663c28c50ccb3ea0f63b2444e3560104c3ce44350ab55c4365277f438b02f8'],
    ];

    /**
     * The HubSpot CRM API documents the adapter reads (HubSpot/HubSpot-public-api-spec-collection, one OpenAPI 3
     * document per API, at the commit of 2026-10-21): name → path in the repository. Their paths carry the whole
     * `/crm/v3/…` path and their server is the bare API host, so no prefix is stripped.
     */
    private const HUBSPOT_COMMIT = 'dd4246cd4b82fefd93b374547fec352f443fc4ae';
    private const HUBSPOT_DOCUMENTS = [
        'contacts' => 'PublicApiSpecs/CRM/Contacts/Rollouts/424/v3/contacts.json',
        'companies' => 'PublicApiSpecs/CRM/Companies/Rollouts/424/v3/companies.json',
        'notes' => 'PublicApiSpecs/CRM/Notes/Rollouts/424/v3/notes.json',
        'calls' => 'PublicApiSpecs/CRM/Calls/Rollouts/424/v3/calls.json',
        'emails' => 'PublicApiSpecs/CRM/Emails/Rollouts/424/v3/emails.json',
        'meetings' => 'PublicApiSpecs/CRM/Meetings/Rollouts/424/v3/meetings.json',
        'products' => 'PublicApiSpecs/CRM/Products/Rollouts/424/v3/products.json',
        'line-items' => 'PublicApiSpecs/CRM/Line Items/Rollouts/424/v3/lineItems.json',
        'orders' => 'PublicApiSpecs/CRM/Orders/Rollouts/424/v3/orders.json',
        'lists' => 'PublicApiSpecs/CRM/Lists/Rollouts/144891/v3/lists.json',
        'properties' => 'PublicApiSpecs/CRM/Properties/Rollouts/145899/v3/properties.json',
        'deals' => 'PublicApiSpecs/CRM/Deals/Rollouts/424/v3/deals.json',
        'tasks' => 'PublicApiSpecs/CRM/Tasks/Rollouts/424/v3/tasks.json',
        'pipelines' => 'PublicApiSpecs/CRM/Pipelines/Rollouts/145896/v3/pipelines.json',
        'owners' => 'PublicApiSpecs/CRM/Crm Owners/Rollouts/146888/v3/crmOwners.json',
    ];

    /** @return list<SpecDocument> */
    public static function catalog(): array
    {
        return [
            new SpecDocument('etsy', 'open-api-v3', 'https://www.etsy.com/openapi/generated/oas/3.0.0.json', '', true),
            // Square API 2026-09-16 (square/connect-api-specification, "Release 2026-09-16").
            new SpecDocument(
                'square_online',
                'connect-api-2026-09-16',
                'https://raw.githubusercontent.com/square/connect-api-specification/79ccc3f89e1527f7b943cc2f6628b6098572583e/api.json',
                '',
                false,
            ),
            // The same document for the Square account gift cards and store credit are written to (any source).
            new SpecDocument(
                'square_stored_value',
                'connect-api-2026-09-16',
                'https://raw.githubusercontent.com/square/connect-api-specification/79ccc3f89e1527f7b943cc2f6628b6098572583e/api.json',
                '',
                false,
            ),
            ...self::bigCommerce(),
            // Squarespace's Commerce APIs (OpenAPI 3.1.1, linked from the docs' schemas page), published at an
            // unversioned URL, so pinned to the bytes fetched on 2026-10-16 (last modified 2026-10-12). Its
            // paths carry their /1.0, /v1 or /v2 prefix and its server is the bare API host.
            new SpecDocument(
                'squarespace',
                'commerce-apis',
                'https://developers.squarespace.com/commerce-apis/latest/schema-processor-version-version-latest.json',
                '',
                false,
                SpecDocument::FORMAT_JSON,
                '5dd4b1b7cd387d7db65f2f25418dac62c822ded5d90f4d41bba152fa305db368',
            ),
            // Wix publishes no OpenAPI document: the response shapes the adapter reads, transcribed from Wix's
            // official REST reference (each schema cites its page). Its paths are full (the server is the bare
            // www.wixapis.com host).
            SpecDocument::committed('wix', 'rest-reference', 'tests/schemas/wix.json', '', false),
            // Adobe Commerce / Magento Open Source 2.4.9 admin REST schema, "All inclusive" (Swagger 2.0,
            // AdobeDocs/commerce-webapi at the commit of 2026-06-02). Its basePath is /rest/default; a store
            // answers under /rest/<store view code>, so any store code is stripped.
            new SpecDocument(
                'magento',
                'admin-schema-2.4.9',
                'https://raw.githubusercontent.com/AdobeDocs/commerce-webapi/ed5aedf78cb2dd1a28a39f3d03f7e5aabab65fb4/src/openapi/admin-schema-2.4.9.yaml',
                '/rest/[^/]+',
                false,
                SpecDocument::FORMAT_YAML,
            ),
            // Lightspeed eCom publishes no OpenAPI document: the responses the adapter reads, transcribed from the
            // official endpoint reference (developers.lightspeedhq.com/ecom/endpoints/, each schema cites its page).
            // Requests go to <cluster>/<language>/…, so the two-letter shop language is stripped.
            SpecDocument::committed('lightspeed', 'endpoint-reference', 'tests/schemas/lightspeed.json', '/[a-z]{2}', false),
            // Ecwid publishes no OpenAPI document: the responses the adapter reads, transcribed from the official
            // REST API reference (docs.ecwid.com/api-reference/rest-api/, each schema cites its page). Requests go
            // to /api/v3/<store id>/…, so that prefix is stripped.
            SpecDocument::committed('ecwid', 'rest-api-reference', 'tests/schemas/ecwid.json', '/api/v3/\d+', false),
            // Webflow Data API v2 (OpenAPI 3.1, webflow/openapi-spec at the commit of 2026-09-02). Its server is
            // https://api.webflow.com/v2, so the /v2 prefix is stripped.
            new SpecDocument(
                'webflow',
                'data-api-v2',
                'https://raw.githubusercontent.com/webflow/openapi-spec/f6db607359a412dd6aa6cd304674731d7f2dbe10/openapi/v2.yml',
                '/v2',
                false,
                SpecDocument::FORMAT_YAML,
            ),
            ...self::hubSpot(),
            // Salesforce publishes no OpenAPI document for its REST resources: the responses the adapter reads,
            // transcribed from the REST API Developer Guide and the Object Reference (API version 62.0; each schema
            // cites its page). Requests go to <instance>/services/data/v62.0/…, so that prefix is stripped.
            SpecDocument::committed('salesforce', 'rest-api-reference', 'tests/schemas/salesforce.json', '/services/data/v[0-9.]+', false),
            // Pipedrive's API v1 and v2 (OpenAPI 3.0.1, linked from developers.pipedrive.com/docs/api/v1), published at
            // unversioned URLs, so pinned to the bytes fetched on 2026-12-22 (re-pinned from 2026-10-21: every endpoint the
            // adapter reads is still there). Requests go to <company domain>/api/v1/…
            // and /api/v2/…, so those prefixes are stripped.
            new SpecDocument(
                'pipedrive',
                'api-v1',
                'https://developers.pipedrive.com/docs/api/v1/openapi.yaml',
                '/api/v1',
                false,
                SpecDocument::FORMAT_YAML,
                '1f80078650601a8b939f3123a39652e0e5c4687a36b1bb5bb45c67f5193722bc',
            ),
            new SpecDocument(
                'pipedrive',
                'api-v2',
                'https://developers.pipedrive.com/docs/api/v1/openapi-v2.yaml',
                '/api/v2',
                false,
                SpecDocument::FORMAT_YAML,
                '63a534d1a6decb485a654ca9f6ad26e8afa0c43ff87067a123fc9c175b3ca860',
            ),
            ...self::zoho(),
            // FreshBooks publishes no OpenAPI document: the answers the adapter reads, transcribed from its API
            // reference (www.freshbooks.com/api/, each path cites its page). Its paths are full (the server is the
            // bare api.freshbooks.com host).
            SpecDocument::committed('freshbooks', 'api-reference', 'tests/schemas/freshbooks.json', '', false),
            // QuickBooks Online publishes its data model as XML Schemas, in its official Java SDK
            // (intuit/QuickBooks-V3-Java-SDK, ipp-v3-java-data/src/main/xsd, Apache-2.0, the commit of 2026-07-17,
            // c4d5dfad23ffebf0302356876d0dc389708513a9); the JSON API returns the same types. The answers the adapter
            // reads, built from those types (each an object, nothing required, no undeclared key). Its paths are full.
            SpecDocument::committed('quickbooks_online', 'data-model', 'tests/schemas/quickbooks_online.json', '', false),
        ];
    }

    /**
     * The Zoho CRM API v8 documents the adapter reads (zoho/crm-oas, one OpenAPI document per API, at the commit of
     * 2026-09-02), in the order a request is matched against them: the specific paths (`/settings/fields`, `/Notes`,
     * related lists) before the records API's `/{module}`. Requests go to <api domain>/crm/v8/…, so that prefix is
     * stripped.
     */
    private const ZOHO_COMMIT = 'a6687fc961acdaa52592d39c5c7e4385e5b4c289';
    private const ZOHO_DOCUMENTS = ['fields', 'tags', 'org', 'layouts', 'pipeline', 'notes', 'related_records', 'record'];

    /** @return list<SpecDocument> */
    private static function zoho(): array
    {
        return array_map(
            static fn(string $name): SpecDocument => new SpecDocument('zoho', $name, 'https://raw.githubusercontent.com/zoho/crm-oas/' . self::ZOHO_COMMIT . "/v8.0/{$name}/{$name}.yaml", '/crm/v8', false, SpecDocument::FORMAT_YAML),
            self::ZOHO_DOCUMENTS,
        );
    }

    /** @return list<SpecDocument> */
    private static function hubSpot(): array
    {
        $documents = [];
        foreach (self::HUBSPOT_DOCUMENTS as $name => $path) {
            $url = 'https://raw.githubusercontent.com/HubSpot/HubSpot-public-api-spec-collection/' . self::HUBSPOT_COMMIT . '/' . str_replace(' ', '%20', $path);
            $documents[] = new SpecDocument('hubspot', $name, $url, '', false);
        }

        return $documents;
    }

    /** @return list<SpecDocument> */
    private static function bigCommerce(): array
    {
        $documents = [];
        foreach (self::BIGCOMMERCE_DOCUMENTS as $name => [$path, $sha256]) {
            $version = preg_match('/\.(v[23])\.yaml$/', $path, $match) === 1 ? $match[1] : 'v3';
            $prefix = str_starts_with($path, 'b2b-management/') ? '/api/v3/io' : "/stores/[^/]+/{$version}";
            $documents[] = new SpecDocument('bigcommerce', $name, self::BIGCOMMERCE_BASE . $path, $prefix, false, SpecDocument::FORMAT_YAML, $sha256);
        }

        return $documents;
    }

    /** @return list<SpecDocument> the documents of one source */
    public static function forSource(string $source): array
    {
        return array_values(array_filter(self::catalog(), static fn(SpecDocument $document): bool => $document->source === $source));
    }

    public static function write(SpecDocument $document, string $body): void
    {
        if ($document->isCommitted()) {
            throw new RuntimeException("{$document->source}/{$document->name} is committed at {$document->cachePath()}; it is edited there, never fetched.");
        }
        $document->verify($body);
        self::decode($document, $body);
        $path = $document->cachePath();
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0o755, true)) {
            throw new RuntimeException("Could not create {$dir}");
        }
        if (file_put_contents($path, $body) === false) {
            throw new RuntimeException("Could not write {$path}");
        }
    }

    public static function load(SpecDocument $document): ApiSpec
    {
        $path = $document->cachePath();
        if (!is_file($path)) {
            throw new RuntimeException($document->isCommitted() ? "The committed spec {$path} is missing." : "No cached spec at {$path}; run `composer specs` first.");
        }

        $body = (string) file_get_contents($path);
        $document->verify($body);

        return ApiSpec::decode(self::decode($document, $body), $document->prefixPattern);
    }

    private static function decode(SpecDocument $document, string $body): mixed
    {
        return $document->format === SpecDocument::FORMAT_YAML
            ? Yaml::parse($body)
            : json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }
}
