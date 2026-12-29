#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# End-to-end suite: a real WordPress + WooCommerce (HPOS) + MariaDB, importing from fake stores of every
# built source (SOURCES, in import order; the same list as SOURCES in assert.php) that serve the recorded
# fixtures. For each source it proves the import, that an unchanged re-run writes nothing (content tables
# byte-identical), that changes and deletions land; that one source's runs never touch another's mirror;
# and Shopify and Square webhook authentication. Everything it creates is removed on exit.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
PREFIX="iim-e2e-$$"
DB="${PREFIX}-db"
FAKE="${PREFIX}-fake"
WP_VOLUME="${PREFIX}-wp"
STATE_DIR="$(mktemp -d)"
DB_IMAGE="docker.io/library/mariadb@sha256:a106fece95d9c406df814614fb6c7922df0687a04b38810c794223e12758eca0"   # 11.4
WP_IMAGE="docker.io/library/wordpress@sha256:50ab25a2d8495c847057edad73787e26b8246c984d238090efe0cc001e93897c" # cli-php8.3
PHP_IMAGE="docker.io/library/php@sha256:cc6198488c02913c0d13f530f3033180d5754c4da03f232d79432483f418add3"       # 8.4-cli
WORDPRESS_VERSION=7.2
WOOCOMMERCE_VERSION=11.4.1
PLUGIN_SLUG="wp-woo-idempotent-importer"
PLUGIN_PATH="/var/www/html/wp-content/plugins/$PLUGIN_SLUG"
DB_READY_ATTEMPTS=120
DB_READY_INTERVAL=1
# WordPress's own limit for work in the background (WP_MAX_MEMORY_LIMIT), so what a site has without setting anything.
PHP_MEMORY=256M
ALL_SOURCES=(shopify etsy square_online bigcommerce squarespace wix magento lightspeed ecwid webflow hubspot salesforce pipedrive zoho freshbooks wave quickbooks_online)
# What changes between each source's two fake store states.
declare -A CHANGES=(
    [shopify]="updates, a new order, a deletion and a completed draft"
    [etsy]="a price, a removed listing, a refund, a new receipt and review"
    [square_online]="a price, a deleted item, a refund, a return, an exchange, a new order and customer, and an order WooCommerce Square pushed"
    [bigcommerce]="a price, a deleted product, a refund, a new order, customer, post and review, and a gift certificate spent"
    [squarespace]="a price, a deleted product, a refund, a new order and customer"
    [wix]="a price, a deleted product, a refund, a new order, contact and post"
    [magento]="a price, a deleted product, a refund, a new order, customer and page"
    [lightspeed]="a price, a deleted product, a credit note, a new order, customer, article and review"
    [ecwid]="a price, a deleted product, a refund, a new order, a new customer in a group and a review"
    [webflow]="a price, a refunded order, a new order and customer, a new post and a removed redirect"
    [hubspot]="a custom property and a company field, a contact leaving and one joining a segment, a new contact with a note, a price, a product now billed monthly, a new order, a new pipeline stage, a won deal, a new deal and a completed task"
    [salesforce]="a custom account field, a new lead in a campaign with a note, a changed note, a price, a new draft order, a won and a new opportunity, a completed task and a new one"
    [pipedrive]="a removed label, a person leaving and one joining a filter, a custom organization field, a changed note, a price, a deleted stage, a won deal and an activity done"
    [zoho]="a custom account field, a new lead in a campaign with a note, a changed note, a price, a new sales order, a won deal and a completed task"
    [freshbooks]="a price and stock count, a changed phone, a new client and organization, a payment settling an invoice, a disputed invoice, and a credit note applied to a new invoice"
    [wave]="a price, a changed phone, a payment settling a guest invoice, and a new partly paid invoice"
    [quickbooks_online]="a price and quantity on hand, a changed phone, a payment settling an invoice with a credit memo, and a refund receipt"
)
# E2E_SOURCES (space-separated) runs only those sources, in the order above, for a quicker check while developing
# one; the full suite (the default, and CI) runs them all, each beside the mirrors of the ones before it.
# E2E_LARGE="[<source>] <products> <customers> <orders>" instead imports one generated store with that many copies of
# each and prints the memory in use at every page read: of Ecwid, or of the source named (LARGE_SOURCES, those whose
# readers keep whole lists for as long as a run takes; tests/Support/Large*.php). E2E_MEMORY sets PHP's limit.
# E2E_PROBE=<file> is PHP to load at each of those reads, to look into the process; what it writes to /state/probe.out is printed.
# With E2E_SCHEDULED=1 the first import is a scheduled one, carried by WordPress's cron (see scheduled below).
PHP_MEMORY="${E2E_MEMORY:-$PHP_MEMORY}"
LARGE_SOURCES=" ecwid quickbooks_online freshbooks magento "
LARGE_SOURCE=ecwid
if [ -n "${E2E_LARGE:-}" ]; then
    case "$E2E_LARGE" in
        [a-z]*) LARGE_SOURCE="${E2E_LARGE%% *}" E2E_LARGE="${E2E_LARGE#* }" ;;
    esac
    [[ "$LARGE_SOURCES" == *" $LARGE_SOURCE "* ]] || { echo "there is no large store of $LARGE_SOURCE" >&2; exit 2; }
    E2E_SOURCES="$LARGE_SOURCE"
