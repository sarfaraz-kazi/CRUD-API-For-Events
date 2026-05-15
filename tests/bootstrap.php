<?php
/**
 * PHPUnit bootstrap for Author Events API.
 *
 * Usage (from plugin root):
 *
 *   WP_TESTS_DIR=/path/to/wordpress-develop/tests/phpunit \
 *   WP_CORE_DIR=/path/to/wordpress \
 *   vendor/bin/phpunit
 *
 * The WP test library can be installed via:
 *   bash bin/install-wp-tests.sh <db> <user> <pass> [host] [wp_version]
 *
 * @package AuthorEvents\Tests
 */

declare( strict_types=1 );

// Support both env vars and the Composer wordpress-tests-lib helper.
$_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $_tests_dir ) {
	$_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( $_tests_dir . '/includes/functions.php' ) ) {
	throw new RuntimeException(
		sprintf(
			"Could not find the WP test suite at '%s'.\n" .
			"Set the WP_TESTS_DIR environment variable to the correct path.\n",
			$_tests_dir
		)
	);
}

// Give access to tests_add_filter().
require_once $_tests_dir . '/includes/functions.php';

/**
 * Load the plugin under test before WordPress boots.
 */
tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__ ) . '/author-events-api.php';
	}
);

// Boot the WP test environment.
require $_tests_dir . '/includes/bootstrap.php';
