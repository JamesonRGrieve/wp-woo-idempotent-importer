<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
 * Proves the Wave adapter's GraphQL (src/Source/Wave/Operations.php) and its fixtures against Wave's public schema, pinned
 * and cached by tools/fetch-wave-schema.php. Exits non-zero listing every failure.
 */

use IdempotentImporter\Source\Wave\Operations;
use IdempotentImporter\Source\Wave\WaveReader;
use IdempotentImporter\Tools\OperationCheck;
use IdempotentImporter\Tools\WaveSchema;

require __DIR__ . '/../vendor/autoload.php';

$result = OperationCheck::run('wave', WaveReader::API_PATH, WaveSchema::load(), Operations::all());
if ($result['failures'] !== []) {
    fwrite(STDERR, "Wave's operations or fixtures don't match its schema:\n  " . implode("\n  ", $result['failures']) . "\n");
    exit(1);
}
fwrite(STDOUT, count(Operations::all()) . " Wave operations valid; {$result['checked']} fixtures match its schema.\n");
