<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
 * End-to-end checks, run inside WordPress as `wp iim-e2e <scenario> [args]` (registered by the e2e
 * mu-plugin). Each scenario throws on the first failed expectation (wp exits non-zero) and prints what
 * it verified. A source's own checks live in checks/<source>.php.
 */

use FluentBoards\App\Models\Board;
use FluentBoards\App\Models\Relation;
use FluentBoards\App\Models\Stage;
use FluentBoards\App\Models\Task;
use FluentCrm\App\Models\Company;
use FluentCrm\App\Models\Subscriber;
use FluentCrm\App\Models\SubscriberMeta;
use FluentCrm\App\Models\SubscriberNote;
use IdempotentImporter\Config\Credentials;
use IdempotentImporter\Config\Settings;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Plugin;
use IdempotentImporter\Services;
use IdempotentImporter\Source\Adapters;
use IdempotentImporter\Source\Shopify\ShopifyAdapter;
use IdempotentImporter\Source\SquareOnline\SquareOnlineAdapter;
use IdempotentImporter\Source\SquareOnline\SquareWebhooks;
use IdempotentImporter\Store\RunRecord;
use IdempotentImporter\Sync\Mode;
use IdempotentImporter\Sync\Outcome;
use IdempotentImporter\Sync\Runner;
use IdempotentImporter\Sync\RunState;
use IdempotentImporter\Wp\Fluent\FluentBoards;
use IdempotentImporter\Wp\Fluent\FluentCrm;
use IdempotentImporter\Wp\Options;
use IdempotentImporter\Wp\Scheduler;
use IdempotentImporter\Wp\WebhookController;
use Quotes\Quote;
use Quotes\Wp\Quotes;
use Quotes\Wp\Totals;
use WooPolylang\Wp\Translations;

/** WordPress + WooCommerce tables holding site content; the plugin's own bookkeeping is excluded. */
const CONTENT_TABLES = [
    'posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'users', 'usermeta',
    'comments', 'commentmeta', 'wc_orders', 'wc_orders_meta', 'wc_order_addresses', 'wc_order_operational_data',
    'woocommerce_order_items', 'woocommerce_order_itemmeta', 'wc_product_meta_lookup', 'wc_product_attributes_lookup',
    'woocommerce_shipping_zones', 'woocommerce_shipping_zone_locations', 'woocommerce_shipping_zone_methods',
    'woocommerce_attribute_taxonomies',
    // FluentCRM, the home of CRM data.
    'fc_subscribers', 'fc_subscriber_meta', 'fc_subscriber_pivot', 'fc_subscriber_notes', 'fc_lists', 'fc_tags', 'fc_companies',
    'fc_meta',
    // FluentBoards, the home of CRM pipelines, deals and tasks.
    'fbs_boards', 'fbs_board_terms', 'fbs_tasks', 'fbs_relations', 'fbs_metas',
    // wp-woo-quotes, the home of estimates.
    'quotes_quote', 'quotes_line', 'quotes_history',
];
const WEBHOOK_SECRET = 'e2e-webhook-secret';
/** The Shopify app's client secret, as wp-config-extra.php defines it (Dev Dashboard apps sign webhooks with it). */
const SHOPIFY_CLIENT_SECRET = 'e2e-client-secret';
/** The signature key of the e2e Square webhook subscription. */
const SQUARE_SIGNATURE_KEY = 'e2e-square-signature-key';
/** The fake store's trouble switch (see fake-store.php): every API request rate limited or refused. */
const TROUBLE_FILE = '/state/trouble';
const TROUBLE_THROTTLE = 'throttle';
const TROUBLE_REJECT = 'reject';
const THROTTLE_RETRY_AFTER_SECONDS = 120;
const CLOCK_SLACK_SECONDS = 5;
const STEP_BUDGET_SECONDS = 60.0;
/**
 * The sources run.sh imports this run, in its order, each beside the mirrors of the ones before it (all of them
 * unless E2E_SOURCES picked some).
 */