fi
SOURCES=()
for source in "${ALL_SOURCES[@]}"; do
    if [ -z "${E2E_SOURCES:-}" ] || [[ " ${E2E_SOURCES} " == *" ${source} "* ]]; then
        SOURCES+=("$source")
    fi
done
# FluentCRM (free, GPL), the WordPress home of CRM data, at the version the importer is analysed against.
FLUENTCRM_VERSION=3.2.6
# FluentBoards (free, GPL, by the FluentCRM team), the WordPress home of CRM pipelines, deals and tasks, likewise.
FLUENTBOARDS_VERSION=2.2.2
# The free plugins the importer writes into besides our own companions, installed with them (E2E_COMPANIONS=1).
SCF_VERSION=6.9.14
SHIPMENT_TRACKING_VERSION=4.1.1
FLEXIBLE_SHIPPING_VERSION=6.13.13
WISHLIST_VERSION=4.22.0
CART_RECOVERY_VERSION=2.2.4
POLYLANG_VERSION=3.9.3

# Optional: keep the image/container store somewhere else (e.g. local disk when $HOME is on NFS).
if [ -n "${E2E_PODMAN_ROOT:-}" ]; then
    mkdir -p "$E2E_PODMAN_ROOT"
    podman() { command podman --root "$E2E_PODMAN_ROOT/root" --runroot "$E2E_PODMAN_ROOT/run" "$@"; }
fi
# Every container but the database's joins the database's network: they reach each other on 127.0.0.1, under the names
# in one hosts file. That needs no name server, which a build runner's podman may not have.
# Without cgroups of their own they stay under the memory cap of whoever started the suite.
joined() { podman run --cgroups=disabled --network "container:$DB" -v "$STATE_DIR/hosts:/etc/hosts:ro" "$@"; }

