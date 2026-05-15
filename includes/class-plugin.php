<?php
/**
 * Plugin bootstrap — wires CPT registration and REST controller.
 *
 * @package AuthorEvents
 */

declare( strict_types=1 );

namespace AuthorEvents;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Singleton that owns all hook registrations.
 *
 * Keeping bootstrap logic here (instead of in the main plugin file) means
 * the main file is only responsible for constants and autoloading, making
 * unit-testing individual components straightforward.
 */
final class Plugin {

	private static ?self $instance = null;

	public static function get_instance(): self {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->register_services();
	}

	private function register_services(): void {
		// Custom Post Type + taxonomy + meta
		( new CptRegistration() )->register();

		// REST controller — must fire on rest_api_init, not init
		add_action(
			'rest_api_init',
			static function (): void {
				( new API\EventsController() )->register_routes();
			}
		);
	}
}
