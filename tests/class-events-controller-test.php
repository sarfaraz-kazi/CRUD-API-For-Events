<?php
/**
 * Test suite for the Author Events REST API controller.
 *
 * Run from plugin root:
 *   WP_TESTS_DIR=/path/to/wp-tests vendor/bin/phpunit
 *
 * @package AuthorEvents\Tests
 * @covers  \AuthorEvents\API\EventsController
 */

declare( strict_types=1 );

namespace AuthorEvents\Tests;

/**
 * Extends WP_Test_REST_TestCase which:
 *   • Boots a real WP_REST_Server before each test.
 *   • Exposes $this->server for dispatching requests.
 *   • Provides assertErrorResponse() for asserting WP_Error shapes.
 */
class EventsControllerTest extends \WP_Test_REST_TestCase {

	private const ROUTE_BASE = '/author-events/v1/events';

	/** @var \WP_User Administrator with manage_options cap. */
	private \WP_User $admin;

	/** @var \WP_User Subscriber with no elevated caps. */
	private \WP_User $subscriber;

	/** @var int[] IDs of the three seeded events. */
	private array $event_ids = [];

	// =========================================================================
	// Fixtures
	// =========================================================================

	protected function setUp(): void {
		parent::setUp();

		$this->admin = $this->factory()->user->create_and_get( [ 'role' => 'administrator' ] );
		$this->subscriber = $this->factory()->user->create_and_get( [ 'role' => 'subscriber' ] );

		$this->event_ids = $this->seed_events();
	}

	protected function tearDown(): void {
		foreach ( $this->event_ids as $id ) {
			wp_delete_post( $id, true );
		}
		$this->event_ids = [];

		wp_set_current_user( 0 );

		parent::tearDown();
	}

	/**
	 * Creates three deterministic events that the date-filter tests rely on:
	 *   - events[0] and events[2] share start date 2025-06-15
	 *   - events[1] has start date 2025-07-20
	 *
	 * @return int[]
	 */
	private function seed_events(): array {
		$fixtures = [
			[
				'title'    => 'Book Launch: The Digital Age',
				'start'    => '2025-06-15T09:00:00',
				'end'      => '2025-06-15T11:00:00',
				'category' => 'book-launch',
			],
			[
				'title'    => 'Writing Workshop: Science Fiction',
				'start'    => '2025-07-20T14:00:00',
				'end'      => '2025-07-20T17:00:00',
				'category' => 'workshop',
			],
			[
				'title'    => 'Author Reading: Poetry Night',
				'start'    => '2025-06-15T18:00:00',
				'end'      => '2025-06-15T20:00:00',
				'category' => 'reading',
			],
		];

		$ids = [];
		foreach ( $fixtures as $f ) {
			$post_id = wp_insert_post( [
				'post_title'  => $f['title'],
				'post_type'   => AUTHOR_EVENTS_CPT,
				'post_status' => 'publish',
			] );

			update_post_meta( $post_id, AUTHOR_EVENTS_META_START, $f['start'] );
			update_post_meta( $post_id, AUTHOR_EVENTS_META_END,   $f['end'] );

			$term = term_exists( $f['category'], AUTHOR_EVENTS_TAXONOMY );
			if ( ! $term ) {
				$term = wp_insert_term( $f['category'], AUTHOR_EVENTS_TAXONOMY );
			}
			if ( ! is_wp_error( $term ) && isset( $term['term_id'] ) ) {
				wp_set_post_terms( $post_id, [ (int) $term['term_id'] ], AUTHOR_EVENTS_TAXONOMY );
			}

			$ids[] = (int) $post_id;
		}

		return $ids;
	}

	/**
	 * Convenience wrapper: sets the current user, builds a REST request,
	 * and dispatches it through the real REST server.
	 *
	 * @param string        $method  HTTP method.
	 * @param string        $path    Route path (e.g. '/author-events/v1/events').
	 * @param array<string,mixed> $params  Query params for GET; body params otherwise.
	 * @param \WP_User|null $user    User to authenticate as (null = logged out).
	 * @return \WP_REST_Response
	 */
	private function dispatch(
		string $method,
		string $path,
		array $params = [],
		?\WP_User $user = null
	): \WP_REST_Response {
		wp_set_current_user( $user !== null ? $user->ID : 0 );

		$request = new \WP_REST_Request( $method, $path );

		if ( strtoupper( $method ) === 'GET' ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
			// Allow query params too (e.g. ?force=true on DELETE).
			if ( ! empty( $params ) ) {
				$request->set_query_params( $params );
			}
		}

		return $this->server->dispatch( $request );
	}

