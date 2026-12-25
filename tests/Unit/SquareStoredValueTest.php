<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Http\HttpResponse;
use IdempotentImporter\Source\Rest\RestClient;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Source\SquareOnline\SquareOnlineAuthorizer;
use IdempotentImporter\StoredValue\GiftCardPlan;
use IdempotentImporter\StoredValue\SquareStoredValue;
use IdempotentImporter\Tests\Support\RecordingSleeper;
use IdempotentImporter\Tests\Support\ScriptedTransport;
use PHPUnit\Framework\TestCase;

/** What is sent to Square when money or points move there. */
final class SquareStoredValueTest extends TestCase
{
    private const SOURCE = 'gid://bigcommerce/GiftCertificate/901';

    public function testAKeyIsTheSameForTheSameWriteAndFitsSquare(): void
    {
        self::assertSame(SquareStoredValue::key('activate', self::SOURCE), SquareStoredValue::key('activate', self::SOURCE));
        self::assertNotSame(SquareStoredValue::key('ab', 'c'), SquareStoredValue::key('a', 'bc'), 'the parts are kept apart');
        self::assertSame(45, strlen(SquareStoredValue::key(self::SOURCE)));
    }

    public function testACardIsMadeWithItsOwnNumberAndNoBalance(): void
    {
        $transport = self::answering(['gift_card' => ['id' => 'GC_1', 'state' => 'PENDING']]);

        self::assertSame('GC_1', self::square($transport)->createCard('SUMMER2026X', 'key-1')->string('id'));
        self::assertSame(['POST', '/v2/gift-cards'], self::request($transport, 0));
        self::assertSame([
            'idempotency_key' => 'key-1',
            'location_id' => 'LOC1',
            'gift_card' => ['type' => 'DIGITAL', 'gan_source' => 'OTHER', 'gan' => 'SUMMER2026X'],
        ], self::body($transport, 0));
    }

    public function testACardIsReadByIdAndByNumberAndMayBeUnknown(): void
    {
        $transport = self::answering(['gift_card' => ['id' => 'GC_1']], ['gift_card' => ['id' => 'GC_1']]);
        $square = self::square($transport);

        self::assertSame('GC_1', $square->card('GC_1')?->string('id'));
        self::assertSame('GC_1', $square->cardByGan('SUMMER2026X')?->string('id'));
        self::assertSame(['GET', '/v2/gift-cards/GC_1'], self::request($transport, 0));
        self::assertSame(['gan' => 'SUMMER2026X'], self::body($transport, 1));
        self::assertNull(self::square(new ScriptedTransport(null, [new HttpResponse(404, '{"errors":[]}')]))->card('GC_GONE'));
    }

    public function testActivatingNamesTheSourceCardInPlaceOfAPayment(): void
    {
        $transport = self::answering(['gift_card_activity' => ['id' => 'GCA_1']]);

        self::square($transport)->activity(GiftCardPlan::ACTIVATE, 'GC_1', '25.50', 'CAD', self::SOURCE, 'key-2');

        self::assertSame(['POST', '/v2/gift-cards/activities'], self::request($transport, 0));
        self::assertSame(['idempotency_key' => 'key-2', 'gift_card_activity' => [
            'type' => GiftCardPlan::ACTIVATE,
            'location_id' => 'LOC1',
            'gift_card_id' => 'GC_1',
            'activate_activity_details' => [
                'amount_money' => ['amount' => 2550, 'currency' => 'CAD'],
                'buyer_payment_instrument_ids' => [self::SOURCE],
                'reference_id' => self::SOURCE,
            ],
        ]], self::body($transport, 0));
    }

    public function testAnAdjustmentSaysWhyAndCountsInTheCurrencysSmallestUnit(): void
    {
        $transport = self::answering(['gift_card_activity' => ['id' => 'GCA_2']], ['gift_card_activity' => ['id' => 'GCA_3']]);
        $square = self::square($transport);

        $square->activity(GiftCardPlan::DECREMENT, 'GC_1', '10', 'CAD', self::SOURCE, 'key-3');
        $square->activity(GiftCardPlan::INCREMENT, 'GC_1', '500', 'JPY', self::SOURCE, 'key-4');

        self::assertSame(['idempotency_key' => 'key-3', 'gift_card_activity' => [
            'type' => GiftCardPlan::DECREMENT,
            'location_id' => 'LOC1',
            'gift_card_id' => 'GC_1',
            'adjust_decrement_activity_details' => ['amount_money' => ['amount' => 1000, 'currency' => 'CAD'], 'reason' => 'SUPPORT_ISSUE'],
        ]], self::body($transport, 0));
        self::assertSame(['idempotency_key' => 'key-4', 'gift_card_activity' => [
            'type' => GiftCardPlan::INCREMENT,
            'location_id' => 'LOC1',
            'gift_card_id' => 'GC_1',
            'adjust_increment_activity_details' => ['amount_money' => ['amount' => 500, 'currency' => 'JPY'], 'reason' => 'SUPPORT_ISSUE'],
        ]], self::body($transport, 1));
    }

