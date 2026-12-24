<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Mapping\CustomFields;
use IdempotentImporter\Mapping\RichText;
use IdempotentImporter\Mapping\Values;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CustomFieldsTest extends TestCase
{
    /** @param string|array<string, string> $expected */
    #[DataProvider('metafields')]
    public function testAMetafieldBecomesAFieldOfItsType(string $type, string $value, string $fieldType, string|array $expected): void
    {
        $fields = CustomFields::of(new Values(['meta' => ['custom.care_notes' => ['type' => $type, 'value' => $value]], 'custom_fields' => []]));

        self::assertSame([['source' => 'custom.care_notes', 'label' => 'Care notes', 'name' => 'mf_custom_care_notes', 'type' => $fieldType, 'value' => $expected]], $fields);
    }

    /** @return iterable<string, array{string, string, string, string|array<string, string>}> */
    public static function metafields(): iterable
    {
        yield 'a line' => ['single_line_text_field', 'Wool', 'text', 'Wool'];
        yield 'lines' => ['multi_line_text_field', "a\nb", 'textarea', "a\nb"];
        yield 'a number' => ['number_decimal', '1.50', 'number', '1.50'];
        yield 'yes' => ['boolean', 'true', 'true_false', '1'];
        yield 'no' => ['boolean', 'false', 'true_false', '0'];
        yield 'a day' => ['date', '2026-12-24', 'date_picker', '20261224'];
        yield 'a time, in UTC when it names no zone' => ['date_time', '2026-12-24T10:30:00', 'date_time_picker', '2026-12-24T10:30:00+00:00'];
        yield 'an amount' => ['money', '{"amount":"5.99","currency_code":"CAD"}', 'text', '5.99 CAD'];
        yield 'a measurement' => ['dimension', '{"value":25.5,"unit":"cm"}', 'text', '25.5 cm'];
        yield 'a rating' => ['rating', '{"value":"3.5","scale_min":"1.0","scale_max":"5.0"}', 'number', '3.5'];
        yield 'a link' => ['link', '{"text":"Guide","url":"https://example.com/a"}', 'link', ['title' => 'Guide', 'url' => 'https://example.com/a', 'target' => '']];
        yield 'a list' => ['list.single_line_text_field', '["Wool","Silk"]', 'textarea', "Wool\nSilk"];
        yield 'a list of measurements' => ['list.weight', '[{"value":1,"unit":"kg"},{"value":2,"unit":"kg"}]', 'textarea', "1 kg\n2 kg"];
        yield 'rich text' => ['rich_text_field', '{"type":"root","children":[{"type":"paragraph","children":[{"type":"text","value":"Hi","bold":true}]}]}', 'wysiwyg', '<p><strong>Hi</strong></p>'];
    }

    public function testReferencesJsonAndBrokenValuesStayInTheMirroredMeta(): void
    {
        self::assertSame([], CustomFields::of(new Values(['custom_fields' => [], 'meta' => [
            'custom.related' => ['type' => 'product_reference', 'value' => 'gid://shopify/Product/1'],
            'custom.all_related' => ['type' => 'list.product_reference', 'value' => '["gid://shopify/Product/1"]'],
            'custom.data' => ['type' => 'json', 'value' => '{"a":1}'],
            'custom.day' => ['type' => 'date', 'value' => 'soon'],
            'custom.sizes' => ['type' => 'list.dimension', 'value' => 'none'],
            'custom.text' => ['type' => 'rich_text_field', 'value' => '[]'],
        ]])));
    }

    public function testNamedFieldsKeepTheirNameAndARepeatedOneItsValues(): void
    {
        $fields = CustomFields::of(new Values(['meta' => [], 'custom_fields' => [
            ['name' => 'Material', 'value' => 'Enamel'],
            ['name' => 'Material', 'value' => 'Steel'],
            ['name' => 'Größe', 'value' => 'M'],
            ['name' => 'Empty', 'value' => ''],
        ]]));

        self::assertSame(['Material', 'Größe'], array_column($fields, 'label'));
        self::assertSame(["Enamel\nSteel", 'M'], array_column($fields, 'value'));
        self::assertSame('mf_custom_fields_material', $fields[0]['name']);
        self::assertMatchesRegularExpression('/^mf_custom_fields_gr_e_[0-9a-f]{8}$/', $fields[1]['name']);
    }

    public function testRichTextIsEscapedAndKeepsOnlySafeLinks(): void
    {
        $text = static fn(string $value): array => ['type' => 'text', 'value' => $value];
        $html = RichText::html(['type' => 'root', 'children' => [
            ['type' => 'heading', 'level' => 3, 'children' => [$text('A < B')]],
            ['type' => 'list', 'listType' => 'ordered', 'children' => [['type' => 'list-item', 'children' => [$text('One')]]]],
            ['type' => 'paragraph', 'children' => [
                ['type' => 'link', 'url' => 'https://example.com/?a=1&b=2', 'children' => [$text('safe')]],
                ['type' => 'link', 'url' => 'javascript:alert(1)', 'children' => [$text('unsafe')]],
            ]],
        ]]);

        self::assertSame('<h3>A &lt; B</h3><ol><li>One</li></ol><p><a href="https://example.com/?a=1&amp;b=2">safe</a>unsafe</p>', $html);
        self::assertNull(RichText::html('text'));
    }
}
