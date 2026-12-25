<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
 * Proves the BigCommerce adapter's GraphQL (src/Source/BigCommerce/AdminOperations.php) and its fixtures against the part
 * of BigCommerce's reference it uses, transcribed in tests/schemas. Exits non-zero listing every failure.
 */

use GraphQL\Utils\BuildSchema;
use IdempotentImporter\Source\BigCommerce\AdminApi;
use IdempotentImporter\Source\BigCommerce\AdminOperations;
use IdempotentImporter\Tools\OperationCheck;

require __DIR__ . '/../vendor/autoload.php';

$result = OperationCheck::run('bigcommerce', '/stores/bcfix123' . AdminApi::PATH, BuildSchema::build((string) file_get_contents(dirname(__DIR__) . '/tests/schemas/bigcommerce-admin.graphql')), AdminOperations::all());
if ($result['failures'] !== []) {
    fwrite(STDERR, "BigCommerce's operations or fixtures don't match its schema:\n  " . implode("\n  ", $result['failures']) . "\n");
    exit(1);
}
fwrite(STDOUT, count(AdminOperations::all()) . " BigCommerce operations valid; {$result['checked']} fixtures match its schema.\n");