const SOURCES_FILE = '/state/sources';
const FIRST_STATE = 'v1';
/** What the e2e mu-plugin measured of a run: `<bytes in use> <peak bytes> <page read>` per line. */
const MEMORY_FILE = '/state/measured';
const BYTES_PER_MB = 1048576;
/** How many products, customers and orders are recorded of the stores that a generated one begins with. */
const RECORDED = ['ecwid' => [3, 2, 2], 'quickbooks_online' => [4, 3, 3], 'freshbooks' => [3, 3, 2], 'magento' => [5, 2, 2]];
/** How much more memory a run may hold at its end than at its first page, whatever the size of the shop. */
const MEMORY_GROWTH_MB = 40;

function expect(bool $condition, string $what): void
{
    if (!$condition) {
        throw new RuntimeException("FAILED: {$what}");
    }
    WP_CLI::log("ok - {$what}");
}

function services(): Services
{
    return new Services(Plugin::db());
}

function target(Kind $kind, string $gid): int
{
    $id = services()->links()->targetId($kind, $gid);
    expect($id !== null, "{$gid} is linked");

    return (int) $id;
}

function product(string $gid): WC_Product
{
    $product = wc_get_product(target(Kind::Product, $gid));

    return $product instanceof WC_Product ? $product : throw new RuntimeException("FAILED: {$gid} is not a product");
}

function order(Kind $kind, string $gid): WC_Order
{
    $order = wc_get_order(target($kind, $gid));

    return $order instanceof WC_Order ? $order : throw new RuntimeException("FAILED: {$gid} is not an order");
}

/** An estimate's quote in wp-woo-quotes; null without that companion, where an estimate is not mirrored. */
function quote(string $gid): ?Quote
{
    if (!class_exists(Quotes::class)) {
        expect(services()->links()->targetId(Kind::Quote, $gid) === null, "{$gid} waits for wp-woo-quotes");

        return null;
    }

    return Quotes::find(target(Kind::Quote, $gid)) ?? throw new RuntimeException("FAILED: {$gid} is not a quote");
}

/** What a quote comes to before tax, which the store works out by its own rates. */
function quoted(Quote $quote): string
{
    return money(Totals::of($quote)->net);
}

function user(string $gid): WP_User
{
    $user = get_user_by('id', target(Kind::Customer, $gid));

    return $user instanceof WP_User ? $user : throw new RuntimeException("FAILED: {$gid} is not a user");
}

function mirroredPost(Kind $kind, string $gid): WP_Post
{
    $post = get_post(target($kind, $gid));

    return $post instanceof WP_Post ? $post : throw new RuntimeException("FAILED: {$gid} is not a post");
}

function term(Kind $kind, string $gid, string $taxonomy): WP_Term
{
    $term = get_term(target($kind, $gid), $taxonomy);

    return $term instanceof WP_Term ? $term : throw new RuntimeException("FAILED: {$gid} is not a {$taxonomy} term");
}

function variation(string $gid): WC_Product_Variation
{
    $variation = wc_get_product(target(Kind::Variant, $gid));

    return $variation instanceof WC_Product_Variation ? $variation : throw new RuntimeException("FAILED: {$gid} is not a variation");
}

/**
 * A product's translation (gid `<product>@<language>`): a product of its own, linked to the original, at its price and
 * SKU, and known to the other companions as the same goods. Without wp-woo-polylang there is none.
 */
function translated(string $gid, string $language, string $name): void
{
    $translationGid = "{$gid}@{$language}";
    if (!class_exists(Translations::class)) {
        expect(services()->links()->targetId(Kind::ProductTranslation, $translationGid) === null, 'without wp-woo-polylang a translation is left out');

        return;
    }
    $original = product($gid);
    $id = target(Kind::ProductTranslation, $translationGid);
    $translation = wc_get_product($id);
    expect($translation instanceof WC_Product && $translation->get_name() === $name, "{$gid} in {$language}");
    expect((Translations::of($original->get_id())['fr'] ?? 0) === $id, 'linked to the original in Polylang');
    expect($translation instanceof WC_Product && $translation->get_price() === $original->get_price() && $translation->get_sku() === $original->get_sku(), "the original's price and SKU");
    $same = apply_filters('wp_woo_same_products', [$id], $id);
    expect(is_array($same) && in_array($original->get_id(), $same, true), 'what is set for the original holds for it');
}

