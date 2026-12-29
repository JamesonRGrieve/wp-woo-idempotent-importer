<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
# Coverage: Square Online (Square API) → WordPress + WooCommerce + WooCommerce Square

The single source of truth for what the Square Online adapter mirrors. Square Online stores its catalog,
stock, customers and orders in the seller's Square account, so the adapter reads the Square API (version
2026-09-16, the pinned spec in `tools/SpecCache.php`). Every seller-owned entity of that API that a
Square Online store uses is listed. **Mirrored** means the importer writes it into a native WordPress /
WooCommerce home; fields with no native home are kept on the object as `_mirror_<field>` meta. **Gap**
means WordPress + WooCommerce (+ WooCommerce Square) have no schema for it, or Square doesn't expose it.
Gaps are decisions for the operator, tracked on the Deck card.

Access: a Square personal access token (or an OAuth access token the seller issued) with the read
scopes `MERCHANT_PROFILE_READ ITEMS_READ INVENTORY_READ CUSTOMERS_READ ORDERS_READ SUBSCRIPTIONS_READ ONLINE_STORE_SITE_READ`,
sent as a bearer token with `Square-Version: 2026-09-16`. Square webhooks (signed with the subscription's
signature key over the notification URL and body, checked in constant time) re-read the order a
`order.*`, `payment.*` or `refund.*` event names, as an order and as a return, and the customer a
`customer.*` event names; scheduled runs keep everything else current. Catalog and stock events name no
single item, so they wait for the next run. Every kind is incremental: categories and
items by catalog `begin_time` (deleted objects included, so their copies are retired rather than
re-created), stock by the counts changed since the last run (their items are re-read), customers and
orders by `updated_at`. Full runs retire the copies of anything Square no longer has. Square publishes no
fixed request rate, so requests aren't paced; a 429 or server error is retried with exponential backoff
and then pauses the run (README, "How it stays idempotent", for pauses and the credential hold).

"The main location" is the seller's `main_location_id` (else its first active location): the location
whose prices, stock and presence the products mirror.

## Mirrored

