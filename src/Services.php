<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter;

use FluentCrm\App\Models\Lists;
use FluentCrm\App\Models\Tag;
use IdempotentImporter\Config\Credentials;
use IdempotentImporter\Config\Settings;
use IdempotentImporter\Http\HttpTransport;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Adapter;
use IdempotentImporter\Source\Adapters;
use IdempotentImporter\Source\SourceReader;
use IdempotentImporter\Store\GiftCardStore;
use IdempotentImporter\Store\LinkStore;
use IdempotentImporter\Store\RedirectStore;
use IdempotentImporter\Store\RunLog;
use IdempotentImporter\Store\SeenStore;
use IdempotentImporter\Store\Tables;
use IdempotentImporter\Sync\CredentialHold;
use IdempotentImporter\Sync\Cursors;
use IdempotentImporter\Sync\Handler;
use IdempotentImporter\Sync\MemoryRelease;
use IdempotentImporter\Sync\ObjectSync;
use IdempotentImporter\Sync\RunLock;
use IdempotentImporter\Sync\Runner;
use IdempotentImporter\Sync\StepTime;
use IdempotentImporter\Wp\Companion\B2bCompanies;
use IdempotentImporter\Wp\Companion\Bundles;
use IdempotentImporter\Wp\Companion\CatalogMode;
use IdempotentImporter\Wp\Companion\Composites;
use IdempotentImporter\Wp\Companion\DiscountRules;
use IdempotentImporter\Wp\Companion\PlanOnly;
use IdempotentImporter\Wp\Companion\PreOrders;
use IdempotentImporter\Wp\Companion\ProductOptions;
use IdempotentImporter\Wp\Companion\Returns;
use IdempotentImporter\Wp\Companion\StockLocations;
use IdempotentImporter\Wp\ContentHtml;
use IdempotentImporter\Wp\Log;
use IdempotentImporter\Wp\MediaLibrary;
use IdempotentImporter\Wp\Options;
use IdempotentImporter\Wp\OwnerUsers;
use IdempotentImporter\Wp\WpHttpTransport;
use IdempotentImporter\Wp\Writer\AbandonedCartWriter;
use IdempotentImporter\Wp\Writer\ArticleWriter;
use IdempotentImporter\Wp\Writer\BoardTaskWriter;
use IdempotentImporter\Wp\Writer\CollectionTranslationWriter;
use IdempotentImporter\Wp\Writer\CommentWriter;
use IdempotentImporter\Wp\Writer\ContactWriter;
use IdempotentImporter\Wp\Writer\ContentItemWriter;
use IdempotentImporter\Wp\Writer\ContentTypeWriter;
use IdempotentImporter\Wp\Writer\CrmCompanyWriter;
use IdempotentImporter\Wp\Writer\CrmGroupWriter;
use IdempotentImporter\Wp\Writer\CrmNoteWriter;
use IdempotentImporter\Wp\Writer\CrmPipelineWriter;
use IdempotentImporter\Wp\Writer\CustomerWriter;
use IdempotentImporter\Wp\Writer\DeliveryProfileWriter;
use IdempotentImporter\Wp\Writer\DiscountWriter;
use IdempotentImporter\Wp\Writer\FileWriter;
use IdempotentImporter\Wp\Writer\GiftCardWriter;
use IdempotentImporter\Wp\Writer\LoyaltyWriter;
use IdempotentImporter\Wp\Writer\MenuWriter;
use IdempotentImporter\Wp\Writer\OrderWriter;
use IdempotentImporter\Wp\Writer\PageWriter;
use IdempotentImporter\Wp\Writer\ProductTranslationWriter;
use IdempotentImporter\Wp\Writer\ProductWriter;
use IdempotentImporter\Wp\Writer\QuoteWriter;
use IdempotentImporter\Wp\Writer\ReturnWriter;
use IdempotentImporter\Wp\Writer\ReviewWriter;
use IdempotentImporter\Wp\Writer\SellingPlanWriter;
use IdempotentImporter\Wp\Writer\ShopWriter;
use IdempotentImporter\Wp\Writer\SubscriptionWriter;
use IdempotentImporter\Wp\Writer\Targets;
use IdempotentImporter\Wp\Writer\TermWriter;
use IdempotentImporter\Wp\Writer\UrlRedirectWriter;
use IdempotentImporter\Wp\Writer\WishlistWriter;
use IdempotentImporter\Wp\Writer\Writer;
use wpdb;

/**
 * The composition root: builds every service once, from the current settings, and nothing else
 * constructs dependencies. The active source's reader is built only when something reads from it, so
 * the site works (and reports a useful error) before credentials are configured.
 */
final class Services
{
    private readonly Settings $settings;
    private readonly Tables $tables;
    private readonly LinkStore $links;
    private readonly RedirectStore $redirects;
    private readonly WpHttpTransport $transport;
    private readonly StepTime $stepTime;
    private ?Log $log = null;
    private ?ObjectSync $objectSync = null;

    public function __construct(private readonly wpdb $db)
    {
        $this->settings = Settings::load();
        $this->tables = new Tables($db);
        $this->links = new LinkStore($db, $this->tables);
        $this->redirects = new RedirectStore($db, $this->tables);
        $this->transport = new WpHttpTransport();
        $this->stepTime = new StepTime();
    }

    public function settings(): Settings
    {
        return $this->settings;
    }

    public function tables(): Tables
    {
        return $this->tables;
    }

    /** The store's country (WooCommerce's base location, `CA:AB` → `CA`). */
    private static function storeCountry(): string
    {
        return explode(':', Options::string('woocommerce_default_country'))[0];
    }