/** The one group a customer is in: a wp-woo-b2b-companies group when that is active, else kept as meta. */
function customerGroup(WP_User $customer, string $gid, string $name): void
{
    if (!class_exists(WooB2bCompanies\Wp\Store::class)) {
        expect(get_user_meta($customer->ID, '_mirror_b2b_group', true) !== '', "without wp-woo-b2b-companies the group {$name} is kept as meta");

        return;
    }
    $group = WooB2bCompanies\Wp\Store::find(WooB2bCompanies\Wp\Store::GROUP, $gid);
    expect($group !== null && WooB2bCompanies\Wp\Store::group($group)?->name === $name, "the group {$name}");
    expect($group !== null && get_user_meta($customer->ID, 'wcb2b_group', true) === (string) $group, "{$customer->user_email} is in it");
}

/** A mirrored FluentCRM contact. */
function fluentContact(string $gid): Subscriber
{
    return FluentCrm::contact(target(Kind::Contact, $gid)) ?? throw new RuntimeException("FAILED: {$gid} is not a FluentCRM contact");
}

function fluentCompany(string $gid): Company
{
    return FluentCrm::company(target(Kind::CrmCompany, $gid)) ?? throw new RuntimeException("FAILED: {$gid} is not a FluentCRM company");
}

/** @return list<string> the titles of a contact's lists, sorted */
function fluentLists(Subscriber $contact): array
{
    $titles = array_map(static fn(int $id): string => ($list = FluentCrm::list($id)) === null ? '' : FluentCrm::string($list, 'title'), FluentCrm::memberIds($contact, FluentCrm::LIST_TYPE));
    sort($titles);

    return $titles;
}

/** @return list<string> the titles of a contact's tags, sorted */
function fluentTags(Subscriber $contact): array
{
    $titles = array_map(static fn(int $id): string => ($tag = FluentCrm::tag($id)) === null ? '' : FluentCrm::string($tag, 'title'), FluentCrm::memberIds($contact, FluentCrm::TAG_TYPE));
    sort($titles);

    return $titles;
}

/** A contact's custom field value, as FluentCRM stores it. */
function fluentField(Subscriber $contact, string $slug): mixed
{
    $row = (new SubscriberMeta())->newQuery()->where('subscriber_id', FluentCrm::id($contact))->where('object_type', 'custom_field')->where('key', $slug)->first();

    return $row instanceof SubscriberMeta ? $row->getAttribute('value') : null;
}

/** A company's custom field value, as FluentCRM stores it. */
function fluentCompanyField(Company $company, string $slug): mixed
{
    $meta = $company->getAttribute('meta');

    return is_array($meta) && is_array($meta['custom_values'] ?? null) ? $meta['custom_values'][$slug] ?? null : null;
}

/** @return list<string> the types of a contact's notes, sorted */
function fluentNoteTypes(Subscriber $contact): array
{
    $types = array_values(array_map(static fn(mixed $type): string => is_string($type) ? $type : '', (new SubscriberNote())->newQuery()->where('subscriber_id', FluentCrm::id($contact))->pluck('type')->all()));
    sort($types);

    return $types;
}

/** A mirrored FluentBoards task (a deal or a task). */
function boardTask(Kind $kind, string $gid): Task
{
    return FluentBoards::task(target($kind, $gid)) ?? throw new RuntimeException("FAILED: {$gid} is not a FluentBoards task");
}

/** The FluentBoards board a mirrored pipeline is. */
function board(string $gid): Board
{
    return FluentBoards::board(target(Kind::CrmPipeline, $gid)) ?? throw new RuntimeException("FAILED: {$gid} is not a FluentBoards board");
}

