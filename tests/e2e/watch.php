<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
 * End-to-end environment only: PHP loads this before every `wp` command (auto_prepend_file). A process that dies of a
 * fatal error, running out of memory included, leaves its command and its memory limit in /state/fatals.
 */
register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error === null || ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) === 0) {
        return;
    }
    $limit = ini_get('memory_limit');
    ini_set('memory_limit', '-1'); // room to write this down
    $command = $_SERVER['argv'] ?? [];
    file_put_contents('/state/fatals', sprintf(
        "%s limit %s, peak %d MB: %s\n    %s in %s:%d\n",
        gmdate('H:i:s'),
        $limit,
        intdiv(memory_get_peak_usage(true), 1048576),
        is_array($command) ? implode(' ', array_filter($command, is_string(...))) : '',
        $error['message'],
        $error['file'],
        $error['line'],
    ), FILE_APPEND);
});
