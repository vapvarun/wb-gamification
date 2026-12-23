<?php
/**
 * REST API: Webhooks Controller
 *
 * CRUD management for outbound webhook registrations.
 *
 * GET    /wb-gamification/v1/webhooks              List registered webhooks
 * POST   /wb-gamification/v1/webhooks              Register a new webhook
 * GET    /wb-gamification/v1/webhooks/{id}         Get single webhook
 * PUT    /wb-gamification/v1/webhooks/{id}         Update a webhook
 * DELETE /wb-gamification/v1/webhooks/{id}         Remove a webhook
 * GET    /wb-gamification/v1/webhooks/{id}/log     Delivery log (last 50)
 * DELETE /wb-gamification/v1/webhooks/{id}/log     Clear delivery log
 *
 * All endpoints require manage_options.
 *
 * Webhook events available:
 *   points_awarded | badge_earned | level_changed
 *   streak_milestone | challenge_completed | kudos_given
 *
 * Each registered webhook stores a HMAC secret. Deliveries are signed
 * via WebhookDispatcher (X-WB-Gam-Signature: sha256=<hex>).
 *
 * @package WB_Gamification
 * @since   0.1.0
 */

namespace WBGam\API;

use WBGam\Engine\WebhookDispatcher;
use WP_REST_Controller;
use WP_REST_Response;
use WP_REST_Request;
use WP_REST_Server;
use WP_Error;

defined( 'ABSPATH' ) || exit;
// Silencing convention-driven false positives so Plugin Check signal stays clean:
// - WordPress.DB.DirectDatabaseQuery.DirectQuery + .NoCaching + .SchemaChange:
// this file performs custom-table work. .phpcs.xml already excludes these
// for the local WPCS gate; this annotation extends the same intent to
// Plugin Check's internal phpcs invocation.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery

/**
 * REST API controller for outbound webhook management.
 *
 * Handles CRUD for webhook registrations at GET|POST /wb-gamification/v1/webhooks
 * and GET|PUT|DELETE /wb-gamification/v1/webhooks/{id}.
 *
 * @package WB_Gamification
 * @since   0.1.0
 */
class WebhooksController extends WP_REST_Controller {

	/**
	 * REST API namespace.
	 *
	 * @var string
	 */
	protected $namespace = 'wb-gamification/v1';

	/**
	 * REST API route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'webhooks';

	/**
	 * Allowed webhook event types.
	 *
	 * @var string[]
	 */
	public const VALID_EVENTS = array(
		'points_awarded',
		'badge_earned',
		'level_changed',
		'streak_milestone',
		'challenge_completed',
		'kudos_given',
		// Added 1.4.1 (audit §G2) - RedemptionEngine fires
		// `wb_gam_points_redeemed`; WebhookDispatcher::on_redemption
		// now subscribes and dispatches this event type so Zapier /
		// Make / n8n integrations can react to redemptions.
		'redemption',
	);

	/**
	 * Register REST API routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// Collection.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'admin_check' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'admin_check' ),
					'args'                => $this->webhook_args(),
				),
				'schema' => array( $this, 'get_item_schema' ),
			)
		);

		// Single item.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'admin_check' ),
					'args'                => array(
						'id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'admin_check' ),
					'args'                => $this->webhook_args( required: false ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'admin_check' ),
				),
				'schema' => array( $this, 'get_item_schema' ),
			)
		);

		// Delivery log for a single webhook.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/log',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_delivery_log' ),
					'permission_callback' => array( $this, 'admin_check' ),
					'args'                => array(
						'id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'clear_delivery_log' ),
					'permission_callback' => array( $this, 'admin_check' ),
					'args'                => array(
						'id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
				),
			)
		);
	}

	// ── Callbacks ───────────────────────────────────────────────────────────────

	/**
	 * Retrieve all registered webhooks.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response Response containing registered webhooks.
	 */
	public function get_items( $request ): WP_REST_Response {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin-only webhook list; small, infrequently changed.
		$rows = $wpdb->get_results(
			"SELECT id, url, events, is_active, created_at FROM {$wpdb->prefix}wb_gam_webhooks ORDER BY id ASC",
			ARRAY_A
		) ?: array();

		return rest_ensure_response( array_map( array( $this, 'prepare_item' ), $rows ) );
	}

