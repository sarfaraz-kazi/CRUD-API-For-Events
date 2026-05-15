<?php
/**
 * Registers the author_event CPT, event_category taxonomy, and post meta.
 *
 * @package AuthorEvents
 */

declare( strict_types=1 );

namespace AuthorEvents;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Encapsulates all CPT-related WordPress registration calls so they can be
 * invoked, tested, and modified independently of the REST layer.
 */
final class CptRegistration {

	public function register(): void {
		add_action( 'init', [ $this, 'register_post_type' ] );
		add_action( 'init', [ $this, 'register_taxonomy' ] );
		add_action( 'init', [ $this, 'register_meta' ] );
	}

	// -------------------------------------------------------------------------
	// Post type
	// -------------------------------------------------------------------------

	public function register_post_type(): void {
		$args = [
			'labels'              => $this->post_type_labels(),
			'description'         => __( 'Events authored or hosted by site authors.', 'author-events-api' ),
			'public'              => false,
			'publicly_queryable'  => false,
			'show_ui'             => true,
			'show_in_menu'        => true,
			'show_in_rest'        => false,   // Managed by our own controller.
			'supports'            => [ 'title', 'editor', 'author', 'revisions' ],
			'has_archive'         => false,
			'rewrite'             => false,
			'capability_type'     => 'post',
			/*
			 * Lock all wp-admin capabilities to manage_options.
			 * The REST layer enforces the same cap via permission callbacks.
			 */
			'capabilities'        => [
				'edit_post'              => 'manage_options',
				'read_post'              => 'manage_options',
				'delete_post'            => 'manage_options',
				'edit_posts'             => 'manage_options',
				'edit_others_posts'      => 'manage_options',
				'publish_posts'          => 'manage_options',
				'read_private_posts'     => 'manage_options',
				'delete_posts'           => 'manage_options',
				'delete_others_posts'    => 'manage_options',
				'delete_private_posts'   => 'manage_options',
				'delete_published_posts' => 'manage_options',
				'edit_private_posts'     => 'manage_options',
				'edit_published_posts'   => 'manage_options',
			],
			'map_meta_cap'        => false,
		];

		register_post_type( AUTHOR_EVENTS_CPT, $args );
	}

	// -------------------------------------------------------------------------
	// Taxonomy
	// -------------------------------------------------------------------------

	public function register_taxonomy(): void {
		$args = [
			'labels'            => $this->taxonomy_labels(),
			'hierarchical'      => true,
			'public'            => false,
			'show_ui'           => true,
			'show_admin_column' => true,
			'show_in_rest'      => false,
			'rewrite'           => false,
		];

		register_taxonomy( AUTHOR_EVENTS_TAXONOMY, AUTHOR_EVENTS_CPT, $args );
	}

	// -------------------------------------------------------------------------
	// Post meta
	// -------------------------------------------------------------------------

	public function register_meta(): void {
		$shared = [
			'object_subtype'    => AUTHOR_EVENTS_CPT,
			'type'              => 'string',
			'single'            => true,
			'sanitize_callback' => [ $this, 'sanitize_datetime' ],
			'auth_callback'     => static fn(): bool => current_user_can( 'manage_options' ),
			'show_in_rest'      => false,
		];

		register_post_meta( 'post', AUTHOR_EVENTS_META_START, $shared );
		register_post_meta( 'post', AUTHOR_EVENTS_META_END,   $shared );
	}

	/**
	 * Normalises any valid ISO 8601 / MySQL datetime string to Y-m-d\TH:i:s.
	 * Returns empty string for unparseable input so invalid data is never
	 * silently persisted.
	 */
	public function sanitize_datetime( string $value ): string {
		foreach ( [ \DateTimeInterface::ATOM, 'Y-m-d\TH:i:s', 'Y-m-d H:i:s', 'Y-m-d' ] as $fmt ) {
			$dt = \DateTimeImmutable::createFromFormat( $fmt, $value );
			if ( $dt !== false ) {
				return $dt->format( 'Y-m-d\TH:i:s' );
			}
		}
		return '';
	}

	// -------------------------------------------------------------------------
	// Label helpers
	// -------------------------------------------------------------------------

	private function post_type_labels(): array {
		return [
			'name'               => _x( 'Author Events', 'post type general name', 'author-events-api' ),
			'singular_name'      => _x( 'Author Event',  'post type singular name', 'author-events-api' ),
			'add_new'            => __( 'Add New Event',  'author-events-api' ),
			'add_new_item'       => __( 'Add New Author Event', 'author-events-api' ),
			'edit_item'          => __( 'Edit Author Event', 'author-events-api' ),
			'view_item'          => __( 'View Author Event', 'author-events-api' ),
			'all_items'          => __( 'All Author Events', 'author-events-api' ),
			'search_items'       => __( 'Search Author Events', 'author-events-api' ),
			'not_found'          => __( 'No author events found.', 'author-events-api' ),
			'not_found_in_trash' => __( 'No author events found in Trash.', 'author-events-api' ),
			'menu_name'          => __( 'Author Events', 'author-events-api' ),
		];
	}

	private function taxonomy_labels(): array {
		return [
			'name'          => _x( 'Event Categories', 'taxonomy general name', 'author-events-api' ),
			'singular_name' => _x( 'Event Category',   'taxonomy singular name', 'author-events-api' ),
			'search_items'  => __( 'Search Event Categories', 'author-events-api' ),
			'all_items'     => __( 'All Event Categories',    'author-events-api' ),
			'edit_item'     => __( 'Edit Event Category',     'author-events-api' ),
			'update_item'   => __( 'Update Event Category',   'author-events-api' ),
			'add_new_item'  => __( 'Add New Event Category',  'author-events-api' ),
			'new_item_name' => __( 'New Event Category Name', 'author-events-api' ),
			'menu_name'     => __( 'Event Categories',        'author-events-api' ),
		];
	}
}
