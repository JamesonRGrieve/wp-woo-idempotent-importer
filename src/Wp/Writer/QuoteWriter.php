<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Writer;

use DateTimeImmutable;
use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\QuoteContract;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Store\Link;
use Quotes\Kind as LineKind;
use Quotes\Line;
use Quotes\Quote;
use Quotes\Status;
use Quotes\Wp\Quotes;
use Quotes\Wp\Totals;

/**
 * Estimates (Mapping/QuoteContract) → quotes of the wp-woo-quotes companion, keyed by the estimate's gid. The companion
 * keeps the copy in step and emails nobody; a quote somebody changed, sent or answered in WordPress is left alone.
 *
 * The companion works the taxes out by the store's own rates, so the quote's total is compared with the source's and the
 * run warns when they differ. An accepted estimate names the order of the invoice it became. Without the companion
 * nothing in WooCommerce can hold an estimate: it is reported as not mirrored, and written by the first full run after
 * activation. A retired one is declined, so that nobody can accept what is gone; an accepted one stays.
 */
final class QuoteWriter implements Writer
{
    /** Totals closer than this are the same money. */
    private const HALF_A_CENT = 0.005;

    public function __construct(private readonly Targets $targets) {}

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Quote;
    }

    #[\Override]
    public function write(Desired $desired, ?Link $existing): int
    {
        if (!self::active()) {
            throw new Unsupported('an estimate; activate wp-woo-quotes to keep it.');
        }
        $f = Values::of($desired);
        $id = Quotes::copy($this->quote($desired->gid, $f));
        $quote = Quotes::find($id) ?? throw new SourceError("{$desired->gid}: wp-woo-quotes did not keep the quote.");
        $total = Totals::of($quote)->total;
        if (abs($total - (float) $f->string('total')) >= self::HALF_A_CENT) {
            $this->targets->log->warning("{$desired->gid}: the quote comes to {$total} here and to {$f->string('total')} at its source (this store's tax rates, or a change made here).");
        }

        return $id;
    }

    #[\Override]
    public function exists(int $targetId): bool
    {
        return self::active() && Quotes::find($targetId) !== null;
    }

    #[\Override]
    public function retire(Link $link): void
    {
        $quote = self::active() ? Quotes::find($link->targetId) : null;
        if ($quote === null || $quote->stored === Status::Accepted || $quote->stored === Status::Declined) {
            return;
        }
        Quotes::copy(new Quote(
            $quote->id,
            $quote->number,
            $quote->version,
            Status::Declined,
            $quote->customer,
            $quote->address,
            $quote->currency,
            $quote->issued,
            $quote->expires,
            $quote->note,
            $quote->origin,
            $quote->secret,
            $quote->order,
            $quote->lines,
        ));
    }

    private static function active(): bool
    {
        return class_exists(Quotes::class);
    }

    private function quote(string $gid, Values $f): Quote
    {
        $settings = $this->targets->settings;
        $customer = $f->nullableString('customer_gid');
        $order = $f->nullableString('order_gid');
        $status = Status::from($f->string('status'));
        $expires = $f->nullableString('expires_on');

        return new Quote(
            0,
            $f->string('name'),
            0,
            $status,
            $customer !== null && $settings->syncs(Kind::Customer) ? $this->targets->require(Kind::Customer, $customer) : 0,
            self::address($f),
            $f->string('currency'),
            $status === Status::Draft ? 0 : self::moment($gid, $f->string('issued_on'), '00:00:00'),
            $expires === null ? 0 : self::moment($gid, $expires, '23:59:59'),
            $f->nullableString('note') ?? '',
            $gid,
            '',
            $order !== null && $settings->syncs(Kind::Order) ? $this->targets->require(Kind::Order, $order) : 0,
            array_map($this->line(...), $f->records('lines')),
        );
    }

    /** @return array<string, string> */
    private static function address(Values $f): array
    {
        $address = $f->stringMap('billing');
        $email = $f->nullableString('email');

        return $email === null ? $address : [...$address, 'email' => $email];
    }

    /** A day at the source, as a moment in the store's time zone. */
    private static function moment(string $gid, string $day, string $time): int
    {
        $moment = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "{$day} {$time}", wp_timezone());

        return $moment === false ? throw new SourceError("{$gid}: {$day} is not a date.") : $moment->getTimestamp();
    }

    /** An order has whole products: a line with a part of one keeps its name, quantity and amount, without its product. */
    private function line(Values $line): Line
    {
        $quantity = (float) $line->string('quantity');
        $product = floor($quantity) === $quantity && $quantity > 0.0 ? $this->product($line) : 0;

        return new Line(
            match (true) {
                $line->string('type') === QuoteContract::SHIPPING => LineKind::Shipping,
                $product > 0 => LineKind::Product,
                default => LineKind::Text,
            },
            $product,
            $line->string('name'),
            $quantity,
            (float) $line->string('price'),
            (float) $line->string('amount'),
            $line->bool('taxable'),
        );
    }

    private function product(Values $line): int
    {
        $product = $line->nullableString('product_gid');
        if ($product === null || !$this->targets->settings->syncs(Kind::Product)) {
            return 0;
        }
        $id = $this->targets->require(Kind::Product, $product);
        $variant = $line->nullableString('variant_gid');

        return $variant === null ? $id : $this->targets->links->targetId(Kind::Variant, $variant) ?? $id;
    }
}
