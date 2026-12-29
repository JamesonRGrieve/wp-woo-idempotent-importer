<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Sync;

use RuntimeException;

/** The step's time is up in the middle of an object, before anything of it was written: the next step begins it again. */
final class OutOfTime extends RuntimeException {}