| Square | WordPress / WooCommerce home | Notes |
|---|---|---|
| Seller business name and currency | `blogname`, `woocommerce_currency` (opt-in store settings) | |
| Main location email, timezone and address | `woocommerce_email_from_address`, `timezone_string`, store address (opt-in) | Address lines 2 and 3 share address 2. Square has no store-wide weight unit or tax display setting; those are left as they are. |
| Main location return policy | A page | |
| Main location phone, website, description, logo, social handles, hours, coordinates, MCC, type; every location (id, name, status); language; Square Online sites (title, domain, published) | Shop meta | No native WooCommerce field. |
| Catalog categories (every type) | `product_cat` terms | Square Online permalink as the slug, first image as the thumbnail, SEO title and description. Parent, type, top-level flag, online visibility and channels are meta. |
| Catalog items (regular, food and beverage, digital) | Products | Archived items, and items not present at the main location, are kept private; the rest publish. Description HTML as Square stores it. Square Online permalink as the slug, SEO title and description. Digital items are virtual. Square has no item creation time, so a product is dated when it is first mirrored. |
| Item variations | Simple product (one variation, no options) or variable product with global attributes and variations | A variation is identified by its Square id (stable across edits), the same id an order line names. Told apart by item option values (option display name → value), or by name ("Variation") when the item has no item options. SKU, UPC as GTIN, taxable. |
| Variation price | Regular price | The main location's price override wins. |
| Inventory (in-stock count at the main location) | Stock quantity, managed when Square tracks it | Sold out at the main location counts as zero, as Square says to treat it. Untracked variations are always in stock. |
| Inventory at every location | wp-woo-stock-locations: the stock at each location (its key is the Square location id, lowercased), with the main location the one that sells online and the others shown on product pages | Only when a tracked variation has stock away from the main location. The store's own locations are kept. Without the companion the levels are `_mirror_location_stock` meta and the run warns. |
| Item and variation images | Media library, featured image + gallery (item order); variation image | Caption as alt text. |
| Item modifier lists, tax ids, channels, label colour, abbreviation, buyer-facing name, reporting category, food and beverage details, location presence, custom attribute values; each variation's location overrides, inventory alert, sellable/stockable, vendor information | Product meta | No native WooCommerce field. |
| Modifier lists | Product options (wp-woo-product-options) | Asked for on the product page and priced in the cart through the wp-woo-product-options companion; without it they are `_mirror_product_options` meta and the run warns. One choice when at most one may be picked, else checkboxes; text modifiers with their longest length; required or not; in the item's order. Modifiers hidden online or sold out at the main location are left out, and that location's price wins. Other limits on how many are picked, and picking one several times, are warned. Preselected modifiers and modifiers nested under another are meta. A change to a list alone reaches its items at the next full run, since Square reports the list as changed and not the items. |
| Old Square Online product URLs (`ecom_uri`) | 301 redirects to the product | Square marks `ecom_uri` deprecated; items without one get no redirect. |
| Customers | WooCommerce customers (`square-<customer id>`) | Name, email, phone, note, creation time; the one address as billing and shipping, with the company. Nickname, birthday, reference id, groups, segments, tax ids, email preference and creation source are meta. Passwords are never available; customers reset theirs at cutover. |
| Customer groups | wp-woo-b2b-companies: the group of a customer who is in only one | The companion gives a customer one group. For a customer in several none is picked, and their names are meta. Square's groups have no prices of their own; its pricing rules for a group are listed below. A renamed group reaches the shop with the next full run. Without the companion the group is `_mirror_b2b_group` user meta and the run warns. |
| Orders (open, completed, canceled) at every location | WooCommerce orders (HPOS-safe), Square's totals | Number shown as `#<order id>`. Open and unpaid → pending, open and paid → processing, completed → completed, canceled → cancelled, fully refunded → refunded. |
| Order line items | Line items with their own taxes | Linked to the product and variation; variation name, modifiers and note as item meta; subtotal before and total after the line's discounts. |
| Order taxes | Tax lines with their rate | Inclusive taxes set "prices include tax". |
| Order discounts (catalog or ad hoc) | Discount total; each discount as order meta | Square discounts aren't codes, so no WooCommerce coupon. |
| Pricing rules (automatic discounts): a fixed-percentage discount on the items, variations or categories of a product set, or on every item; buy X get Y in the form Square documents (a match set of two sets with exact quantities, one of them excluded) | wp-woo-discount-rules: one rule keyed `<rule gid>#rule-0` (percent off those items; the set's minimum quantity; the rule's minimum order subtotal; the discount's maximum amount as a cap; valid from and until in the main location's timezone). A rule for some customer groups has them as segments, which their members have too. For buy X get Y the plugin discounts the cheapest items on offer; Square doesn't say which it takes. Time periods repeated every week or every day are times of the week, from the first day one of them repeats | Without the companion the rule waits in the `idempotent_importer_pending_discount_rules` option and the run warns. A deleted rule's discount rule is trashed. |
| Subscription plans | wp-woo-selling-plans: one plan per plan variation | Offered on the plan's items, the items of its categories, or every item, read again each run. Its last phase gives how often it bills, for how many billings, and the price: one of its own, or the items' less one percentage discount. A free phase before it is the free trial (months count as 30 days, years as 365, with a warning). A plan disabled at the main location is kept but not offered. |
| Subscriptions | wp-woo-selling-plans: contracts, on hold | Customer, plan, items and prices of the order template, schedule, billings so far and next billing date. Square goes on billing them, so an open one is on hold: it never bills here and only the shop can resume it, once it is cancelled in Square. From then on it is WooCommerce's: later changes in Square don't touch it. Square's card isn't readable, so the first renewal here is an invoice the customer pays. Ended ones are kept as history. One that names no item, or has one price for several, is reported as not mirrored. |
| Shipping and delivery service charges | Shipping lines (with their taxes) | A service charge named for shipping or delivery, or for the shipment's shipping type, on an order with a shipment or delivery. |
| Other service charges, tips, cash rounding | Fees | |
| Refunds on the order (approved or pending) | WooCommerce refunds (no money moves, nothing restocked) | |
| Return orders (itemized returns at the counter or online) | A WooCommerce refund on each sale it returns from | The returned lines point at the sale's own line items, with their tax; the return's total (Square's `return_amounts`). A return whose refunds all failed or were rejected returns nothing. If the sale order's own refunds already list the same Square refund, the return refunds its lines at no amount, so the money is counted once. The sale keeps the status Square gives it. Nothing is restocked. |
| The return itself | A completed return on the sale in wp-woo-returns, when it is active | Which lines came back and how many, the refund that settled it, or that it was an exchange. Nothing is restocked. A return the source no longer confirms is cancelled there. One mirrored before the plugin was active is kept there from its next change. |
| No-receipt returns (a return order with no source order) | A return with no original order in wp-woo-returns (operator decision, #11) | Each returned line names the product its variation was mirrored to, or only its name (a custom amount is "Custom amount"), with what was refunded for it; the return keeps Square's total, its currency and the customer if Square has one. Completed when Square refunded it, cancelled when every refund failed. A WooCommerce refund needs an order, so this money is not in WooCommerce's refund reports. Nothing is restocked. Without wp-woo-returns the return is kept in the `idempotent_importer_pending_returns` option and reported as not mirrored, with a message to activate it; it is written on the first run after activation. |
| Exchanges | The new items: a WooCommerce order at Square's total; the returned items: a refund on their sale (as a return) | The credit from the returned goods is the order's `_mirror_exchange_credit`. |
| Orders WooCommerce Square pushed from WooCommerce checkouts | Not mirrored back | Recognised by the Square order id WooCommerce Square stores on the WooCommerce order (`_wc_<gateway>_square_order_id`, for its card, Cash App Pay and gift card gateways), so the original is never duplicated. |
| Fulfillments (shipment, pickup, delivery, in-store) | A private order note per state reached, once each | Carrier, tracking number and URL; the shipment, pickup or delivery note is the customer note; the recipient is the order's address, email and phone. |
| Tracking numbers, for the customer | Order meta in the format Advanced Shipment Tracking for WooCommerce reads | With that free plugin active, customers see the carrier, number and link on their order and in its emails. The link is the plugin's own for a carrier it knows by name, else the one the source gave. Numbers entered in the shop are kept. |
| Payment | Paid date, payment method title (tender types), transaction id (payment id) | |

## Gaps

| Square | Why not mirrored | What it would need |
|---|---|---|
| Gift card, appointment service, event, donation, and legacy Square Online service and membership items | No WooCommerce product equivalent (reported as unsupported) | Gift card / bookings / events / donations plugins |
| Items sold by a measurement unit, fractional stock or line quantities | WooCommerce sells and counts whole units (reported as unsupported) | A measurement-price plugin |
| Variable-priced variations | Price is set at the time of sale; WooCommerce has no price for them, so they can't be bought (a warning is logged) | — |
| Stock at other locations | WooCommerce has one stock level; the main location's is mirrored | A multi-location inventory plugin |
| Item weight and dimensions | Not exposed by the Square Catalog API | Entered in WooCommerce |
| Category hierarchy | The writer doesn't set term parents; the parent is meta | Parent support in the term writer |
| Pricing rules with other excluded items, the deprecated set to discount, other "all of" sets, exact or maximum quantities of one set; amount discounts | Square's documentation doesn't say what they do to a cart: how often such a rule applies, which items stay at full price, or how an amount is spread over them (reported as unsupported) | Orders of a live shop that show it |
| Pricing rules with a time period that doesn't repeat every week or every day, or stops repeating | Discount rules have times of the week (reported as unsupported) | — |
| Pricing rules with a variable discount | Staff type the amount in at the counter | — |
| Subscription plans whose price changes after some billings, that take off an amount or a capped percentage, or that are offered on no item | A selling plan has one price, on a product. | Reported as not mirrored. |
| Orders mixing inclusive and additive taxes; service charges apportioned into line items | WooCommerce prices either include tax or don't; apportioned charges are already inside line totals (reported as unsupported) | — |
| Draft orders | Unsubmitted carts and API drafts, not store history | — |
| Square Online site pages, blog, navigation, redirects, reviews | No public API | Manual migration |
| Loyalty, gift card balances, invoices, bookings, payouts, disputes | Square business programs and accounting, not catalog or order data | Dedicated WooCommerce extensions or an accounting integration |

## Not yet proven against Square

Nothing here has run against the Square sandbox or a live account. Unverified until it does:

- Whether Square also lists an itemized return's refund on the sale order's own `refunds` (handled either
  way: the same Square refund is counted once).
- The webhook subscription's exact URL as Square signs it behind a proxy (`IIM_WEBHOOK_URL` overrides it).
- That WooCommerce Square's pushed orders always carry its `_wc_<gateway>_square_order_id` meta before
  the importer reads them back (it is written when WooCommerce Square creates the Square order, before
  payment).
