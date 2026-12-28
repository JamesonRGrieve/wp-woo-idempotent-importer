<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Store\GiftCardRecord;
use IdempotentImporter\Store\GiftCardStore;
use IdempotentImporter\Store\LedgerEntry;
use PHPUnit\Framework\TestCase;

/** Gift cards and their ledger, as the database gives them back: every column is text or null. */
final class GiftCardRowsTest extends TestCase
{
    private const CARD = [
        'id' => '7', 'gid' => 'gid://wix/GiftCard/1', 'kind' => 'gift_card', 'gan' => '7783320001234567', 'square_id' => 'gftc:1', 'currency' => 'CAD',
        'source_balance' => '25.00', 'loaded_balance' => '20.00', 'state' => 'ACTIVE', 'user_id' => '12', 'code_hint' => '4567', 'held' => '', 'details' => '{"note":"x"}',
    ];

    public function testACardIsReadWithEveryColumnInItsPlace(): void
    {
        self::assertEquals(
            new GiftCardRecord(7, 'gid://wix/GiftCard/1', 'gift_card', '7783320001234567', 'gftc:1', 'CAD', '25.00', '20.00', 'ACTIVE', 12, '4567', '', '{"note":"x"}'),
            GiftCardRecord::fromRow(self::CARD),
        );
    }

    public function testAColumnWithoutAValueIsEmpty(): void
    {
        $card = GiftCardRecord::fromRow([...self::CARD, 'square_id' => null, 'user_id' => null, 'details' => null]);

        self::assertSame(['', 0, ''], [$card->squareId, $card->userId, $card->details]);
    }

    public function testWhatIsInSquareChangesAndNothingElse(): void
    {
        $loaded = GiftCardRecord::fromRow(self::CARD)->with('gftc:2', '25.00', 'too much');

        self::assertEquals(GiftCardRecord::fromRow([...self::CARD, 'square_id' => 'gftc:2', 'loaded_balance' => '25.00', 'held' => 'too much']), $loaded);
    }

    public function testALedgerLineIsReadWithItsTimeInUtc(): void
    {
        $row = ['entry_gid' => 'gid://wix/Entry/1', 'occurred_at' => '2026-12-26 18:30:00', 'kind' => 'redeem', 'amount' => '-5.00', 'balance_after' => '20.00', 'reference' => '1001', 'note' => 'In store', 'origin' => 'square'];

        self::assertEquals(new LedgerEntry('gid://wix/Entry/1', '2026-12-26T18:30:00Z', 'redeem', '-5.00', '20.00', '1001', 'In store', 'square'), LedgerEntry::fromRow($row));
    }

    public function testALedgerLineWithoutADateOrBalanceSaysSo(): void
    {
        $row = ['entry_gid' => 'gid://wix/Entry/2', 'occurred_at' => null, 'kind' => 'issue', 'amount' => '25.00', 'balance_after' => '', 'reference' => null, 'note' => ''];

        self::assertEquals(new LedgerEntry('gid://wix/Entry/2', null, 'issue', '25.00', null, null, null, GiftCardStore::SOURCE_ENTRY), LedgerEntry::fromRow($row));
    }
}
