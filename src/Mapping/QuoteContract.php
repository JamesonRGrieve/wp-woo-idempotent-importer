<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

use IdempotentImporter\Support\Decimal;

/**
 * The parts of a mapped quote (an estimate) that every source words alike, for the wp-woo-quotes companion: its
 * statuses, and its lines with the document's discount taken off them, since the companion keeps a discount per line.
 */
final class QuoteContract
{
    public const DRAFT = 'draft';
    public const SENT = 'sent';
    public const ACCEPTED = 'accepted';
    public const DECLINED = 'declined';

    public const ITEM = 'item';
    public const SHIPPING = 'shipping';

    private const MONEY_PLACES = 2;

    /**
     * @param string $price for one, before the discount
     * @param string $amount for all of them, before the document's discount and without tax
     *
     * @return array{type: string, product_gid: ?string, variant_gid: ?string, name: string, quantity: string, price: string, amount: string, taxable: bool}
     */
    public static function line(string $type, ?string $productGid, ?string $variantGid, string $name, string $quantity, string $price, string $amount, bool $taxable): array
    {
        return [
            'type' => $type,
            'product_gid' => $productGid,
            'variant_gid' => $variantGid,
            'name' => $name,
            'quantity' => $quantity,
            'price' => $price,
            'amount' => $amount,
            'taxable' => $taxable,
        ];
    }

    /**
     * The item lines with their share of the discount taken off, in proportion to their amounts and to the cent; the last
     * one with an amount takes what rounding leaves, so the shares make exactly the discount. Shipping isn't discounted.
     *
     * @param list<array{type: string, product_gid: ?string, variant_gid: ?string, name: string, quantity: string, price: string, amount: string, taxable: bool}> $lines
     *
     * @return list<array{type: string, product_gid: ?string, variant_gid: ?string, name: string, quantity: string, price: string, amount: string, taxable: bool}>
     */
    public static function discounted(array $lines, string $discount): array
    {
        $discounted = array_keys(array_filter($lines, static fn(array $line): bool => $line['type'] === self::ITEM && !Decimal::isZero($line['amount'])));
        $whole = Decimal::sum(array_map(static fn(int $index): string => $lines[$index]['amount'], $discounted));
        if (Decimal::isZero($discount) || Decimal::isZero($whole)) {
            return $lines;
        }
        $left = $discount;
        $amounts = array_column($lines, 'amount');
        foreach ($discounted as $position => $index) {
            $amount = $amounts[$index];
            $share = $position === count($discounted) - 1
                ? $left
                : Decimal::round(Decimal::of((float) $discount * (float) $amount / (float) $whole), self::MONEY_PLACES);
            $left = Decimal::subtract($left, $share);
            $amounts[$index] = Decimal::subtract($amount, $share);
        }

        return array_map(self::withAmount(...), $lines, $amounts);
    }

    /**
     * @param array{type: string, product_gid: ?string, variant_gid: ?string, name: string, quantity: string, price: string, amount: string, taxable: bool} $line
     *
     * @return array{type: string, product_gid: ?string, variant_gid: ?string, name: string, quantity: string, price: string, amount: string, taxable: bool}
     */
    private static function withAmount(array $line, string $amount): array
    {
        $line['amount'] = $amount;

        return $line;
    }
}