    /** The key new gift card numbers are derived with: GiftCardWriter::NUMBER_KEY, else WordPress's secure-auth salt. */
    private function giftCardNumberKey(): string
    {
        $key = Credentials::get(GiftCardWriter::NUMBER_KEY);

        return $key !== '' ? $key : wp_salt('secure_auth');
    }

    public function giftCards(): GiftCardStore
    {
        return new GiftCardStore($this->db, $this->tables);
    }

    public function links(): LinkStore
    {
        return $this->links;
    }

    public function redirects(): RedirectStore
    {
        return $this->redirects;
    }

    public function runLog(): RunLog
    {
        return new RunLog($this->db, $this->tables);
    }

    public function log(): Log
    {
        return $this->log ??= Log::woocommerce();
    }

    /** The source platform the operator selected. */
    public function adapter(): Adapter
    {
        return Adapters::for($this->settings->source);
    }

    public function transport(): HttpTransport
    {
        return $this->transport;
    }

    public function cursors(): Cursors
    {
        return new Cursors($this->settings->source);
    }

    public function lock(): RunLock
    {
        return new RunLock();
    }

    public function credentialHold(): CredentialHold
    {
        return new CredentialHold();
    }

    /** Throws SourceError when the source is deferred or its credentials aren't configured. */
    public function reader(): SourceReader
    {
        return $this->adapter()->reader($this->settings, $this->transport);
    }

    public function objectSync(): ObjectSync
    {
        return $this->objectSync ??= new ObjectSync(
            $this->handlers(),
            $this->links,
            $this->redirects,
            $this->log(),
            !$this->settings->cleanHtml,
            $this->settings->redirects,
        );
    }

    public function runner(): Runner
    {
        return new Runner(
            $this->adapter(),
            $this->reader(),
            $this->objectSync(),
            $this->settings,
            $this->links,
            new SeenStore($this->db, $this->tables),
            $this->cursors(),
            $this->lock(),
            $this->credentialHold(),
            $this->runLog(),
            $this->log(),
            // Only what this process holds: a persistent cache (Redis, …) keeps its data.
            new MemoryRelease(static fn(): bool => wp_cache_supports('flush_runtime') && wp_cache_flush_runtime()),
            $this->stepTime,
        );
    }

    /** @return array<string, Handler> the active source's mappers, each with its kind's writer, keyed by Kind value */
    private function handlers(): array
    {
        $writers = $this->writers();
        $byKind = [];
        foreach ($this->adapter()->mappers($this->settings) as $mapper) {
            $kind = $mapper->kind()->value;
            $byKind[$kind] = new Handler($mapper, $writers[$kind]);
        }

        return $byKind;
    }

    /** @return array<string, Writer> one writer per kind, keyed by Kind value; the same for every source */
    private function writers(): array
    {
        $media = new MediaLibrary($this->links, $this->transport, MediaLibrary::memory(), $this->stepTime, $this->log());
        $targets = new Targets(
            $this->links,
            $media,
            new ContentHtml($media, $this->settings->cleanHtml, $this->settings->localiseImages),
            $this->settings,
            $this->log(),
        );
        $owners = new OwnerUsers();
        return self::byKind(
            new ShopWriter($targets, $this->redirects),
            new FileWriter($targets),
            new TermWriter(Kind::Collection, 'product_cat', $targets),
            new ProductWriter($targets, new CatalogMode($this->log()), new PreOrders($this->log()), new Bundles($targets, $this->log()), new Composites($this->log()), new StockLocations($this->log()), new ProductOptions($this->log()), new PlanOnly($this->log())),
            new CollectionTranslationWriter($targets),
            new ProductTranslationWriter($targets),
            new SellingPlanWriter($targets),
            new SubscriptionWriter($targets),
            new CustomerWriter(new B2bCompanies($targets, $this->log()), new DiscountRules($targets, $this->log())),
            new CrmCompanyWriter(),
            new CrmGroupWriter(Kind::CrmList, Lists::class),
            new CrmGroupWriter(Kind::CrmTag, Tag::class),
            new ContactWriter($targets),
            new CrmNoteWriter($targets),
            new CrmPipelineWriter(),
            new BoardTaskWriter(Kind::CrmDeal, $targets, $owners),
            new BoardTaskWriter(Kind::CrmTask, $targets, $owners),
            new DiscountWriter($targets, new DiscountRules($targets, $this->log())),
            new OrderWriter(Kind::Order, $targets),
            new ReturnWriter($targets, new Returns($targets, $this->log())),
            new GiftCardWriter($targets, $this->giftCards(), $this->transport, $this->giftCardNumberKey()),
            new LoyaltyWriter($targets, $this->giftCards(), $this->transport, self::storeCountry()),
            new OrderWriter(Kind::DraftOrder, $targets),
            new QuoteWriter($targets),
            new WishlistWriter($targets),
            new PageWriter($targets),
            new TermWriter(Kind::Blog, 'category', $targets),
            new ArticleWriter($targets),
            new ContentTypeWriter(),
            new ContentItemWriter($targets),
            new CommentWriter($targets),
            new MenuWriter($targets),
            new UrlRedirectWriter(),
            new DeliveryProfileWriter($targets, $this->db),
            new AbandonedCartWriter($targets, $this->db),
            new ReviewWriter($targets),
        );
    }

    /** @return array<string, Writer> */
    private static function byKind(Writer ...$writers): array
    {
        $byKind = [];
        foreach ($writers as $writer) {
            $byKind[$writer->kind()->value] = $writer;
        }

        return $byKind;
    }
}
