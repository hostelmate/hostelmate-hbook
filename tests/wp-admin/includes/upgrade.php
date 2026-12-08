<?php
/**
 * Test stand-in for WordPress's wp-admin/includes/upgrade.php (ABSPATH is tests/ in unit tests):
 * only dbDelta(), done by FakeWpdb.
 */

declare(strict_types=1);

/**
 * @param string|list<string> $queries
 * @return list<string>
 */
function dbDelta( $queries = '', bool $execute = true ): array {
	$GLOBALS['wpdb']->delta( is_array( $queries ) ? implode( ";\n", $queries ) : $queries );
	return array();
}
