<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
 * End-to-end environment only: lets WordPress download media from the fake store container (reachable as
 * <source>-fake), whose address is private (WordPress refuses private hosts by default), and registers the
 * suite's checks as `wp iim-e2e <scenario>`.
 */

const IIM_E2E_FAKE_HOST_SUFFIX = '-fake';
const IIM_E2E_CHECKS = WP_PLUGIN_DIR . '/wp-woo-idempotent-importer/tests/e2e/assert.php';

const IIM_E2E_MAIL_COUNT = 'iim_e2e_mail_sent';

add_filter('http_request_host_is_external', static fn(bool $external, string $host): bool => $external || str_ends_with($host, IIM_E2E_FAKE_HOST_SUFFIX), 10, 2);

// Counts every email that gets as far as the mailer (the importer's quiet writes must never get there).
add_action('phpmailer_init', static function (): void {
    $sent = get_option(IIM_E2E_MAIL_COUNT, 0);
    update_option(IIM_E2E_MAIL_COUNT, (is_numeric($sent) ? (int) $sent : 0) + 1, false);
});

// Counts every FluentCRM contact, list and tag event (they start automations and email sequences, which a mirror
// must never do), and every FluentBoards board and task event (they notify members and log activity).
const IIM_E2E_FLUENT_EVENTS = 'iim_e2e_fluent_events';
foreach ([
    'fluent_crm/contact_created', 'fluent_crm/contact_updated', 'fluent_crm/contact_added_to_lists', 'fluent_crm/contact_added_to_tags', 'fluent_crm/contact_removed_from_lists', 'fluent_crm/contact_custom_data_updated', 'fluent_crm/company_created',
    'fluent_boards/board_created', 'fluent_boards/task_created', 'fluent_boards/task_closed', 'fluent_boards/contact_added_to_task', 'fluent_boards/board_member_added', 'fluent_boards/task_assignee_added',
] as $iimE2eEvent) {
    add_action($iimE2eEvent, static function (): void {
        $count = get_option(IIM_E2E_FLUENT_EVENTS, 0);
        update_option(IIM_E2E_FLUENT_EVENTS, (is_numeric($count) ? (int) $count : 0) + 1, false);
    });
}

// For a memory measurement (E2E_LARGE), the memory in use at every page read from the store and at the end; the suite's own
// commands (wp iim-e2e …) are not what is measured.
const IIM_E2E_MEMORY = '/state/memory';
const IIM_E2E_DIE = '/state/die';
/** The list or query of the sources that a large store can be of: Ecwid, QuickBooks, FreshBooks, Magento. */
const IIM_E2E_API_PATH = '#/(?:api/v3/\d+|v3/company/\d+|accounting/account/\w+/\w+|rest/\w+/V1)/(.+)$#';
const IIM_E2E_ORDERS = '#^(?:orders|invoices)\b|^query\?.*FROM Invoice #';
/** The proof that a step which dies is made up for: the process dies here as it would on a real site, each time in the next of the ways listed. */
function iim_e2e_die(): void
{
    $ways = file(IIM_E2E_DIE, FILE_IGNORE_NEW_LINES) ?: [];
    $way = array_shift($ways);
    unlink(IIM_E2E_DIE);
    if ($ways !== []) {
        file_put_contents(IIM_E2E_DIE, implode("\n", $ways) . "\n");
    }
    file_put_contents('/state/died', "{$way}\n", FILE_APPEND);
    if ($way === 'kill') { // as a host does that is out of memory itself: PHP gets to do nothing more
        posix_kill((int) getmypid(), 9);
    }
    $held = [];
    $end = microtime(true) + 600;
    while (microtime(true) < $end) { // until PHP's limit of time or memory ends it, long before that
        if ($way === 'memory') {
            $held[] = str_repeat('x', 1048576);
        }
    }
}
$iimE2eCommand = $_SERVER['argv'] ?? [];
if (is_file(IIM_E2E_MEMORY) && !(is_array($iimE2eCommand) && in_array('iim-e2e', $iimE2eCommand, true))) {
    $iimE2eSample = static function (string $page): void {
        file_put_contents(IIM_E2E_MEMORY, memory_get_usage() . ' ' . memory_get_peak_usage() . " {$page}\n", FILE_APPEND);
        foreach (glob('/state/probe.php') ?: [] as $probe) {
            include $probe;
        }
    };
    add_action('http_api_debug', static function (mixed $response, string $context, string $class, array $request, string $url) use ($iimE2eSample): void {
        if (preg_match(IIM_E2E_API_PATH, $url, $parts) === 1) {
            $page = rawurldecode($parts[1]);
            $iimE2eSample($page);
            if (is_file(IIM_E2E_DIE) && preg_match(IIM_E2E_ORDERS, $page) === 1) {
                iim_e2e_die();
            }
        }
    }, 10, 5);
    add_action('shutdown', static fn() => $iimE2eSample('end'));
}

// The web server of a scheduled import (E2E_SCHEDULED) is a strict host's: no picture gets more memory than WordPress's own
// limit there (wp-config-extra.php). The filter alone wouldn't do: WordPress raises PHP's limit to its own whatever that says.
if (PHP_SAPI === 'cli-server') {
    add_filter('image_memory_limit', static fn(): string => trim((string) file_get_contents('/state/picture-memory')), PHP_INT_MAX);
}

if (defined('WP_CLI') && constant('WP_CLI') === true) {
    add_action('plugins_loaded', static function (): void {
        require IIM_E2E_CHECKS;
    }, 20);
}
