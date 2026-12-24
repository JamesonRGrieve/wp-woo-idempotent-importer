<?php

// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The functions of Secure Custom Fields (6.9.14) the importer calls, for static analysis only.

declare(strict_types=1);

/** @return array{ID: int, key: string, title: string}|false */
function acf_get_field_group(int|string $id = 0): array|false {}

/**
 * @param array<string, mixed> $field_group
 *
 * @return array{ID: int, key: string, title: string}
 */
function acf_update_field_group(array $field_group): array {}

/** @return array<string, mixed>|false */
function acf_get_field(int|string $id = 0): array|false {}

/**
 * @param array<string, mixed> $field
 * @param list<string> $specific
 *
 * @return array<string, mixed>
 */
function acf_update_field(array $field, array $specific = []): array {}

function get_field(string $selector, int|string|false $post_id = false, bool $format_value = true, bool $escape_html = false): mixed {}
