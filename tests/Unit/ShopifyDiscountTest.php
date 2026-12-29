<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Mapping\DiscountRuleContract;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\Shopify\Mapping\DiscountMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Shopify's discounts that the recorded store has none of: amounts off, for some customers, and those that are refused. */
final class ShopifyDiscountTest extends TestCase
{
    private const EVERYONE = ['__typename' => 'DiscountBuyerSelectionAll'];
    private const TWO_ITEMS = ['__typename' => 'DiscountMinimumQuantity', 'greaterThanOrEqualToQuantity' => '2'];
    private const ALL_ITEMS = ['__typename' => 'AllDiscountItems'];
    private const MUGS = ['__typename' => 'DiscountProducts', 'products' => [['id' => 'gid://shopify/Product/301']], 'productVariants' => []];
    private const FREE_SHIPPING = ['__typename' => 'DiscountAutomaticFreeShipping', 'destinationSelection' => ['__typename' => 'DiscountCountryAll']];

    public function testAnAmountOffIsOffEachItemOnlyWhereShopifySaysSo(): void
    {
        self::assertSame(['fixed_product', '5'], self::coupon(self::amountOff(true, self::MUGS)));
        self::assertSame(['fixed_cart', '5'], self::coupon(self::amountOff(false, self::MUGS)));
        self::assertSame(['fixed_cart', '5'], self::coupon(self::amountOff(true, self::ALL_ITEMS)));
    }

    public function testAnAutomaticAmountOffIsARuleForItsItemsOrTheOrder(): void
    {
        $each = self::map(['__typename' => 'DiscountAutomaticBasic', ...self::amountOff(true, self::MUGS)])->records('rules')[0];
        self::assertSame(DiscountRuleContract::PRODUCT, $each->string('effect'));
        self::assertSame(DiscountRuleContract::AMOUNT_OFF, $each->string('adjustment'));
        self::assertSame(5.0, $each->amount('value'));

        $order = self::map(['__typename' => 'DiscountAutomaticBasic', ...self::amountOff(false, self::ALL_ITEMS)])->records('rules')[0];
        self::assertSame(DiscountRuleContract::ORDER, $order->string('effect'));
    }

    public function testACouponForSomeCustomersIsLimitedToTheirAddresses(): void
    {
        $customers = static fn(?string ...$emails): array => ['context' => ['__typename' => 'DiscountCustomers', 'customers' => array_map(
            static fn(?string $email): array => ['defaultEmailAddress' => $email === null ? null : ['emailAddress' => $email]],
            array_values($emails),
        )]];

        self::assertSame(['alex@example.com', 'sam@example.com'], self::map($customers('Alex@Example.com', 'sam@example.com'))->strings('emails'));

        $this->expectException(Unsupported::class);
        $this->expectExceptionMessage('a customer without an email address');
        self::map($customers('alex@example.com', null));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refused(): iterable
    {
        $segment = ['context' => ['__typename' => 'DiscountCustomerSegments']];
        yield 'a coupon for a segment' => [$segment, 'targets DiscountCustomerSegments'];
        yield 'a rule for a segment' => [['__typename' => 'DiscountAutomaticBasic', ...$segment], 'is for DiscountCustomerSegments only'];
        yield 'free shipping by code from a number of items' => [['__typename' => 'DiscountCodeFreeShipping', 'minimumRequirement' => self::TWO_ITEMS], 'needs a minimum quantity'];
        yield 'free shipping to some countries' => [[...self::FREE_SHIPPING, 'destinationSelection' => ['__typename' => 'DiscountCountries']], 'some countries only'];
        yield 'free shipping on cheap rates' => [[...self::FREE_SHIPPING, 'maximumShippingPrice' => ['amount' => '20.0']], 'rates up to a price'];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('refused')]
    public function testWhatWooCommerceCannotDoIsRefusedWithItsReason(array $changes, string $reason): void
    {
        $this->expectException(Unsupported::class);
        $this->expectExceptionMessage($reason);
        self::map($changes);
    }

    /**
     * @param array<string, mixed> $items
     * @return array<string, mixed>
     */
    private static function amountOff(bool $each, array $items): array
    {
        return ['customerGets' => ['value' => ['__typename' => 'DiscountAmount', 'appliesOnEachItem' => $each, 'amount' => ['amount' => '5.0']], 'items' => $items]];
    }

    /**
     * @param array<string, mixed> $changes
     * @return array{string, string} the coupon's type and amount
     */
    private static function coupon(array $changes): array
    {
        $coupon = self::map($changes);

        return [$coupon->string('discount_type'), $coupon->string('amount')];
    }

    /** @param array<string, mixed> $changes to 10 % off everything, for everyone, by the code TEN */
    private static function map(array $changes): Values
    {
        return Values::of((new DiscountMapper())->map(new Node(['id' => 'gid://shopify/DiscountNode/1', 'discount' => [
            '__typename' => 'DiscountCodeBasic',
            'title' => 'Ten',
            'startsAt' => '2026-09-01T00:00:00Z',
            'endsAt' => null,
            'usageLimit' => null,
            'appliesOncePerCustomer' => false,
            'codes' => [['code' => 'TEN']],
            'context' => self::EVERYONE,
            'minimumRequirement' => null,
            'maximumShippingPrice' => null,
            'customerGets' => ['value' => ['__typename' => 'DiscountPercentage', 'percentage' => 0.1], 'items' => self::ALL_ITEMS],
            ...$changes,
        ]], 'DiscountNode')));
    }
}