/** The title of a task's stage. */
function stageTitle(Task $task): string
{
    $stage = FluentBoards::stage((int) FluentBoards::string($task, 'stage_id'));

    return $stage === null ? '' : FluentBoards::string($stage, 'title');
}

/** @return list<string> the titles of a board's live stages, in order */
function stageTitles(Board $board): array
{
    return array_values(array_map(static fn(mixed $title): string => is_string($title) ? $title : '', (new Stage())->newQuery()->where('board_id', FluentBoards::id($board))->whereNull('archived_at')->orderBy('position')->pluck('title')->all()));
}

/** @return list<int> the WordPress users a task is assigned to */
function assignees(Task $task): array
{
    return array_values(array_map(static fn(mixed $id): int => is_numeric($id) ? (int) $id : 0, (new Relation())->newQuery()->where('object_type', 'task_assignee')->where('object_id', FluentBoards::id($task))->pluck('foreign_id')->all()));
}

function money(float|string $amount): string
{
    return wc_format_decimal((string) $amount, 2);
}

/** How many products are in the trash, across every source (get_posts would stop at its default page of 5). */
function trashedProducts(): int
{
    return count(get_posts(['post_type' => 'product', 'post_status' => 'trash', 'fields' => 'ids', 'numberposts' => -1]));
}

/** @return list<WP_Comment> a product's approved reviews */
function reviews(int $productId): array
{
    return array_values(get_comments(['post_id' => $productId, 'type' => 'review', 'status' => 'approve']));
}

/** A review's rating, which every mirrored review has. */
function rating(mixed $stored): int
{
    return is_numeric($stored) ? (int) $stored : throw new RuntimeException('FAILED: a review has no rating');
}

/** The figures shoppers see on a product are those of its approved reviews. */
function rated(WC_Product $product): void
{
    $ratings = array_map(static fn(WP_Comment $review): int => rating(get_comment_meta((int) $review->comment_ID, 'rating', true)), reviews($product->get_id()));
    expect($product->get_review_count() === count($ratings), "{$product->get_name()} counts its approved reviews");
    expect(money($product->get_average_rating()) === money($ratings === [] ? 0 : array_sum($ratings) / count($ratings)), "{$product->get_name()} has their average rating");
}

function latestRun(): RunRecord
{
    return services()->runLog()->recent(1)[0] ?? throw new RuntimeException('FAILED: no run recorded');
}

function checksum(): string
{
    $db = Plugin::db();
    $sums = [];
    foreach (CONTENT_TABLES as $table) {
        $row = $db->get_row($db->prepare('CHECKSUM TABLE %i', $db->prefix . $table), ARRAY_A);
        $sums[$table] = is_array($row) && is_scalar($row['Checksum'] ?? null) ? (string) $row['Checksum'] : 'missing';
    }

    return (string) json_encode($sums);
}

/** A wishlist's entries, or one product's, in the table of YITH WooCommerce Wishlist, which shows only published products. */
function wishlistEntries(int $wishlistId, ?int $productId = null): int
{
    $db = Plugin::db();
    $products = $db->get_col($db->prepare('SELECT prod_id FROM %i WHERE wishlist_id = %d', $db->prefix . 'yith_wcwl', $wishlistId));

    return count($productId === null ? $products : array_keys($products, (string) $productId, true));
}

/** Selects a source, as if the operator had chosen it and saved; its credentials come from wp-config. */
function selectSource(string $source): void
{
    $settings = Options::array(Settings::OPTION);
    $settings = [...$settings, 'source' => $source, 'store_settings' => true, 'shipping_zones' => true];
    update_option(Settings::OPTION, $settings, false);
}

/**
 * One of a source's checks from checks/<source>.php, which returns them by name: `configure` (optional; the
 * default only selects the source), `v1` and `v2` (what each state of the fake store must have produced) and
 * `intact` (its mirror is still there after later sources' runs).
 */
function check(string $source, string $name): ?Closure
{
    $checks = require __DIR__ . "/checks/{$source}.php";
    $check = is_array($checks) ? ($checks[$name] ?? null) : null;

    return $check instanceof Closure ? $check : null;
}