	/**
	 * Retrieve a single webhook by ID.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response on success, WP_Error on failure.
	 */
	public function get_item( $request ): WP_REST_Response|WP_Error {
		$row = $this->fetch_row( (int) $request['id'] );
		return $row
			? rest_ensure_response( $this->prepare_item( $row ) )
			: new WP_Error( 'rest_not_found', __( 'Webhook not found.', 'wb-gamification' ), array( 'status' => 404 ) );
	}

	/**
	 * Register a new outbound webhook.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response on success, WP_Error on failure.
	 */
	public function create_item( $request ): WP_REST_Response|WP_Error {
		global $wpdb;

		$events_json = wp_json_encode( $request['events'] );

		// Honour a secret the owner supplied, and generate one when they did not.
		//
		// This route used to generate one UNCONDITIONALLY and never look at `secret` at all -- while
		// the admin page rendered a Secret field, marked it `required`, and told the owner underneath
		// it that "if you leave this blank, a 32-byte random secret is generated for you". Three
		// contradictions in one control: it demanded a value, it said the value was optional, and it
		// threw the value away. An owner pointing this at an existing receiver typed the secret that
		// receiver already verifies against, and every delivery then failed its signature check for a
		// reason nothing on screen could explain.
		//
		$supplied = $this->supplied_secret( $request );
		if ( is_wp_error( $supplied ) ) {
			return $supplied;
		}

		$secret = '' !== $supplied ? $supplied : wp_generate_password( 32, false );

		$inserted = $wpdb->insert(
			$wpdb->prefix . 'wb_gam_webhooks',
			array(
				'url'        => esc_url_raw( $request['url'] ),
				'secret'     => $secret,
				'events'     => $events_json,
				'is_active'  => (int) rest_sanitize_boolean( $request['is_active'] ?? true ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%d', '%s' )
		);

		if ( ! $inserted ) {
			return new WP_Error( 'rest_insert_failed', __( 'Could not create webhook.', 'wb-gamification' ), array( 'status' => 500 ) );
		}

		$id = (int) $wpdb->insert_id; // Before any other $wpdb call can replace it.

		// A brand-new subscription must start receiving deliveries now, not whenever a cache decides.
		\WBGam\Engine\WebhookDispatcher::flush_cache();

		$row = $this->fetch_row( $id );
		// Return secret only on creation - not exposed in subsequent GET requests.
		$data           = $this->prepare_item( $row );
		$data['secret'] = $secret;

		return new WP_REST_Response( $data, 201 );
	}

	/**
	 * The signing secret sent with a request.
	 *
	 * It has to be long enough to be worth signing with; below that we would be letting someone
	 * weaken their own HMAC by accident.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return string|WP_Error '' when none was sent.
	 */
	private function supplied_secret( WP_REST_Request $request ): string|WP_Error {
		$supplied = trim( (string) $request->get_param( 'secret' ) );
		if ( '' === $supplied || strlen( $supplied ) >= 16 ) {
			return $supplied;
		}
		$message = __( 'The signing secret must be at least 16 characters. Leave it blank to have one generated.', 'wb-gamification' );
		return new WP_Error(
			'rest_secret_too_short',
			$message,
			// params names the field, so the admin form shows the reason next to it.
			array(
				'status' => 400,
				'params' => array( 'secret' => $message ),
			)
		);
	}

	/**
	 * Update an existing webhook registration.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response on success, WP_Error on failure.
	 */
	public function update_item( $request ): WP_REST_Response|WP_Error {
		global $wpdb;

		$id  = (int) $request['id'];
		$row = $this->fetch_row( $id );
		if ( ! $row ) {
			return new WP_Error( 'rest_not_found', __( 'Webhook not found.', 'wb-gamification' ), array( 'status' => 404 ) );
		}

		$data = array();
		if ( isset( $request['url'] ) ) {
			$data['url'] = esc_url_raw( $request['url'] );
		}
		if ( isset( $request['events'] ) ) {
			$data['events'] = wp_json_encode( $request['events'] );
		}
		if ( isset( $request['is_active'] ) ) {
			$data['is_active'] = (int) $request['is_active'];
		}
		$secret = $this->supplied_secret( $request ); // Blank keeps the one it has.
		if ( is_wp_error( $secret ) ) {
			return $secret;
		}
		if ( '' !== $secret ) {
			$data['secret'] = $secret;
		}

		if ( empty( $data ) ) {
			return rest_ensure_response( $this->prepare_item( $row ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- Write operation; no cache needed.
		$updated = $wpdb->update( $wpdb->prefix . 'wb_gam_webhooks', $data, array( 'id' => $id ) );
		if ( false === $updated ) {
			return new WP_Error( 'rest_update_failed', __( 'Could not update webhook.', 'wb-gamification' ), array( 'status' => 500 ) );
		}

		// The dispatcher caches the active-subscription list (it used to re-read it on every award).
		// Editing a webhook -- its URL, its events, or switching it off -- is exactly the moment that
		// cache becomes a lie.
		\WBGam\Engine\WebhookDispatcher::flush_cache();

		return rest_ensure_response( $this->prepare_item( $this->fetch_row( $id ) ) );
	}

	/**
	 * Delete a registered webhook.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response on success, WP_Error on failure.
	 */
	public function delete_item( $request ): WP_REST_Response|WP_Error {
		global $wpdb;

		$id  = (int) $request['id'];
		$row = $this->fetch_row( $id );
		if ( ! $row ) {
			return new WP_Error( 'rest_not_found', __( 'Webhook not found.', 'wb-gamification' ), array( 'status' => 404 ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- Write operation; no cache needed.
		$deleted = $wpdb->delete( $wpdb->prefix . 'wb_gam_webhooks', array( 'id' => $id ), array( '%d' ) );
		if ( false === $deleted ) {
			return new WP_Error( 'rest_delete_failed', __( 'Could not delete webhook.', 'wb-gamification' ), array( 'status' => 500 ) );
		}

		// A deleted webhook that keeps receiving deliveries is worse than one that never existed.
		\WBGam\Engine\WebhookDispatcher::flush_cache();

		// Clean up delivery log when a webhook is deleted.
		WebhookDispatcher::clear_delivery_log( $id );

		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $id,
			),
			200
		);
	}

	/**
	 * Retrieve the delivery log for a webhook.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response on success, WP_Error on failure.
	 */
	public function get_delivery_log( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id  = (int) $request['id'];
		$row = $this->fetch_row( $id );
		if ( ! $row ) {
			return new WP_Error( 'rest_not_found', __( 'Webhook not found.', 'wb-gamification' ), array( 'status' => 404 ) );
		}

		$log = WebhookDispatcher::get_delivery_log( $id );

		return rest_ensure_response(
			array(
				'webhook_id' => $id,
				'entries'    => $log,
				'count'      => count( $log ),
			)
		);
	}

	/**
	 * Clear the delivery log for a webhook.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response on success, WP_Error on failure.
	 */
	public function clear_delivery_log( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id  = (int) $request['id'];
		$row = $this->fetch_row( $id );
		if ( ! $row ) {
			return new WP_Error( 'rest_not_found', __( 'Webhook not found.', 'wb-gamification' ), array( 'status' => 404 ) );
		}

		WebhookDispatcher::clear_delivery_log( $id );

		return rest_ensure_response(
			array(
				'cleared'    => true,
				'webhook_id' => $id,
			)
		);
	}

	// ── Helpers ─────────────────────────────────────────────────────────────────

	/**
	 * Fetch a single webhook row from the database by ID.
	 *
	 * @param int $id Webhook row ID.
	 * @return array|null Row as associative array, or null if not found.
	 */
	private function fetch_row( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin-only lookup; fetched immediately before a write, caching would be misleading.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, url, events, is_active, created_at FROM {$wpdb->prefix}wb_gam_webhooks WHERE id = %d",
				$id
			),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Shape a raw webhook DB row into the REST response format.
	 *
	 * @param array $row Raw row from the webhooks table.
	 * @return array Formatted webhook data for the REST response.
	 */
	private function prepare_item( array $row ): array {
		return array(
			'id'             => (int) $row['id'],
			'url'            => $row['url'],
			'events'         => json_decode( $row['events'] ?? '[]', true ) ?: array(),
			'is_active'      => (bool) $row['is_active'],
			'created_at'     => $row['created_at'],
			'created_at_iso' => \WBGam\Engine\Clock::iso( $row['created_at'] ),
		);
	}

	/**
	 * Return REST API argument definitions for webhook create/update requests.
	 *
	 * @param bool $required Whether the fields should be required.
	 * @return array Argument definition array.
	 */
	private function webhook_args( bool $required = true ): array {
		$args = array(
			'url'       => array(
				'required'          => $required,
				'type'              => 'string',
				'format'            => 'uri',
				'sanitize_callback' => 'esc_url_raw',
				'description'       => 'HTTPS URL to receive event payloads.',
				'validate_callback' => static function ( $url ) {
					if ( ! filter_var( $url, FILTER_VALIDATE_URL ) || ! str_starts_with( $url, 'https://' ) ) {
						return new WP_Error( 'wb_gam_webhook_url_https', __( 'Enter a full https:// address.', 'wb-gamification' ), array( 'status' => 400 ) );
					}
					// wp_http_validate_url() also refuses a host that does not resolve; say which it is.
					$host = (string) wp_parse_url( $url, PHP_URL_HOST );
					if ( '' !== $host && ! filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) && gethostbyname( $host ) === $host ) {
						return new WP_Error( 'wb_gam_webhook_url_unknown_host', __( 'This address could not be found. Check it for typos and try again.', 'wb-gamification' ), array( 'status' => 400 ) );
					}
					if ( false === wp_http_validate_url( $url ) ) {
						return new WP_Error( 'wb_gam_webhook_url_private', __( 'This address points at this server or a private network, so it cannot receive webhooks. Use a public https:// address.', 'wb-gamification' ), array( 'status' => 400 ) );
					}
					return true;
				},
			),
			'events'    => array(
				'required'    => $required,
				'type'        => 'array',
				'items'       => array(
					'type' => 'string',
					'enum' => self::VALID_EVENTS,
				),
				'description' => 'Event types to subscribe to.',
			),
			// Optional. Blank means "generate one for me", which is what the admin page has always
			// promised and what this route never actually allowed -- it was not even a registered
			// argument, so a supplied secret could not reach the handler even if it wanted to.
			'secret'    => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'description'       => 'Signing secret for the HMAC-SHA256 payload signature. At least 16 characters. Left blank, a new webhook gets one made for it and an existing one keeps its own.',
			),
			'is_active' => array(
				'type' => 'boolean',
			),
		);

		// Create only: on update a default would re-activate a paused webhook on every partial update.
		if ( $required ) {
			$args['is_active']['default'] = true;
		}

		return $args;
	}

	/**
	 * Check if the current user can manage outbound webhooks.
	 *
	 * Accepts manage_options or the granular wb_gam_manage_webhooks cap.
	 *
	 * @return true|WP_Error True if the request has permission, WP_Error otherwise.
	 */
	public function admin_check(): bool|WP_Error {
		if ( \WBGam\Engine\Capabilities::user_can( 'wb_gam_manage_webhooks' ) ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', __( 'You do not have permission to manage webhooks.', 'wb-gamification' ), array( 'status' => 403 ) );
	}

	/**
	 * Retrieve the JSON schema for a webhook item.
	 *
	 * @return array JSON schema definition.
	 */
	public function get_item_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'wb-gamification-webhook',
			'type'       => 'object',
			'properties' => array(
				'id'             => array( 'type' => 'integer' ),
				'url'            => array(
					'type'   => 'string',
					'format' => 'uri',
				),
				'events'         => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'is_active'      => array( 'type' => 'boolean' ),
				'created_at'     => array(
					'type'        => 'string',
					'description' => 'UTC, Y-m-d H:i:s.',
				),
				'created_at_iso' => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'The same moment as ISO 8601 UTC (Z).',
				),
			),
		);
	}
}
