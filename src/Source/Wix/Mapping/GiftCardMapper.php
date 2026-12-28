<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Wix\Mapping;

use IdempotentImporter\Config\Settings;
use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\GiftCardContract;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Support\Decimal;

/**
 * A Wix gift card → a Square gift card (GiftCardContract) with a new number: Wix shows no code, only its last four
 * characters. The buyer (the reader adds the order's as `buyer`) sees it in their account and can
 * pass it on; in Square it is its recipient's, else the buyer's. Wix lists no redemptions, so the ledger is the issue and what was spent from it before the move.
 */
final class GiftCardMapper implements Mapper
{
    private const VERSION = 1;
    private const DETAILS = ['source', 'codeSuffix', 'initialValue', 'expirationDate', 'createdDate', 'disabledDate', 'notificationInfo', 'orderInfo'];

    public function __construct(private readonly Settings $settings) {}

    #[\Override]
    public function kind(): Kind
    {
        return Kind::GiftCard;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    #[\Override]
    public function map(Node $node): Desired
    {
        $id = Fields::sourceId($node);
        $amount = Fields::moneyOrZero($node, 'initialValue');
        $balance = Fields::money($node->child('balance')) ?? $amount;
        $orderId = $node->child('orderInfo')?->optionalString('orderId');
        $ledger = [GiftCardContract::entry(Fields::id('GiftCardIssue', $id), Fields::time($node, 'createdDate'), 'issue', $amount, $amount, $orderId === null ? null : Fields::id('Order', $orderId))];
        $spent = Decimal::subtract($balance, $amount);
        if (!Decimal::isZero($spent)) {
            $ledger[] = GiftCardContract::entry(Fields::id('GiftCardBalance', "{$id}-{$balance}"), null, 'observed', $spent, $balance, null, 'Spent at Wix before the move');
        }
        $recipient = $node->child('notificationInfo')?->child('recipient');
        $email = $recipient?->optionalString('email');
        $buyer = $node->child('buyer');
        $contactId = $buyer?->optionalString('contactId');
        [$given, $family] = array_pad(explode(' ', trim($recipient === null || $email === null ? '' : $recipient->optionalString('name') ?? ''), 2), 2, null);

        return GiftCardContract::desired(
            $node->id(),
            $this->settings,
            GiftCardContract::GIFT_CARD,
            null,
            $node->optionalString('codeSuffix'),
            $node->string('currency'),
            $balance,
            self::state($node),
            $contactId === null ? null : Fields::contactId($contactId),
            $email ?? $buyer?->optionalString('email'),
            $given === '' ? null : $given,
            $family,
            $ledger,
            array_intersect_key($node->raw(), array_flip(self::DETAILS)),
        );
    }

    private static function state(Node $node): string
    {
        if (Fields::time($node, 'disabledDate') !== null) {
            return GiftCardContract::DISABLED;
        }
        $expires = Fields::time($node, 'expirationDate');

        return $expires !== null && strtotime($expires) <= time() ? GiftCardContract::EXPIRED : GiftCardContract::ACTIVE;
    }
}