cleanup() {
    local status=$?
    if [ "$status" -ne 0 ]; then
        echo "== Fatal errors so far"
        cat "$STATE_DIR/fatals" 2>/dev/null || true
        echo "== Importer log (WooCommerce → Status → Logs)"
        podman run --cgroups=disabled --network none --rm --entrypoint sh -v "$WP_VOLUME:/var/www/html" "$WP_IMAGE" -c 'cat /var/www/html/wp-content/uploads/wc-logs/idempotent-import-*.log 2>/dev/null || true' || true
    fi
    podman rm -f "$FAKE" "${PREFIX}-web" >/dev/null 2>&1 || true # it uses the database's network, so it goes first
    podman rm -f "$DB" >/dev/null 2>&1 || true
    podman volume rm -f "$WP_VOLUME" >/dev/null 2>&1 || true
    rm -rf "$STATE_DIR"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

# Every container of $WP_IMAGE names its --entrypoint: the image's own script first runs `wp help <command>` with all
# plugins loaded, which takes time, and more memory than PHP's default allows.

# WP-CLI as www-data. The plugin is mounted only once WordPress has created wp-content itself (a bind
# mount would otherwise create its parent directories as root).
PLUGIN_MOUNT=()
# --context=cli: `wp plugin` commands otherwise load an admin page, where a plugin just installed (WooCommerce, Polylang)
# may redirect to its setup screen and end the command silently, with exit 0.
wp() {
    echo "$(date -u +%s) $*" >> "$STATE_DIR/steps"
    php_in_wp /usr/local/bin/wp --context=cli "$@"
}
php_in_wp() { php_container --rm -i "$WP_IMAGE" "$@"; }
# The same, left running under a name, and started by a shell: Linux ignores a kill that a container's first process sends
# itself, and a step must be able to die of one (E2E_DIE).
php_in_wp_as() {
    local name="$1"
    shift
    PHP_ENTRYPOINT=/bin/sh php_container -d --name "$name" "$WP_IMAGE" -c 'php "$@"; exit $?' sh "$@"
}
# podman's options, the image, and PHP's arguments.
php_container() {
    local options=()
    while [ "$1" != "$WP_IMAGE" ]; do options+=("$1"); shift; done
    shift
    joined "${options[@]}" --user 33:33 \
        -v "$WP_VOLUME:/var/www/html" \
        "${PLUGIN_MOUNT[@]}" \
        -v "$STATE_DIR:/state" \
        -v "$STATE_DIR/php.ini:/usr/local/etc/php/conf.d/zz-e2e.ini:ro" \
        --entrypoint "${PHP_ENTRYPOINT:-php}" "$WP_IMAGE" "$@"
}

# MariaDB's image first runs a socket-only server to initialise, so readiness is a TCP ping: it only
# answers once the real server is listening for WordPress.
wait_for_db() {
    for _ in $(seq "$DB_READY_ATTEMPTS"); do
        podman exec "$DB" mariadb-admin ping -h 127.0.0.1 --protocol=tcp -uwp -pwp --silent >/dev/null 2>&1 && return 0
        sleep "$DB_READY_INTERVAL"
    done
    echo "MariaDB never became ready" >&2
    return 1
}

# Which fixture state (v1, v2) a source's fake store serves.
source_state() {
    echo "$2" > "$STATE_DIR/$1-state"
    echo "== $1 store state: $2"
}

# One check. A failed one is noted and the suite goes on, so that one run shows every fault; it fails at the end.
FAILED=()
proven() {
    wp iim-e2e "$@" || FAILED+=("$*")
}

# One source, imported beside the mirrors of the sources before it (tests/e2e/checks/<source>.php): the
# first full import, full and incremental re-runs of the unchanged store that must write nothing, then the
# changed store ($2 says what changed) and a re-run of it that must write nothing.
import_source() {
    local source="$1" changes="$2"
    echo "== $source: first full import"
    wp iim-e2e configure "$source"
    wp idempotent-import run --full
    proven state "$source" v1

    echo "== $source unchanged: full and incremental re-runs must write nothing"
    wp iim-e2e checksum "/state/checksum-$source-v1"
    wp idempotent-import run --full
    proven zero-writes "/state/checksum-$source-v1"
    wp idempotent-import run
    proven zero-writes "/state/checksum-$source-v1"

    source_state "$source" v2
    echo "== $source changed: $changes"
    wp idempotent-import run --full
    proven state "$source" v2
    wp iim-e2e checksum "/state/checksum-$source-v2"
    wp idempotent-import run --full
    proven zero-writes "/state/checksum-$source-v2"
    proven no-mail
}

# A run of the generated store, with what it used.
measured() {
    : > "$STATE_DIR/memory"
    chmod 0666 "$STATE_DIR/memory"
    # Noted, not fatal: a run that died of its memory limit still shows how it got there.
    time wp idempotent-import run "$@" || FAILED+=("run $*")
    mv "$STATE_DIR/memory" "$STATE_DIR/measured"
    proven memory
    [ -z "${E2E_PROBE:-}" ] || cat "$STATE_DIR/probe.out"
}

# The first import as a site makes it: the recurring run comes due, and wp-cron.php, requested from a web server once a
# minute, carries it from step to step. The server has the limits of a strict web host: PHP may not raise its time limit,
# nor its memory limit above E2E_PICTURE_MEMORY (WP_MAX_MEMORY_LIMIT, wp-config-extra.php): WordPress's own 256 MB, in which
# a photo of 12 megapixels fits (as it does in 192 MB), or 128 MB, in which it doesn't and is kept as it came. A step
# itself holds 24 to 30 MB; such a photo needs about 136 MB more.
# Steps die as they read the orders, in each of the ways of E2E_DIE in turn (mu-plugin.php), and must be made up for:
# at PHP's memory limit, at its time limit, and killed from outside. With more than
# six, the orders must be given up: after five steps in a row that saved nothing, and one before them that had.
CRON_MEMORY=128M
CRON_SECONDS=30
PICTURE_MEMORY="${E2E_PICTURE_MEMORY:-256M}"
CRON_PORT=8081
WEB="${PREFIX}-web"
EXPECTED_FATALS=0
read -ra DIE <<< "${E2E_DIE:-memory time kill}"
# One request of wp-cron.php, waited for: it answers before it works, and PHP's server takes one request at a time.
cron_call() {
    php_in_wp_as "$WEB" -d "memory_limit=$CRON_MEMORY" -d "max_execution_time=$CRON_SECONDS" -d disable_functions=set_time_limit \
        -S "127.0.0.1:$CRON_PORT" -t /var/www/html >/dev/null
    podman exec "$WEB" php -d default_socket_timeout=300 -r '
        $url = "http://127.0.0.1:" . $argv[1];
        for ($try = 0; $try < 50 && @file_get_contents("$url/license.txt") === false; ++$try) { usleep(100000); }
        file_get_contents("$url/wp-cron.php");
        exit(file_get_contents("$url/license.txt") === false ? 1 : 0);' "$CRON_PORT" || echo "call $1: the server died"
    podman rm -f "$WEB" >/dev/null 2>&1 || true
}
gives_up() { [ "${#DIE[@]}" -gt 6 ]; }
scheduled() {
    local calls="$1" finished=0 call started way died
    # Made here, for the web server's user to write to.
    : > "$STATE_DIR/memory"
    : > "$STATE_DIR/died"
    chmod 0666 "$STATE_DIR/memory" "$STATE_DIR/died"
    printf '%s\n' "${DIE[@]}" > "$STATE_DIR/die"
    echo "$PICTURE_MEMORY" > "$STATE_DIR/picture-memory"
    wp iim-e2e due
    for call in $(seq "$calls"); do
        started=$SECONDS
        echo "$(date -u +%s) wp-cron.php, call $call" >> "$STATE_DIR/steps"
        cron_call "$call"
        echo "call $call took $((SECONDS - started)) s"
        if wp iim-e2e progress; then
            finished=1
            break
        fi
        sleep $((started + 60 > SECONDS ? started + 60 - SECONDS : 0))
    done
    [ "$finished" = 1 ] || FAILED+=("the scheduled run had not ended after $calls calls of wp-cron.php")
    rm -f "$STATE_DIR/die"
    mapfile -t died < "$STATE_DIR/died"
    echo "died: ${died[*]}"
    if gives_up; then
        [ "${#died[@]}" -eq 5 ] || [ "${#died[@]}" -eq 6 ] || FAILED+=("the orders were given up after ${#died[@]} dead steps")
    else
        [ "${died[*]}" = "${DIE[*]}" ] || FAILED+=("not every step died that should")
    fi
    # The deaths meant to happen, and no others: PHP notes those at its own limits.
    for way in "${died[@]}"; do [ "$way" = kill ] || EXPECTED_FATALS=$((EXPECTED_FATALS + 1)); done
    mv "$STATE_DIR/memory" "$STATE_DIR/measured"
    proven memory
}

import_large() {
    local products customers orders
    read -r products customers orders <<< "$E2E_LARGE"
    echo "$products $customers $orders" > "$STATE_DIR/large"
    wp iim-e2e configure "$LARGE_SOURCE"
    echo "== large $LARGE_SOURCE store ($products products, $customers customers, $orders orders): first full import"
    if [ "${E2E_SCHEDULED:-0}" = "1" ]; then
        # Enough for a minute a call: the start and the end, the five minutes a dead step is waited for, and the objects.
        scheduled $((30 + 6 * ${#DIE[@]} + (products + customers + orders) / 40))
    else
        measured --full
    fi
    if [ "${E2E_SCHEDULED:-0}" = "1" ] && gives_up; then
        proven given-up
        measured --full
        proven made-up "$orders" "$LARGE_SOURCE"
    else
        proven large "$products" "$customers" "$orders" "$LARGE_SOURCE"
    fi
    if [ "${E2E_SCHEDULED:-0}" = "1" ] && [ "$PICTURE_MEMORY" != "256M" ]; then proven large-pictures strict; else proven large-pictures; fi
    echo "== large store unchanged: a full re-run must write nothing"
    wp iim-e2e checksum /state/checksum-large
    measured --full
    proven zero-writes /state/checksum-large
    proven no-mail
}

podman volume create "$WP_VOLUME" >/dev/null
chmod 0777 "$STATE_DIR"
echo "${SOURCES[*]}" > "$STATE_DIR/sources"
cp "$ROOT/tests/e2e/watch.php" "$STATE_DIR/watch.php"
[ -z "${E2E_PROBE:-}" ] || cp "$E2E_PROBE" "$STATE_DIR/probe.php"
# For the processes wp starts too, which a -d would not reach.
printf 'memory_limit=%s\nauto_prepend_file=/state/watch.php\n' "$PHP_MEMORY" > "$STATE_DIR/php.ini"
printf '127.0.0.1 %s\n' localhost db square_stored_value-fake > "$STATE_DIR/hosts"
source_state square_stored_value v1
for source in "${SOURCES[@]}"; do
    source_state "$source" v1
    echo "127.0.0.1 $source-fake" >> "$STATE_DIR/hosts"
done
# E2E_NETWORK=host where podman can't make a network of its own (no /dev/net/tun): the ports below are then the host's.
podman run -d --cgroups=disabled --name "$DB" ${E2E_NETWORK:+--network "$E2E_NETWORK"} \
    -e MARIADB_DATABASE=wp -e MARIADB_USER=wp -e MARIADB_PASSWORD=wp -e MARIADB_RANDOM_ROOT_PASSWORD=1 \
    "$DB_IMAGE" --bind-address=127.0.0.1 >/dev/null
joined -d --name "$FAKE" \
    -v "$ROOT:/app:ro" -v "${E2E_VENDOR:-$ROOT/vendor}:/app/vendor:ro" -v "$STATE_DIR:/state" \
    "$PHP_IMAGE" php -S 127.0.0.1:8080 /app/tests/e2e/fake-store.php >/dev/null

joined --rm --user 0:0 --entrypoint chown -v "$WP_VOLUME:/var/www/html" "$WP_IMAGE" -R 33:33 /var/www/html
wp core download --version="$WORDPRESS_VERSION" --quiet
PLUGIN_MOUNT=(-v "$ROOT:$PLUGIN_PATH:ro")
[ -z "${E2E_VENDOR:-}" ] || PLUGIN_MOUNT+=(-v "$E2E_VENDOR:$PLUGIN_PATH/vendor:ro")
wp config create --dbname=wp --dbuser=wp --dbpass=wp --dbhost=db --skip-check --extra-php < "$ROOT/tests/e2e/wp-config-extra.php"
wait_for_db
wp eval 'if (gethostbyname("db") !== "127.0.0.1") { fwrite(STDERR, "the containers do not know the name db\n"); exit(1); }' --skip-wordpress
wp core install --url=http://localhost --title=E2E --admin_user=e2e --admin_email=e2e@example.com --skip-email --quiet
wp plugin install woocommerce --version="$WOOCOMMERCE_VERSION" --activate --quiet
wp plugin install fluent-crm --version="$FLUENTCRM_VERSION" --activate
wp plugin install fluent-boards --version="$FLUENTBOARDS_VERSION" --activate
# A plugin can be "active" and still not load (a fatal on boot, a version it refuses): fail here, with what
# WordPress says, rather than at the first CRM source.
wp core version --extra
wp plugin list --fields=name,status,version
wp eval 'if (!defined("FLUENTCRM") || !defined("FLUENT_BOARDS")) { fwrite(STDERR, "FluentCRM or FluentBoards is active but did not load\n"); exit(1); }'
joined --rm --user 33:33 --entrypoint sh -v "$WP_VOLUME:/var/www/html" -v "$ROOT:/src:ro" "$WP_IMAGE" \
    -c 'mkdir -p /var/www/html/wp-content/mu-plugins && cp /src/tests/e2e/mu-plugin.php /var/www/html/wp-content/mu-plugins/iim-e2e.php'

# E2E_COMPANIONS=1: the companion plugins (companions.txt), each at its pinned commit and active before the
# imports, so every source writes into them instead of keeping meta. Without it, the suite proves the importer
# alone. They need no Composer packages at run time, so a PSR-4 autoloader for src/ stands in for vendor/.
if [ "${E2E_COMPANIONS:-0}" = "1" ]; then
    # The languages the fixtures' translations are in; the first is the site's own.
    wp plugin install polylang --version="$POLYLANG_VERSION" --activate
    wp eval-file - <<'PHP'
<?php
foreach (["en_CA", "fr_CA"] as $locale) {
    $made = PLL()->model->languages->add(["locale" => $locale]);
    if (is_wp_error($made)) {
        fwrite(STDERR, $locale . ": " . $made->get_error_message() . "\n");
        exit(1);
    }
}
PHP
    wp eval 'if (pll_languages_list() !== ["en", "fr"] || pll_default_language() !== "en") { fwrite(STDERR, "Polylang has not the languages it was given\n"); exit(1); }'
    COMPANIONS_DIR="$STATE_DIR/companions"
    mkdir -p "$COMPANIONS_DIR"
    # Read on fd 3: wp() runs `podman run -i`, which would swallow the rest of the list from stdin.
    while read -r -u 3 repo sha namespace; do
        case "$repo" in ''|'#'*) continue ;; esac
        echo "== companion $repo @ ${sha:0:7}"
        mkdir -p "$COMPANIONS_DIR/$repo/vendor"
        # E2E_COMPANIONS_FROM: the folder with their checkouts, read as they stand, which must be the pinned commit.
        if [ -n "${E2E_COMPANIONS_FROM:-}" ]; then
            checkout="$E2E_COMPANIONS_FROM/$repo"
            if [ "$(git -C "$checkout" rev-parse HEAD)" != "$sha" ] || [ -n "$(git -C "$checkout" --no-optional-locks status --porcelain)" ]; then
                echo "$checkout is not at $sha, or has uncommitted changes" >&2
                exit 1
            fi
        else
            checkout="$COMPANIONS_DIR/$repo/checkout"
            git init -q "$checkout"
            git -C "$checkout" fetch -q --depth 1 "https://github.com/JamesonRGrieve/$repo.git" "$sha"
            git -C "$checkout" checkout -q FETCH_HEAD
        fi
        mkdir -p "$checkout/vendor"
        cat > "$COMPANIONS_DIR/$repo/vendor/autoload.php" <<PHP
<?php
spl_autoload_register(static function (string \$class): void {
    \$prefix = '${namespace}\\\\';
    if (str_starts_with(\$class, \$prefix)) {
        \$file = dirname(__DIR__) . "/src/" . str_replace("\\\\", "/", substr(\$class, strlen(\$prefix))) . ".php";
        if (is_file(\$file)) {
            require \$file;
        }
    }
});
PHP
        PLUGIN_MOUNT+=(-v "$checkout:/var/www/html/wp-content/plugins/$repo:ro" -v "$COMPANIONS_DIR/$repo/vendor:/var/www/html/wp-content/plugins/$repo/vendor:ro")
        wp plugin activate "$repo"
    done 3< "$ROOT/tests/e2e/companions.txt"
    wp plugin install secure-custom-fields --version="$SCF_VERSION" --activate
    wp plugin install woo-advanced-shipment-tracking --version="$SHIPMENT_TRACKING_VERSION" --activate
    wp plugin install flexible-shipping --version="$FLEXIBLE_SHIPPING_VERSION" --activate
    wp plugin install yith-woocommerce-wishlist --version="$WISHLIST_VERSION" --activate
    wp plugin install woo-cart-abandonment-recovery --version="$CART_RECOVERY_VERSION" --activate
    wp eval-file - <<'PHP'
<?php
foreach (["acf_update_field_group", "ast_get_tracking_items"] as $function) {
    if (!function_exists($function)) {
        fwrite(STDERR, "{$function}() did not load\n");
        exit(1);
    }
}
PHP
    wp plugin list --fields=name,status,version
    wp eval-file - <<'PHP'
<?php
$classes = [
    "WooCatalogMode\\Wp\\Plugin",
    "WooReturns\\Wp\\Returns",
    "WooDiscountRules\\Wp\\Rules",
    "WooStockLocations\\Wp\\StockLocations",
    "WooBundles\\Wp\\Bundles",
    "WooB2bCompanies\\Wp\\Store",
    "WooPreOrders\\Wp\\Plugin",
    "WooProductOptions\\Wp\\ProductOptions",
    "WooCompositeProducts\\Wp\\Composites",
    "WooSellingPlans\\Wp\\Plans",
    "WooPolylang\\Wp\\Translations",
    "Quotes\\Wp\\Quotes",
];
foreach ($classes as $class) {
    if (!class_exists($class)) {
        fwrite(STDERR, "companion class {$class} did not load\n");
        exit(1);
    }
}
PHP
    # The stubs the importer is analysed with, against the plugins just installed.
    joined --rm --entrypoint php -v "$ROOT:/app:ro" -v "${E2E_VENDOR:-$ROOT/vendor}:/app/vendor:ro" -v "$STATE_DIR:/state" \
        "$PHP_IMAGE" -d memory_limit=512M /app/tests/e2e/stubs.php /state/stubs.json
    wp eval-file --use-include "$PLUGIN_PATH/tests/e2e/stubs.php" php://stdin < "$STATE_DIR/stubs.json"
fi
wp plugin activate "$PLUGIN_SLUG"

[ -z "${E2E_LARGE:-}" ] || { import_large; SOURCES=(); }
for source in "${SOURCES[@]}"; do
    import_source "$source" "${CHANGES[$source]}"
    case "$source" in
        shopify) echo "== Shopify webhooks"; proven webhook ;;
        square_online) echo "== Square webhooks"; proven square-webhook ;;
    esac
done

if [ -z "${E2E_LARGE:-}" ]; then
    echo "== Lockout safety: a rate-limited source pauses the run; rejected credentials stop it and hold scheduled runs"
    proven lockout
fi

echo "== Plugin errors and warnings logged by WordPress"
joined --rm --entrypoint sh -v "$WP_VOLUME:/var/www/html" "$WP_IMAGE" -c 'cat /var/www/html/wp-content/debug.log 2>/dev/null || true' | tee "$STATE_DIR/debug.log"
echo "== Fatal errors, each with the wp command that was running"
cat "$STATE_DIR/fatals" 2>/dev/null || true
grep -F 'PHP Fatal error' "$STATE_DIR/debug.log" | sed -E 's/^\[([^]]+)\].*/\1/' | sort -u | while read -r moment; do
    echo "$moment: wp $(awk -v at="$(date -ud "$moment" +%s)" '$1 <= at { $1 = ""; last = $0 } END { print last }' "$STATE_DIR/steps")"
done || true
for fatals in "$(wc -l < <(grep -F ' limit ' "$STATE_DIR/fatals" 2>/dev/null))" "$(grep -cF 'PHP Fatal error' "$STATE_DIR/debug.log" || true)"; do
    [ "$fatals" -eq "${EXPECTED_FATALS:-0}" ] || FAILED+=("$fatals PHP processes died of a fatal error, not ${EXPECTED_FATALS:-0}")
done
if [ "${#FAILED[@]}" -gt 0 ]; then
    printf 'E2E FAILED: %s\n' "${FAILED[@]}"
    exit 1
fi
echo "E2E PASSED"
