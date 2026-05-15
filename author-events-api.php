<?php
/**
 * Plugin Name:       Author Events API
 * Plugin URI:        https://sarfarajkazi7.link
 * Description:       Production-ready REST API for managing author events. Exposes CRUD endpoints under author-events/v1/events with schema validation, capability-gated permissions, and date-based filtering.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            Sarfaraz Kazi
 * Author URI:        https://sarfarajkazi7.link
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       author-events-api
 * Domain Path:       /languages
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ---------------------------------------------------------------------------
// Plugin-wide constants
// ---------------------------------------------------------------------------

define( 'AUTHOR_EVENTS_VERSION',    '1.0.0' );
define( 'AUTHOR_EVENTS_CPT',        'author_event' );
define( 'AUTHOR_EVENTS_TAXONOMY',   'event_category' );
define( 'AUTHOR_EVENTS_API_NS',     'author-events/v1' );
define( 'AUTHOR_EVENTS_META_START', '_event_start_date' );
define( 'AUTHOR_EVENTS_META_END',   '_event_end_date' );
define( 'AUTHOR_EVENTS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'AUTHOR_EVENTS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// ---------------------------------------------------------------------------
// PSR-4-style autoloader
//
// Mapping:  AuthorEvents\Foo          -> includes/class-foo.php
//           AuthorEvents\API\Bar      -> includes/api/class-bar.php
//           AuthorEvents\CPT\Baz      -> includes/cpt/class-baz.php
// ---------------------------------------------------------------------------

spl_autoload_register( static function ( string $class ): void {
	$prefix = 'AuthorEvents\\';
	$len    = strlen( $prefix );

	if ( strncmp( $prefix, $class, $len ) !== 0 ) {
		return;
	}

	$relative = substr( $class, $len );
	$parts    = explode( '\\', $relative );
	$name     = (string) array_pop( $parts );

	// CamelCase  →  kebab-case   (e.g. EventsController → events-controller)
	$filename = 'class-' . strtolower( (string) preg_replace( '/(?<!^)[A-Z]/', '-$0', $name ) ) . '.php';
	$sub_dir  = ! empty( $parts )
		? strtolower( implode( DIRECTORY_SEPARATOR, $parts ) ) . DIRECTORY_SEPARATOR
		: '';

	$file = AUTHOR_EVENTS_PLUGIN_DIR . 'includes' . DIRECTORY_SEPARATOR . $sub_dir . $filename;

	if ( file_exists( $file ) ) {
		require_once $file;
	}
} );

// ---------------------------------------------------------------------------
// Bootstrap
// ---------------------------------------------------------------------------

add_action( 'plugins_loaded', static fn() => AuthorEvents\Plugin::get_instance() );