	// =========================================================================
	// Test group 1 — Authentication & authorisation
	// =========================================================================

	/**
	 * @test
	 * An anonymous (logged-out) user must receive 401 on GET /events.
	 */
	public function test_unauthenticated_list_returns_401_or_403(): void {
		$response = $this->dispatch( 'GET', self::ROUTE_BASE );

		$this->assertContains(
			$response->get_status(),
			[ 401, 403 ],
			'Anonymous GET /events should be refused with 401 or 403.'
		);
	}

	/**
	 * @test
	 * A logged-in subscriber (without manage_options) must be refused.
	 */
	public function test_subscriber_list_returns_403(): void {
		$response = $this->dispatch( 'GET', self::ROUTE_BASE, [], $this->subscriber );

		$this->assertContains(
			$response->get_status(),
			[ 401, 403 ],
			'Subscriber GET /events should be refused with 401 or 403.'
		);
	}

	/**
	 * @test
	 * An anonymous user must receive 401 on POST /events.
	 */
	public function test_unauthenticated_create_returns_401_or_403(): void {
		$response = $this->dispatch( 'POST', self::ROUTE_BASE, [
			'title'      => 'Sneaky Event',
			'start_date' => '2025-08-01T10:00:00',
			'end_date'   => '2025-08-01T12:00:00',
		] );

		$this->assertContains(
			$response->get_status(),
			[ 401, 403 ],
			'Anonymous POST /events should be refused with 401 or 403.'
		);
	}

	/**
	 * @test
	 * A subscriber must be refused on DELETE /events/{id}.
	 */
	public function test_subscriber_delete_returns_403(): void {
		$response = $this->dispatch(
			'DELETE',
			self::ROUTE_BASE . '/' . $this->event_ids[0],
			[ 'force' => true ],
			$this->subscriber
		);

		$this->assertContains(
			$response->get_status(),
			[ 401, 403 ],
			'Subscriber DELETE /events/{id} should be refused with 401 or 403.'
		);
	}

	// =========================================================================
	// Test group 2 — Admin POST creates an event (with DB verification)
	// =========================================================================

	/**
	 * @test
	 * An authenticated admin can create an event; the response and the
	 * underlying database row must both contain the submitted data.
	 */
	public function test_admin_creates_event_returns_201_and_verifies_db(): void {
		$payload = [
			'title'       => 'Annual Author Summit 2025',
			'description' => '<p>Gathering of published authors.</p>',
			'category'    => 'summit',
			'start_date'  => '2025-09-10T09:00:00',
			'end_date'    => '2025-09-10T17:00:00',
		];

		$response = $this->dispatch( 'POST', self::ROUTE_BASE, $payload, $this->admin );

		// --- HTTP layer ---
		$this->assertSame( 201, $response->get_status(), 'Creating an event must return HTTP 201 Created.' );

		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'id', $data );
		$this->assertGreaterThan( 0, $data['id'] );
		$this->assertSame( $payload['title'],      $data['title'] );
		$this->assertSame( $payload['start_date'], $data['start_date'] );
		$this->assertSame( $payload['end_date'],   $data['end_date'] );
		$this->assertSame( $payload['category'],   $data['category'] );

		// --- Location header ---
		$location = $response->get_headers()['Location'] ?? '';
		$this->assertStringContainsString( (string) $data['id'], $location, 'Location header must reference the new event ID.' );

		// --- Database verification ---
		$post_id = (int) $data['id'];
		$post    = get_post( $post_id );

		$this->assertInstanceOf( \WP_Post::class, $post, 'Post must exist in the database.' );
		$this->assertSame( AUTHOR_EVENTS_CPT,       $post->post_type );
		$this->assertSame( $payload['title'],        $post->post_title );
		$this->assertSame( 'publish',                $post->post_status );

