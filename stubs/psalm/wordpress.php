<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * For Psalm alone, over php-stubs/wordpress-stubs: that package gives these functions' exact types in PHPStan's
 * notation, which Psalm can't read and takes for unknown, and leaves WordPress's constants to wp-config.php.
 */

define('ABSPATH', __DIR__ . '/');
define('OBJECT', 'OBJECT');
define('ARRAY_A', 'ARRAY_A');
define('EP_ROOT', 64);
define('EP_PAGES', 4096);

/**
 * @template T of string|array<array-key, mixed>
 *
 * @param T $value
 *
 * @return T
 */
function wp_slash($value) {}

/**
 * @return non-empty-string
 */
function wp_generate_uuid4() {}

/**
 * @param string $term
 * @param string $taxonomy
 * @param array<string, mixed>|string $args
 *
 * @return array{term_id: int, term_taxonomy_id: int|string}|WP_Error
 */
function wp_insert_term($term, $taxonomy, $args = []) {}

/**
 * @param int $term_id
 * @param string $taxonomy
 * @param array<string, mixed> $args
 *
 * @return array{term_id: int, term_taxonomy_id: int|string}|WP_Error
 */
function wp_update_term($term_id, $taxonomy, $args = []) {}

/**
 * @param array<string, mixed> $args
 *
 * @return list<WP_User|int|string>
 */
function get_users($args = []) {}

/**
 * @param string $page_path
 * @param 'OBJECT'|'ARRAY_A'|'ARRAY_N' $output
 * @param string|list<string> $post_type
 *
 * @return WP_Post|array<array-key, mixed>|null
 */
function get_page_by_path($page_path, $output = 'OBJECT', $post_type = 'page') {}