function requiredCheck(string $source, string $name): Closure
{
    return check($source, $name) ?? throw new RuntimeException("checks/{$source}.php has no {$name} check");
}

function configure(string $source): void
{
    (check($source, 'configure') ?? static fn() => selectSource($source))();
    WP_CLI::log('configured for ' . Adapters::for($source)->label());
}

/**
 * The run that imported a state of the source's fake store: it completed, wrote what changed, produced what
 * the state's checks expect, and left every earlier source's mirror alone (a source only retires its own).
 */
function state(string $source, string $state): void
{
    $sources = array_values(array_filter(explode(' ', trim((string) file_get_contents(SOURCES_FILE)))));
    $position = array_search($source, $sources, true);
    if ($position === false) {
        throw new RuntimeException("{$source} is not among this run's sources");
    }
    $label = Adapters::for($source)->label();
    $run = latestRun();
    expect($run->status === 'complete', "the {$label} {$state} run completed: " . str_replace("\n", '; ', $run->message));
    if ($state !== FIRST_STATE) {
        expect($run->counts->writes() > 0, "the {$label} {$state} run wrote the changes");
    }
    requiredCheck($source, $state)();
    foreach (array_slice($sources, 0, $position) as $earlier) {
        requiredCheck($earlier, 'intact')();
    }
}

/** @return array{int, int, int} */
function recorded(string $source): array
{
    return RECORDED[$source] ?? throw new RuntimeException("there is no large store of {$source}");
}

/** The run that imported the generated store completed and made a copy of every object of it. */
function large(int $products, int $customers, int $orders, string $source): void
{
    $recorded = recorded($source);
    $run = latestRun();
    expect($run->status === 'complete', 'the large import completed: ' . str_replace("\n", '; ', $run->message));
    foreach ([[Kind::Product, $recorded[0] + $products], [Kind::Customer, $recorded[1] + $customers], [Kind::Order, $recorded[2] + $orders]] as [$kind, $expected]) {
        expect($run->counts->get($kind, Outcome::Created) === $expected, "{$expected} of {$kind->value} created");
    }
}

/** Every picture of a large store has its smaller sizes; on a strict host the photos too large for its memory are kept as they came instead. */
function largePictures(bool $strict): void
{
    $made = 0;
    $whole = 0;
    $wrongly = 0;
    foreach (get_posts(['post_type' => 'attachment', 'post_mime_type' => 'image', 'post_status' => 'inherit', 'numberposts' => -1, 'fields' => 'ids']) as $id) {
        $picture = wp_get_attachment_metadata($id);
        if (is_array($picture) && ($picture['width'] ?? 0) > 1) {
            $kept = ($picture['sizes'] ?? []) === [];
            $kept ? ++$whole : ++$made;
            // WordPress brings a larger picture down to 2560 pixels when it makes its sizes.
            $wrongly += $kept && max($picture['width'], $picture['height'] ?? 0) <= 2560 ? 1 : 0;
        }
    }
    if ($strict) {
        expect($made > 0 && $whole > 0 && $wrongly === 0, "on a strict host the largest photos, and no others, were kept as they came ({$made} with sizes, {$whole} kept, {$wrongly} of them small)");
    } else {
        expect($made > 0 && $whole === 0, "{$made} pictures have their smaller sizes, {$whole} were kept as they came");
    }
}

/** The orders, on which one step after another died, were given up as failed, and the run ended without them. */
function givenUp(): void
{
    $run = latestRun();
    expect($run->status === 'incomplete', 'the run says it is incomplete: ' . str_replace("\n", '; ', $run->message));
    expect($run->counts->get(Kind::Order, Outcome::Failed) === 1 && $run->counts->get(Kind::Order, Outcome::Created) === 0, 'the orders were given up');
}

/** The run after that made up for them. */
function madeUp(int $orders, string $source): void
{
    $run = latestRun();
    expect($run->status === 'complete', 'the run after it completed: ' . str_replace("\n", '; ', $run->message));
    expect($run->counts->get(Kind::Order, Outcome::Created) === recorded($source)[2] + $orders, 'and created every order');
}