    public function testACustomerSquareKnowsIsNotMadeAgain(): void
    {
        $transport = self::answering(['customers' => [['id' => 'CUST_1']]]);

        self::assertSame('CUST_1', self::square($transport)->customer('maya@example.com', 'Maya', null, 'gid://wix/Contact/1'));
        self::assertCount(1, $transport->requests, 'found: nothing is written');
        self::assertSame(['limit' => 1, 'query' => ['filter' => ['email_address' => ['exact' => 'maya@example.com']]]], self::body($transport, 0));
    }

    public function testANewCustomerIsMadeOnceWithWhatIsKnown(): void
    {
        $transport = self::answering(['customers' => []], ['customer' => ['id' => 'CUST_2']]);

        self::assertSame('CUST_2', self::square($transport)->customer('maya@example.com', 'Maya', null, 'gid://wix/Contact/1'));
        self::assertSame(['POST', '/v2/customers'], self::request($transport, 1));
        self::assertSame([
            'idempotency_key' => SquareStoredValue::key('customer', 'gid://wix/Contact/1'),
            'given_name' => 'Maya',
            'email_address' => 'maya@example.com',
            'reference_id' => 'gid://wix/Contact/1',
        ], self::body($transport, 1), 'no family name rather than an empty one');
    }

    public function testACardIsLinkedToItsCustomer(): void
    {
        $transport = self::answering(['gift_card' => ['id' => 'GC_1']]);

        self::square($transport)->linkCustomer('GC_1', 'CUST_1');

        self::assertSame(['POST', '/v2/gift-cards/GC_1/link-customer'], self::request($transport, 0));
        self::assertSame(['customer_id' => 'CUST_1'], self::body($transport, 0));
    }

    public function testPointsGoToTheAccountOfAPhoneNumber(): void
    {
        $transport = self::answering(
            ['program' => ['id' => 'PROG_1']],
            ['loyalty_accounts' => []],
            ['loyalty_account' => ['id' => 'LOY_1']],
            ['loyalty_account' => ['id' => 'LOY_1', 'balance' => 0]],
            ['event' => ['id' => 'EVT_1']],
        );
        $square = self::square($transport);

        self::assertSame('PROG_1', $square->loyaltyProgramId());
        self::assertNull($square->loyaltyAccountByPhone('+14035550142'));
        self::assertSame('LOY_1', $square->createLoyaltyAccount('PROG_1', '+14035550142', null, 'key-5')->string('id'));
        self::assertSame(0, $square->loyaltyAccount('LOY_1')?->int('balance'));
        self::assertSame('EVT_1', $square->adjustPoints('LOY_1', -40, 'Spent at the old store', 'key-6')->string('id'));

        self::assertSame(['loyalty_account' => ['program_id' => 'PROG_1', 'mapping' => ['phone_number' => '+14035550142']], 'idempotency_key' => 'key-5'], self::body($transport, 2));
        self::assertSame(['POST', '/v2/loyalty/accounts/LOY_1/adjust'], self::request($transport, 4));
        self::assertSame(['idempotency_key' => 'key-6', 'adjust_points' => ['points' => -40, 'reason' => 'Spent at the old store']], self::body($transport, 4));
    }

    public function testWithoutALoyaltyProgramTheRunSaysSo(): void
    {
        $this->expectException(SourceError::class);
        $this->expectExceptionMessage('no loyalty program');

        self::square(new ScriptedTransport(null, [new HttpResponse(404, '{"errors":[]}')]))->loyaltyProgramId();
    }

    /** @param array<string, mixed> ...$answers */
    private static function answering(array ...$answers): ScriptedTransport
    {
        return new ScriptedTransport(null, array_values(array_map(static fn(array $answer): HttpResponse => new HttpResponse(200, json_encode($answer, JSON_THROW_ON_ERROR)), $answers)));
    }

    private static function square(ScriptedTransport $transport): SquareStoredValue
    {
        return new SquareStoredValue(new RestClient('Square', SquareStoredValue::SANDBOX, new SquareOnlineAuthorizer('test-token'), $transport, new RecordingSleeper()), 'LOC1');
    }

    /** @return array{string, string} the method and the path */
    private static function request(ScriptedTransport $transport, int $index): array
    {
        return [$transport->requests[$index]['method'], (string) parse_url($transport->requests[$index]['url'], PHP_URL_PATH)];
    }

    private static function body(ScriptedTransport $transport, int $index): mixed
    {
        return json_decode($transport->requests[$index]['body'], true, 512, JSON_THROW_ON_ERROR);
    }
}
