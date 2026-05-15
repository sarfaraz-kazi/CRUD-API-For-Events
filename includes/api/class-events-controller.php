<?php
/**
 * REST API controller for author_event posts.
 *
 * Route: /author-events/v1/events
 *
 * @package AuthorEvents\API
 */

declare( strict_types=1 );

namespace AuthorEvents\API;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Extends WP_REST_Controller to inherit:
 *   • get_endpoint_args_for_item_schema() — auto-builds args from JSON Schema.
 *   • add_additional_fields_schema()      — allows third-party field extension.
 *   • filter_response_by_context()        — strips fields not valid for context.
 *   • prepare_response_for_collection()   — strips envelope for embedded items.
 *   • get_context_param()                 — standardised context arg.
 */
class EventsController extends \WP_REST_Controller {

	/** @var array<string,mixed>|null Cached item schema. */
	protected ?array $schema = null;

	public function __construct() {
		$this->namespace = AUTHOR_EVENTS_API_NS;
		$this->rest_base = 'events';
	}

	// =========================================================================
	// Route registration
	// =========================================================================

	public function register_routes(): void {
		// Collection  →  GET /events  |  POST /events
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_items' ],
					'permission_callback' => [ $this, 'get_items_permissions_check' ],
					'args'                => $this->get_collection_params(),
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'create_item' ],
					'permission_callback' => [ $this, 'create_item_permissions_check' ],
					'args'                => $this->get_endpoint_args_for_item_schema( \WP_REST_Server::CREATABLE ),
				],
				'schema' => [ $this, 'get_public_item_schema' ],
			]
		);

		// Single item  →  GET|PUT|PATCH|DELETE /events/{id}
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			[
				'args' => [
					'id' => [
						'description'       => __( 'Unique identifier for the event.', 'author-events-api' ),
						'type'              => 'integer',
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					],
				],
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_item' ],
					'permission_callback' => [ $this, 'get_item_permissions_check' ],
					'args'                => [
						'context' => $this->get_context_param( [ 'default' => 'view' ] ),
					],
				],
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => [ $this, 'update_item' ],
					'permission_callback' => [ $this, 'update_item_permissions_check' ],
					'args'                => $this->get_endpoint_args_for_item_schema( \WP_REST_Server::EDITABLE ),
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'delete_item' ],
					'permission_callback' => [ $this, 'delete_item_permissions_check' ],
					'args'                => [
						'force' => [
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Permanently delete the event instead of moving it to trash.', 'author-events-api' ),
						],
					],
				],
				'schema' => [ $this, 'get_public_item_schema' ],
			]
		);
	}

	// =========================================================================
	// Permission callbacks
	// =========================================================================

	/**
	 * All permission checks share the same capability requirement (manage_options).
	 * Having separate methods per endpoint makes it trivial to loosen one
	 * endpoint independently (e.g. allow public GET reads in future).
	 */
	public function get_items_permissions_check( \WP_REST_Request $request ): bool|\WP_Error {
		return $this->assert_admin_cap( 'list events' );
	}

	public function get_item_permissions_check( \WP_REST_Request $request ): bool|\WP_Error {
		$check = $this->assert_admin_cap( 'view event' );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return $this->resolve_post( (int) $request['id'] );
	}

	public function create_item_permissions_check( \WP_REST_Request $request ): bool|\WP_Error {
		return $this->assert_admin_cap( 'create events' );
	}

	public function update_item_permissions_check( \WP_REST_Request $request ): bool|\WP_Error {
		$check = $this->assert_admin_cap( 'update events' );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return $this->resolve_post( (int) $request['id'] );
	}

	public function delete_item_permissions_check( \WP_REST_Request $request ): bool|\WP_Error {
		$check = $this->assert_admin_cap( 'delete events' );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return $this->resolve_post( (int) $request['id'] );
	}

	// =========================================================================
	// Endpoint handlers
	// =========================================================================

	/**
	 * GET /events[?date=YYYY-MM-DD][?category=slug][?page=n][?per_page=n]
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ): \WP_REST_Response|\WP_Error {
		$query_args = [
			'post_type'      => AUTHOR_EVENTS_CPT,
			'post_status'    => 'publish',
			'posts_per_page' => (int) ( $request->get_param( 'per_page' ) ?? 10 ),
			'paged'          => (int) ( $request->get_param( 'page' ) ?? 1 ),
			'orderby'        => 'meta_value',
			'order'          => 'ASC',
			'meta_key'       => AUTHOR_EVENTS_META_START, // phpcs:ignore WordPress.DB.SlowDBQuery
			'no_found_rows'  => false,
		];

		// ---- Date filter ------------------------------------------------
		$date = $request->get_param( 'date' );
		if ( $date !== null ) {
			// Validated upstream by validate_callback; guard belt-and-suspenders.
			if ( ! $this->is_valid_date( (string) $date ) ) {
				return new \WP_Error(
					'rest_invalid_param',
					__( 'Invalid date format. Expected YYYY-MM-DD.', 'author-events-api' ),
					[ 'status' => 400 ]
				);
			}

			/*
			 * Stored format: Y-m-d\TH:i:s  (ISO 8601, lexicographically sortable)
			 * BETWEEN with CHAR type performs a safe string comparison.
			 */
			$query_args['meta_query'] = [ // phpcs:ignore WordPress.DB.SlowDBQuery
				[
					'key'     => AUTHOR_EVENTS_META_START,
					'value'   => [ $date . 'T00:00:00', $date . 'T23:59:59' ],
					'compare' => 'BETWEEN',
					'type'    => 'CHAR',
				],
			];
		}

		// ---- Category filter --------------------------------------------
		$category = $request->get_param( 'category' );
		if ( $category !== null && $category !== '' ) {
			$query_args['tax_query'] = [ // phpcs:ignore WordPress.DB.SlowDBQuery
				[
					'taxonomy' => AUTHOR_EVENTS_TAXONOMY,
					'field'    => 'slug',
					'terms'    => sanitize_title( (string) $category ),
				],
			];
		}

		$query = new \WP_Query( $query_args );

		$events = [];
		foreach ( $query->posts as $post ) {
			$item     = $this->prepare_item_for_response( $post, $request );
			$events[] = $this->prepare_response_for_collection( $item );
		}

		$response = rest_ensure_response( $events );
		$response->header( 'X-WP-Total',      (string) $query->found_posts );
		$response->header( 'X-WP-TotalPages', (string) $query->max_num_pages );

		return $response;
	}

	/**
	 * GET /events/{id}
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ): \WP_REST_Response|\WP_Error {
		$post = $this->resolve_post( (int) $request['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return $this->prepare_item_for_response( $post, $request );
	}

	/**
	 * POST /events
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ): \WP_REST_Response|\WP_Error {
		$prepared = $this->prepare_item_for_database( $request );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$post_id = wp_insert_post( wp_slash( (array) $prepared ), true );
		if ( is_wp_error( $post_id ) ) {
			$post_id->add_data( [ 'status' => 500 ] );
			return $post_id;
		}

		$this->persist_meta( $post_id, $request );
		$this->persist_taxonomy( $post_id, $request );

		$post     = get_post( $post_id );
		$response = $this->prepare_item_for_response( $post, $request );
		$response->set_status( 201 );
		$response->header(
			'Location',
			rest_url( trailingslashit( $this->namespace . '/' . $this->rest_base ) . $post_id )
		);

		return $response;
	}

	/**
	 * PUT|PATCH /events/{id}
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ): \WP_REST_Response|\WP_Error {
		$post = $this->resolve_post( (int) $request['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$prepared = $this->prepare_item_for_database( $request );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$prepared->ID = $post->ID;
		$post_id      = wp_update_post( wp_slash( (array) $prepared ), true );
		if ( is_wp_error( $post_id ) ) {
			$post_id->add_data( [ 'status' => 500 ] );
			return $post_id;
		}

		$this->persist_meta( $post_id, $request );
		$this->persist_taxonomy( $post_id, $request );

		return $this->prepare_item_for_response( get_post( $post_id ), $request );
	}

	/**
	 * DELETE /events/{id}[?force=true]
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ): \WP_REST_Response|\WP_Error {
		$post = $this->resolve_post( (int) $request['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$force    = (bool) $request->get_param( 'force' );
		$previous = $this->prepare_item_for_response( $post, $request );
		$result   = wp_delete_post( $post->ID, $force );

		if ( ! $result ) {
			return new \WP_Error(
				'rest_cannot_delete',
				__( 'The event could not be deleted.', 'author-events-api' ),
				[ 'status' => 500 ]
			);
		}

		return rest_ensure_response(
			[
				'deleted'  => true,
				'previous' => $previous->get_data(),
			]
		);
	}

	// =========================================================================
	// Data preparation
	// =========================================================================

	/**
	 * Maps REST request data to a plain object suitable for wp_insert/update_post.
	 *
	 * Cross-field business rule (end_date ≥ start_date) lives here because
	 * JSON Schema alone cannot express cross-property constraints.
	 *
	 * @param \WP_REST_Request $request
	 * @return \stdClass|\WP_Error
	 */
	protected function prepare_item_for_database( $request ): \stdClass|\WP_Error {
		$prepared               = new \stdClass();
		$prepared->post_type    = AUTHOR_EVENTS_CPT;
		$prepared->post_status  = 'publish';

		if ( isset( $request['title'] ) ) {
			$prepared->post_title = sanitize_text_field( (string) $request['title'] );
		}

		if ( isset( $request['description'] ) ) {
			$prepared->post_content = wp_kses_post( (string) $request['description'] );
		}

		if ( isset( $request['status'] ) ) {
			$allowed_statuses = [ 'publish', 'draft', 'pending', 'private' ];
			if ( in_array( $request['status'], $allowed_statuses, true ) ) {
				$prepared->post_status = $request['status'];
			}
		}

		// Cross-field validation: end must not precede start.
		$start = $request->get_param( 'start_date' );
		$end   = $request->get_param( 'end_date' );
		if ( $start !== null && $end !== null ) {
			$ts_start = strtotime( (string) $start );
			$ts_end   = strtotime( (string) $end );
			if ( $ts_start !== false && $ts_end !== false && $ts_end < $ts_start ) {
				return new \WP_Error(
					'rest_invalid_param',
					__( 'end_date must be on or after start_date.', 'author-events-api' ),
					[ 'status' => 400 ]
				);
			}
		}

		return apply_filters( 'author_events_rest_pre_insert_event', $prepared, $request );
	}

	/**
	 * Transforms a WP_Post into the canonical REST response shape.
	 *
	 * Supports 'view', 'edit', and 'embed' contexts per WP REST convention.
	 *
	 * @param \WP_Post         $item    Post object.
	 * @param \WP_REST_Request $request Current request.
	 * @return \WP_REST_Response
	 */
	public function prepare_item_for_response( $item, $request ): \WP_REST_Response {
		$post    = $item;
		$context = (string) ( $request->get_param( 'context' ) ?? 'view' );

		$category_terms = wp_get_post_terms( $post->ID, AUTHOR_EVENTS_TAXONOMY, [ 'fields' => 'names' ] );
		$category       = ( ! is_wp_error( $category_terms ) && ! empty( $category_terms ) )
			? $category_terms[0]
			: '';

		$data = [
			'id'            => $post->ID,
			'title'         => $post->post_title,
			'description'   => 'edit' === $context
				? $post->post_content
				: apply_filters( 'the_content', $post->post_content ),
			'category'      => $category,
			'start_date'    => (string) get_post_meta( $post->ID, AUTHOR_EVENTS_META_START, true ),
			'end_date'      => (string) get_post_meta( $post->ID, AUTHOR_EVENTS_META_END,   true ),
			'status'        => $post->post_status,
			'date_created'  => $post->post_date_gmt,
			'date_modified' => $post->post_modified_gmt,
		];

		$data     = $this->add_additional_fields_to_object( $data, $request );
		$data     = $this->filter_response_by_context( $data, $context );
		$response = rest_ensure_response( $data );
		$response->add_links( $this->prepare_links( $post ) );

		return apply_filters( 'author_events_rest_prepare_event', $response, $post, $request );
	}

	/**
	 * Builds HATEOAS _links block for a single event.
	 *
	 * @param \WP_Post $post
	 * @return array<string,array<int,array<string,string>>>
	 */
	protected function prepare_links( \WP_Post $post ): array {
		$base = $this->namespace . '/' . $this->rest_base;

		return [
			'self'       => [ [ 'href' => rest_url( trailingslashit( $base ) . $post->ID ) ] ],
			'collection' => [ [ 'href' => rest_url( $base ) ] ],
		];
	}

	// =========================================================================
	// JSON Schema
	// =========================================================================

	/**
	 * Returns the full JSON Schema for an author_event resource.
	 *
	 * WP_REST_Controller::get_endpoint_args_for_item_schema() reads this schema
	 * to automatically build the 'args' array for each route, including type
	 * coercion, sanitize_callback, and required validation — eliminating the
	 * need to duplicate validation logic per-endpoint.
	 *
	 * @return array<string,mixed>
	 */
	public function get_item_schema(): array {
		if ( $this->schema !== null ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

		$this->schema = [
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => AUTHOR_EVENTS_CPT,
			'type'       => 'object',
			'properties' => [

				'id' => [
					'description' => __( 'Unique identifier for the event.', 'author-events-api' ),
					'type'        => 'integer',
					'context'     => [ 'view', 'edit', 'embed' ],
					'readonly'    => true,
				],

				'title' => [
					'description' => __( 'The title of the event.', 'author-events-api' ),
					'type'        => 'string',
					'context'     => [ 'view', 'edit', 'embed' ],
					'minLength'   => 1,
					'maxLength'   => 200,
					'required'    => true,
					'arg_options' => [
						'sanitize_callback' => 'sanitize_text_field',
					],
				],

				'description' => [
					'description' => __( 'Full HTML description of the event.', 'author-events-api' ),
					'type'        => 'string',
					'context'     => [ 'view', 'edit' ],
					'default'     => '',
					'arg_options' => [
						'sanitize_callback' => 'wp_kses_post',
					],
				],

				'category' => [
					'description' => __( 'Category name or slug for the event.', 'author-events-api' ),
					'type'        => 'string',
					'context'     => [ 'view', 'edit', 'embed' ],
					'default'     => '',
					'arg_options' => [
						'sanitize_callback' => 'sanitize_text_field',
					],
				],

				'start_date' => [
					'description' => __( 'Event start date and time (ISO 8601: YYYY-MM-DDTHH:MM:SS).', 'author-events-api' ),
					'type'        => 'string',
					'format'      => 'date-time',
					'context'     => [ 'view', 'edit', 'embed' ],
					'required'    => true,
					'arg_options' => [
						'validate_callback' => [ $this, 'validate_datetime_param' ],
						'sanitize_callback' => 'sanitize_text_field',
					],
				],

				'end_date' => [
					'description' => __( 'Event end date and time (ISO 8601: YYYY-MM-DDTHH:MM:SS).', 'author-events-api' ),
					'type'        => 'string',
					'format'      => 'date-time',
					'context'     => [ 'view', 'edit', 'embed' ],
					'required'    => true,
					'arg_options' => [
						'validate_callback' => [ $this, 'validate_datetime_param' ],
						'sanitize_callback' => 'sanitize_text_field',
					],
				],

				'status' => [
					'description' => __( 'Publication status of the event.', 'author-events-api' ),
					'type'        => 'string',
					'enum'        => [ 'publish', 'draft', 'pending', 'private' ],
					'context'     => [ 'view', 'edit' ],
					'default'     => 'publish',
				],

				'date_created' => [
					'description' => __( 'UTC date the event was created (ISO 8601).', 'author-events-api' ),
					'type'        => 'string',
					'format'      => 'date-time',
					'context'     => [ 'view', 'edit' ],
					'readonly'    => true,
				],

				'date_modified' => [
					'description' => __( 'UTC date the event was last modified (ISO 8601).', 'author-events-api' ),
					'type'        => 'string',
					'format'      => 'date-time',
					'context'     => [ 'view', 'edit' ],
					'readonly'    => true,
				],

			],
		];

		return $this->add_additional_fields_schema( $this->schema );
	}

	// =========================================================================
	// Collection query parameters
	// =========================================================================

	/**
	 * Extends the default WP_REST_Controller collection params with
	 * plugin-specific filters (date, category).
	 *
	 * @return array<string,mixed>
	 */
	public function get_collection_params(): array {
		$params = parent::get_collection_params();

		$params['per_page']['maximum'] = 100;
		$params['per_page']['default'] = 10;

		$params['date'] = [
			'description'       => __( 'Filter events whose start date falls on this day (YYYY-MM-DD).', 'author-events-api' ),
			'type'              => 'string',
			'format'            => 'date',
			'sanitize_callback' => 'sanitize_text_field',
			'validate_callback' => [ $this, 'validate_date_param' ],
		];

		$params['category'] = [
			'description'       => __( 'Filter events by event_category slug.', 'author-events-api' ),
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_title',
		];

		return $params;
	}

	// =========================================================================
	// Validation callbacks (public — used by register_routes arg arrays)
	// =========================================================================

	/**
	 * Validates that a value is a well-formed YYYY-MM-DD date string.
	 *
	 * @param mixed            $value  Incoming param value.
	 * @param \WP_REST_Request $request
	 * @param string           $param  Parameter key.
	 * @return true|\WP_Error
	 */
	public function validate_date_param( $value, \WP_REST_Request $request, string $param ): true|\WP_Error {
		if ( ! $this->is_valid_date( (string) $value ) ) {
			return new \WP_Error(
				'rest_invalid_param',
				/* translators: %s: parameter name */
				sprintf( __( 'Invalid date format for %s. Expected YYYY-MM-DD.', 'author-events-api' ), $param ),
				[ 'status' => 400 ]
			);
		}
		return true;
	}

	/**
	 * Validates that a value is a parseable ISO 8601 date-time string.
	 *
	 * @param mixed            $value
	 * @param \WP_REST_Request $request
	 * @param string           $param
	 * @return true|\WP_Error
	 */
	public function validate_datetime_param( $value, \WP_REST_Request $request, string $param ): true|\WP_Error {
		$ts = strtotime( (string) $value );
		if ( $ts === false ) {
			return new \WP_Error(
				'rest_invalid_param',
				/* translators: %s: parameter name */
				sprintf( __( 'Invalid date-time format for %s. Expected ISO 8601 (YYYY-MM-DDTHH:MM:SS).', 'author-events-api' ), $param ),
				[ 'status' => 400 ]
			);
		}
		return true;
	}

	// =========================================================================
	// Private helpers
	// =========================================================================

	/**
	 * Returns true or a standardised WP_Error when the current user lacks
	 * the manage_options capability.
	 *
	 * Uses rest_authorization_required_code() so the response is 401 when the
	 * user is not logged in, and 403 when they are logged in but unauthorised.
	 *
	 * @param string $action Human-readable action (used in the error message).
	 * @return true|\WP_Error
	 */
	private function assert_admin_cap( string $action ): true|\WP_Error {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				/* translators: %s: attempted action */
				sprintf( __( 'You do not have permission to %s.', 'author-events-api' ), $action ),
				[ 'status' => rest_authorization_required_code() ]
			);
		}
		return true;
	}

	/**
	 * Fetches and validates an author_event post by ID.
	 *
	 * @param int $id Post ID.
	 * @return \WP_Post|\WP_Error
	 */
	private function resolve_post( int $id ): \WP_Post|\WP_Error {
		$post = get_post( $id );

		if ( ! $post instanceof \WP_Post || $post->post_type !== AUTHOR_EVENTS_CPT ) {
			return new \WP_Error(
				'rest_event_not_found',
				__( 'No event found with that ID.', 'author-events-api' ),
				[ 'status' => 404 ]
			);
		}

		if ( 'trash' === $post->post_status ) {
			return new \WP_Error(
				'rest_event_trashed',
				__( 'The requested event is in the trash.', 'author-events-api' ),
				[ 'status' => 410 ]
			);
		}

		return $post;
	}

	/**
	 * Persists start_date and end_date post meta when present in the request.
	 */
	private function persist_meta( int $post_id, \WP_REST_Request $request ): void {
		$start = $request->get_param( 'start_date' );
		if ( $start !== null ) {
			update_post_meta( $post_id, AUTHOR_EVENTS_META_START, sanitize_text_field( (string) $start ) );
		}

		$end = $request->get_param( 'end_date' );
		if ( $end !== null ) {
			update_post_meta( $post_id, AUTHOR_EVENTS_META_END, sanitize_text_field( (string) $end ) );
		}
	}

	/**
	 * Creates (if needed) and assigns the event_category taxonomy term.
	 */
	private function persist_taxonomy( int $post_id, \WP_REST_Request $request ): void {
		$category = $request->get_param( 'category' );
		if ( $category === null || $category === '' ) {
			return;
		}

		$category = sanitize_text_field( (string) $category );
		$existing = term_exists( $category, AUTHOR_EVENTS_TAXONOMY );
		$term     = $existing ?? wp_insert_term( $category, AUTHOR_EVENTS_TAXONOMY );

		if ( ! is_wp_error( $term ) && isset( $term['term_id'] ) ) {
			wp_set_post_terms( $post_id, [ (int) $term['term_id'] ], AUTHOR_EVENTS_TAXONOMY );
		}
	}

	/**
	 * Returns true when $date is a correctly zero-padded YYYY-MM-DD string.
	 */
	private function is_valid_date( string $date ): bool {
		$dt = \DateTimeImmutable::createFromFormat( 'Y-m-d', $date );
		return $dt !== false && $dt->format( 'Y-m-d' ) === $date;
	}
}