/** Makes the recurring run due now, as when its interval has passed. */
function due(): void
{
    as_enqueue_async_action(Scheduler::RECURRING_HOOK, [], Scheduler::GROUP);
}

/** Prints where the scheduled run is; exits with 1 until it is over. */
function progress(): void
{
    $state = RunState::load();
    if ($state !== null) {
        WP_CLI::log(sprintf('reading %s from %s: %s', $state->current()->value ?? 'nothing', $state->cursor ?? 'the start', str_replace("\n", '; ', $state->counts->summary())));
    }
    if ($state !== null || services()->runLog()->recent(1) === []) {
        WP_CLI::halt(1);
    }
}

/** Prints the memory in use at each page a run read, list by list, and the most it ever used; it must not grow with the shop. */
function memory(): void
{
    $peak = 0;
    $lists = [];
    $previous = '';
    $first = null;
    $last = 0;
    foreach (file(MEMORY_FILE, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        [$bytes, $highest, $page] = array_pad(explode(' ', $line, 3), 3, '');
        $peak = max($peak, (int) $highest);
        $number = [];
        // The number that a page of a list begins with, or its own: 0 or 1 is the first. Magento's searches for what
        // belongs to a page's objects are no lists of their own.
        if ($page !== 'end' && (preg_match('/[?&]offset=(\d+)|[?&]page=(\d+)|\[currentPage\]=(\d+)|STARTPOSITION (\d+)/', $page, $number) !== 1
            || preg_match('/^(?:inventory|shipments|creditmemos|coupons)|\[filters\]\[0\]\[field\]=entity_id/', $page) === 1)) {
            continue; // the store's profile, read once in the middle of a list
        }
        $last = (int) $bytes;
        $first ??= $last;
        $path = preg_match('/ FROM (\w+)/', $page, $entity) === 1 ? $entity[1] : explode('?', $page)[0];
        if ($path !== $previous || (int) end($number) <= 1) {
            $lists[] = $path . ':';
            $previous = $path;
        }
        $lists[count($lists) - 1] .= ' ' . number_format((int) $bytes / BYTES_PER_MB, 1);
    }
    WP_CLI::log("Memory in use (MB) at each page read:\n" . implode("\n", $lists));
    WP_CLI::log('Peak: ' . number_format($peak / BYTES_PER_MB, 1) . ' MB');
    $grown = ($last - ($first ?? 0)) / BYTES_PER_MB;
    expect($first !== null && $grown <= MEMORY_GROWTH_MB, sprintf('the run held %.1f MB more at its end than at its first page (at most %d)', $grown, MEMORY_GROWTH_MB));
}

function noMail(): void
{
    $before = Options::int('iim_e2e_mail_sent');
    expect(wp_mail('contact-504@hubspot.invalid', 'Placeholder', 'Never sent') === false && Options::int('iim_e2e_mail_sent') === $before, 'mail to a placeholder address never reaches the mailer');
    expect(Options::int('iim_e2e_mail_sent') === 0, 'no email reached the mailer during the imports');
    expect(Options::int('iim_e2e_fluent_events') === 0, 'no FluentCRM contact, list or tag event (which start automations) and no FluentBoards board or task event (which notify) fired during the imports');
}

function zeroWrites(string $before): void
{
    $run = latestRun();
    expect($run->status === 'complete', 'the re-run completed');
    expect($run->counts->writes() === 0, 're-run reports zero writes: ' . str_replace("\n", '; ', $run->message));
    expect(checksum() === $before, 'every content table is byte-identical after the re-run');
}

function webhook(): void
{
    update_option(Credentials::OPTION, [ShopifyAdapter::WEBHOOK_SECRET => WEBHOOK_SECRET], false);
    $body = (string) json_encode(['id' => 301]);
    $request = new WP_REST_Request('POST', '/' . WebhookController::NAMESPACE . WebhookController::ROUTE);
    $request->set_body($body);
    $request->set_header('x-shopify-topic', 'products/update');
    $request->set_header('x-shopify-hmac-sha256', base64_encode(hash_hmac('sha256', $body, WEBHOOK_SECRET, true)));
    expect(rest_do_request($request)->get_status() === 200, 'signed webhook accepted');
    $forged = clone $request;
    $forged->set_header('x-shopify-hmac-sha256', base64_encode('forged'));
    expect(rest_do_request($forged)->get_status() === 401, 'forged webhook rejected');
    expect(as_has_scheduled_action(Scheduler::OBJECT_HOOK, ['product', 'gid://shopify/Product/301', false], Scheduler::GROUP), 'object sync queued');

    update_option(Credentials::OPTION, [], false);
    $byApp = clone $request;
    $byApp->set_header('x-shopify-hmac-sha256', base64_encode(hash_hmac('sha256', $body, SHOPIFY_CLIENT_SECRET, true)));
    expect(rest_do_request($byApp)->get_status() === 200, "with no legacy signing secret, a webhook signed with the app's client secret is accepted");
    expect(rest_do_request($request)->get_status() === 401, 'and one signed with the old secret is not');
}

/**
 * Square's webhooks against real WordPress, with Square the active source: a notification signed with the
 * subscription's key over the endpoint URL and body is accepted and queues the order and its returns; a
 * forged one, or one signed for another URL, is refused.
 */
function squareWebhook(): void
{
    Credentials::save(SquareOnlineAdapter::WEBHOOK_SIGNATURE_KEY, SQUARE_SIGNATURE_KEY);
    $body = (string) json_encode(['merchant_id' => 'MERCHANT1', 'type' => 'refund.created', 'event_id' => 'EVT-E2E', 'data' => ['type' => 'refund', 'id' => 'PRF_4', 'object' => ['refund' => ['id' => 'PRF_4', 'order_id' => 'ORDER_4']]]]);
    $sign = static fn(string $url): string => base64_encode(hash_hmac('sha256', $url . $body, SQUARE_SIGNATURE_KEY, true));
    $request = new WP_REST_Request('POST', '/' . WebhookController::NAMESPACE . WebhookController::ROUTE);
    $request->set_body($body);
    $request->set_header(SquareWebhooks::SIGNATURE_HEADER, $sign(WebhookController::url()));
    expect(rest_do_request($request)->get_status() === 200, 'signed Square webhook accepted');
    foreach ([['order', 'Order'], ['return', 'Return']] as [$kind, $type]) {
        expect(as_has_scheduled_action(Scheduler::OBJECT_HOOK, [$kind, "gid://square_online/{$type}/ORDER_4", false], Scheduler::GROUP), "the refund's {$kind} is queued");
    }
    $otherUrl = clone $request;
    $otherUrl->set_header(SquareWebhooks::SIGNATURE_HEADER, $sign('https://elsewhere.example/webhook'));
    expect(rest_do_request($otherUrl)->get_status() === 401, 'a webhook signed for another URL is rejected');
    $forged = clone $request;
    $forged->set_header(SquareWebhooks::SIGNATURE_HEADER, base64_encode('forged'));
    expect(rest_do_request($forged)->get_status() === 401, 'forged Square webhook rejected');
    Credentials::save(SquareOnlineAdapter::WEBHOOK_SIGNATURE_KEY, '');
}

/** Runs the current run to its end, a step at a time. */
function finishRun(Runner $runner): void
{
    while (!$runner->step(STEP_BUDGET_SECONDS)) {
        expect(!$runner->isRunning() || $runner->resumeAt() === null, 'the run does not pause while the source is healthy');
    }
}

/**
 * Lockout safety against real WordPress, with the active source in trouble (the fake store's TROUBLE_FILE).
 * Rate limited for longer than a request may wait: the run pauses where it is (nothing failed, nothing
 * written, the lock kept) and finishes cleanly once the source recovers. Refusing the credentials: the run
 * stops at once, and scheduled runs hold off until a run is started by hand.
 */
function lockout(): void
{
    $runner = services()->runner();
    file_put_contents(TROUBLE_FILE, TROUBLE_THROTTLE);
    $run = $runner->start(Mode::Incremental, false) ?? throw new RuntimeException('FAILED: the run did not start');
    expect(!$runner->step(STEP_BUDGET_SECONDS), 'a source rate limiting for longer than a request may wait pauses the run');
    $paused = RunState::load() ?? throw new RuntimeException('FAILED: the paused run kept no state');
    $resumeAt = $paused->resumeAt ?? 0;
    expect($runner->resumeAt() === $resumeAt && $resumeAt - time() >= THROTTLE_RETRY_AFTER_SECONDS - CLOCK_SLACK_SECONDS, "the pause lasts at least the source's Retry-After");
    $kind = $paused->current() ?? throw new RuntimeException('FAILED: the paused run has no kind');
    expect($paused->index === 0 && $paused->cursor === null && !$paused->counts->isIncomplete($kind) && $paused->counts->writes() === 0, 'it pauses where it was, with nothing failed or written');
    expect(services()->lock()->holder() === $run->id, 'the paused run keeps the lock, so no other run starts meanwhile');
    expect(!$runner->step(STEP_BUDGET_SECONDS) && (RunState::load()->resumeAt ?? 0) === $resumeAt, 'a step during the pause sends nothing and leaves the pause as it was');

    unlink(TROUBLE_FILE);
    $paused->resumeAt = time() - 1;
    $paused->save();
    finishRun($runner);
    $latest = latestRun();
    expect($latest->id === $run->id && $latest->status === 'complete' && $latest->counts->writes() === 0, 'once the source recovers, the paused run finishes cleanly');

    file_put_contents(TROUBLE_FILE, TROUBLE_REJECT);
    $runner->start(Mode::Incremental, false) ?? throw new RuntimeException('FAILED: the run did not start');
    expect($runner->step(STEP_BUDGET_SECONDS), 'rejected credentials end the run at once');
    expect(latestRun()->status === 'incomplete', 'the stopped run is recorded as incomplete');
    $source = services()->settings()->source;
    expect(services()->credentialHold()->reason($source) !== null, 'the source is put on hold');
    (new Scheduler(services()))->scheduledRun();
    expect(RunState::load() === null && services()->lock()->holder() === null, 'a scheduled run does not retry the rejected credentials');

    unlink(TROUBLE_FILE);
    services()->credentialHold()->release();
    $retried = $runner->start(Mode::Incremental, false) ?? throw new RuntimeException('FAILED: the run did not start');
    finishRun($runner);
    expect(latestRun()->id === $retried->id && latestRun()->status === 'complete', 'a run started by hand (which releases the hold) completes');
}

/** @param array<array-key, mixed> $arguments */
function argument(array $arguments, int $index): string
{
    $value = $arguments[$index] ?? '';

    return is_string($value) ? $value : '';
}

/** @param array<array-key, mixed> $arguments */
function scenario(array $arguments): void
{
    $scenario = argument($arguments, 0);
    match ($scenario) {
        'configure' => configure(argument($arguments, 1)),
        'state' => state(argument($arguments, 1), argument($arguments, 2)),
        'checksum' => file_put_contents(argument($arguments, 1), checksum()),
        'zero-writes' => zeroWrites((string) file_get_contents(argument($arguments, 1))),
        'webhook' => webhook(),
        'square-webhook' => squareWebhook(),
        'large' => large((int) argument($arguments, 1), (int) argument($arguments, 2), (int) argument($arguments, 3), argument($arguments, 4)),
        'large-pictures' => largePictures(($arguments[1] ?? '') === 'strict'),
        'given-up' => givenUp(),
        'made-up' => madeUp((int) argument($arguments, 1), argument($arguments, 2)),
        'memory' => memory(),
        'due' => due(),
        'progress' => progress(),
        'no-mail' => noMail(),
        'lockout' => lockout(),
        default => throw new RuntimeException("Unknown scenario {$scenario}"),
    };
}

WP_CLI::add_command('iim-e2e', scenario(...));