		$this->assertSame(
			$payload['start_date'],
			get_post_meta( $post_id, AUTHOR_EVENTS_META_START, true ),
			'start_date meta in the DB must match the submitted value.'
		);
		$this->assertSame(
			$payload['end_date'],
			get_post_meta( $post_id, AUTHOR_EVENTS_META_END, true ),
			'end_date meta in the DB must match the submitted value.'
		);

		// --- Taxonomy ---
		$terms = wp_get_post_terms( $post_id, AUTHOR_EVENTS_TAXONOMY, [ 'fields' => 'names' ] );
		$this->assertContains( $payload['category'], $terms, 'Category term must be assigned.' );

		// Cleanup
		wp_delete_post( $post_id, true );
	}

	/**
	 * @test
	 * Submitting end_date before start_date must return 400 Bad Request.
	 */
	public function test_create_with_end_before_start_returns_400(): void {
		$response = $this->dispatch( 'POST', self::ROUTE_BASE, [
			'title'      => 'Bad Dates Event',
			'start_date' => '2025-09-10T17:00:00',
			'end_date'   => '2025-09-10T09:00:00', // intentionally before start
		], $this->admin );

		$this->assertSame( 400, $response->get_status(), 'end_date before start_date should return HTTP 400.' );
	}

	/**
	 * @test
	 * Missing required 'title' field must return 400.
	 */
	public function test_create_without_required_title_returns_400(): void {
		$response = $this->dispatch( 'POST', self::ROUTE_BASE, [
			'start_date' => '2025-09-10T09:00:00',
			'end_date'   => '2025-09-10T17:00:00',
		], $this->admin );

		$this->assertSame( 400, $response->get_status(), 'Missing required title should return HTTP 400.' );
	}

	// =========================================================================
	// Test group 3 — GET /events?date=YYYY-MM-DD filters by start date
	// =========================================================================

	/**
	 * @test
	 * ?date=2025-06-15 must return exactly the two events seeded on that date,
	 * and every returned event's start_date must begin with '2025-06-15'.
	 */
	public function test_date_filter_returns_only_matching_events(): void {
		$response = $this->dispatch( 'GET', self::ROUTE_BASE, [ 'date' => '2025-06-15' ], $this->admin );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertCount( 2, $data, 'Exactly 2 of the 3 seeded events start on 2025-06-15.' );

		foreach ( $data as $event ) {
			$this->assertStringStartsWith(
				'2025-06-15',
				$event['start_date'],
				"Every filtered event start_date must begin with '2025-06-15'."
			);
		}
	}

	/**
	 * @test
	 * ?date=2025-07-20 must return only the one Workshop event.
	 */
	public function test_date_filter_single_match(): void {
		$response = $this->dispatch( 'GET', self::ROUTE_BASE, [ 'date' => '2025-07-20' ], $this->admin );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertCount( 1, $data, 'Exactly 1 seeded event starts on 2025-07-20.' );
		$this->assertStringStartsWith( '2025-07-20', $data[0]['start_date'] );
	}

	/**
	 * @test
	 * A date that matches no events must return an empty array (not a 404).
	 */
	public function test_date_filter_no_match_returns_empty_array(): void {
		$response = $this->dispatch( 'GET', self::ROUTE_BASE, [ 'date' => '2030-01-01' ], $this->admin );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 0, $response->get_data() );
	}

	/**
	 * @test
	 * A malformed date value must return 400 Bad Request.
	 */
	public function test_date_filter_invalid_format_returns_400(): void {
		$response = $this->dispatch( 'GET', self::ROUTE_BASE, [ 'date' => 'not-a-date' ], $this->admin );

		$this->assertSame( 400, $response->get_status(), 'A non-date value for ?date must return HTTP 400.' );
	}

	/**
	 * @test
	 * Calling GET /events without a date filter must return all seeded events.
	 */
	public function test_list_without_filter_returns_all_events(): void {
		$response = $this->dispatch( 'GET', self::ROUTE_BASE, [], $this->admin );

		$this->assertSame( 200, $response->get_status() );
		$this->assertGreaterThanOrEqual( 3, count( $response->get_data() ) );
	}

	// =========================================================================
	// Test group 4 — Full CRUD smoke tests
	// =========================================================================

	/**
	 * @test
	 * GET /events/{id} returns the correct event.
	 */
	public function test_get_single_event(): void {
		$event_id = $this->event_ids[0];
		$response = $this->dispatch( 'GET', self::ROUTE_BASE . '/' . $event_id, [], $this->admin );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( $event_id, $data['id'] );
		$this->assertSame( 'Book Launch: The Digital Age', $data['title'] );
	}

	/**
	 * @test
	 * GET /events/999999 on a non-existent event must return 404.
	 */
	public function test_get_nonexistent_event_returns_404(): void {
		$response = $this->dispatch( 'GET', self::ROUTE_BASE . '/999999', [], $this->admin );

		$this->assertSame( 404, $response->get_status() );
	}

	/**
	 * @test
	 * PUT /events/{id} updates the post in WordPress and the database.
	 */
	public function test_admin_updates_event(): void {
		$event_id = $this->event_ids[0];

		$response = $this->dispatch(
			'PUT',
			self::ROUTE_BASE . '/' . $event_id,
			[
				'title'      => 'Updated: Book Launch 2025',
				'start_date' => '2025-06-15T10:00:00',
				'end_date'   => '2025-06-15T12:00:00',
			],
			$this->admin
		);

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 'Updated: Book Launch 2025', $data['title'] );

		// DB verification
		$post = get_post( $event_id );
		$this->assertSame( 'Updated: Book Launch 2025', $post->post_title );
		$this->assertSame( '2025-06-15T10:00:00', get_post_meta( $event_id, AUTHOR_EVENTS_META_START, true ) );
	}

	/**
	 * @test
	 * DELETE /events/{id}?force=true permanently removes the post.
	 */
	public function test_admin_force_deletes_event(): void {
		// Create a disposable event.
		$tmp_id = (int) wp_insert_post( [
			'post_title'  => 'Disposable Event',
			'post_type'   => AUTHOR_EVENTS_CPT,
			'post_status' => 'publish',
		] );
		update_post_meta( $tmp_id, AUTHOR_EVENTS_META_START, '2025-10-01T09:00:00' );
		update_post_meta( $tmp_id, AUTHOR_EVENTS_META_END,   '2025-10-01T10:00:00' );

		$response = $this->dispatch(
			'DELETE',
			self::ROUTE_BASE . '/' . $tmp_id,
			[ 'force' => true ],
			$this->admin
		);

		$this->assertSame( 200, $response->get_status() );

		$body = $response->get_data();
		$this->assertTrue( $body['deleted'] );
		$this->assertArrayHasKey( 'previous', $body );

		// Verify permanent deletion.
		$this->assertNull( get_post( $tmp_id ), 'Force-deleted post should no longer exist.' );
	}

	// =========================================================================
	// Test group 5 — Response contract
	// =========================================================================

	/**
	 * @test
	 * Collection responses must include pagination headers.
	 */
	public function test_collection_includes_pagination_headers(): void {
		$response = $this->dispatch( 'GET', self::ROUTE_BASE, [], $this->admin );

		$headers = $response->get_headers();
		$this->assertArrayHasKey( 'X-WP-Total',      $headers );
		$this->assertArrayHasKey( 'X-WP-TotalPages',  $headers );
		$this->assertGreaterThanOrEqual( 3, (int) $headers['X-WP-Total'] );
	}

	/**
	 * @test
	 * Single-item responses must include HATEOAS self and collection links.
	 */
	public function test_single_item_includes_hateoas_links(): void {
		$event_id = $this->event_ids[0];
		$response = $this->dispatch( 'GET', self::ROUTE_BASE . '/' . $event_id, [], $this->admin );

		$links = $response->get_links();
		$this->assertArrayHasKey( 'self',       $links, "Response must contain a 'self' link." );
		$this->assertArrayHasKey( 'collection', $links, "Response must contain a 'collection' link." );
	}

	/**
	 * @test
	 * Every item in the collection must expose the required schema properties.
	 */
	public function test_response_shape_matches_schema(): void {
		$response   = $this->dispatch( 'GET', self::ROUTE_BASE, [], $this->admin );
		$data       = $response->get_data();
		$required   = [ 'id', 'title', 'start_date', 'end_date', 'status', 'category' ];

		$this->assertNotEmpty( $data );
		foreach ( $required as $field ) {
			$this->assertArrayHasKey( $field, $data[0], "Response item must contain field '{$field}'." );
		}
	}
}
