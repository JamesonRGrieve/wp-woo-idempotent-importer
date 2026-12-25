<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tools;

use GraphQL\Executor\Executor;
use GraphQL\GraphQL;
use GraphQL\Language\Parser;
use GraphQL\Type\Schema;
use GraphQL\Validator\DocumentValidator;
use IdempotentImporter\Tests\Support\Fixtures;
use IdempotentImporter\Tests\Support\SourceFixtures;

/**
 * Proves an adapter's GraphQL against its source's schema: every operation parses and validates, and every recorded
 * answer executes back through the operation it answers, with its variables, unchanged, so each fixture has exactly the
 * shape (field names, enums, non-nulls) the schema gives.
 */
final class OperationCheck
{
    /**
     * @param array<string, string> $operations name → document
     * @param string $path where the source takes GraphQL; its fixtures at other paths are another check's
     *
     * @return array{failures: list<string>, checked: int}
     */
    public static function run(string $source, string $path, Schema $schema, array $operations): array
    {
        $failures = [];
        foreach ($operations as $name => $document) {
            foreach (DocumentValidator::validate($schema, Parser::parse($document)) as $error) {
                $failures[] = "{$name}: " . $error->getMessage();
            }
        }
        if ($failures !== []) {
            return ['failures' => $failures, 'checked' => 0];
        }

        Executor::setDefaultFieldResolver(Fixtures::fieldResolver(...));
        $checked = 0;
        foreach (SourceFixtures::states($source) as $state) {
            foreach (SourceFixtures::state($source, $state) as $fixture) {
                if ($fixture['path'] !== $path) {
                    continue;
                }
                $failure = self::fixture($schema, $operations, $fixture['body'], $fixture['response']['data'] ?? null);
                if ($failure === null) {
                    ++$checked;
                } else {
                    $failures[] = "{$source}/{$state}/" . basename($fixture['file']) . ": {$failure}";
                }
            }
        }

        return ['failures' => $failures, 'checked' => $checked];
    }

    /**
     * @param array<string, string> $operations
     * @param array<array-key, mixed> $body
     */
    private static function fixture(Schema $schema, array $operations, array $body, mixed $data): ?string
    {
        $operation = is_string($body['operationName'] ?? null) ? $body['operationName'] : '';
        if (!isset($operations[$operation]) || !is_array($data)) {
            return "answers no operation (operationName {$operation}) with data";
        }
        /** @var array<string, mixed> $variables */
        $variables = is_array($body['variables'] ?? null) ? $body['variables'] : [];
        $result = GraphQL::executeQuery($schema, $operations[$operation], $data, null, $variables)->toArray();
        if (isset($result['errors'])) {
            return json_encode($result['errors'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        return Fixtures::firstDifference($data, $result['data'] ?? []);
    }
}
