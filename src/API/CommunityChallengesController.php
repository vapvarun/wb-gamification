<?php
/**
 * REST API: Community Challenges Controller
 *
 * GET    /wb-gamification/v1/community-challenges       List all (admin = all, public = active)
 * POST   /wb-gamification/v1/community-challenges       Create a new community challenge
 * GET    /wb-gamification/v1/community-challenges/{id}  Read one
 * PATCH  /wb-gamification/v1/community-challenges/{id}  Update fields
 * DELETE /wb-gamification/v1/community-challenges/{id}  Delete + cascade contributions
 *
 * Community challenges are global, accumulating goals (Pokémon GO-style)
 * stored in `wb_gam_community_challenges` (separate table from individual
 * challenges). Contributions cascade-delete from
 * `wb_gam_community_challenge_contributions`.
 *
 * @package WB_Gamification
 * @since   1.0.0
 */

namespace WBGam\API;

use WBGam\Engine\Transaction;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Response;
use WP_REST_Request;
use WP_REST_Server;
use WBGam\Engine\Capabilities;

defined( 'ABSPATH' ) || exit;
// Silencing convention-driven false positives so Plugin Check signal stays clean:
// - PrefixAllGlobals.NonPrefixedHooknameFound - plugin uses `wb_gam_*` as its
// established hook prefix (documented in CLAUDE.md, declared in .phpcs.xml).
// Plugin Check auto-detects `wb_gamification` from the text-domain header
// and doesn't share the .phpcs.xml prefix list; hooks like
// `wb_gam_points_redeemed` are part of the public 1.0 API and can't rename.
// - PrefixAllGlobals.NonPrefixedFunctionFound - same convention. Helper
// functions exported under `wb_gam_*` are documented in `src/Extensions/`.
// - PluginCheck.Security.DirectDB.UnescapedDBParameter +
// WordPress.DB.PreparedSQL.InterpolatedNotPrepared - this file does custom-
// table work. Table names are interpolated from `{$wpdb->prefix}` plus
// literal constants (no user input); user-supplied values pass through
// `$wpdb->prepare()`. MySQL doesn't allow placeholder table names, so the
// interpolation is unavoidable.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

/**
 * REST controller for community challenge management.
 *
 * @package WB_Gamification
 * @since   1.0.0
 */
final class CommunityChallengesController extends WP_REST_Controller {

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
	protected $rest_base = 'community-challenges';

	/**
	 * Register REST API routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'status' => array(
							'type'              => 'string',
							'default'           => 'active',
							'enum'              => array( 'active', 'inactive', 'all' ),
							'sanitize_callback' => 'sanitize_key',
							'description'       => 'Filter by status. "all" requires admin.',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'admin_check' ),
					'args'                => $this->save_args(),
				),
				'schema' => array( $this, 'get_item_schema' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'admin_check' ),
					'args'                => array_merge(
						array( 'id' => array( 'type' => 'integer' ) ),
						$this->save_args( false )
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'admin_check' ),
					'args'                => array(
						'id' => array(
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
					),
				),
				'schema' => array( $this, 'get_item_schema' ),
			)
		);
	}

	/**
	 * Capability gate for write + admin reads.
	 *
	 * @return true|WP_Error
	 */
	public function admin_check(): bool|WP_Error {
		if ( current_user_can( 'manage_options' ) || Capabilities::user_can( 'wb_gam_manage_challenges' ) ) {
			return true;
		}
		return new WP_Error(
			'wb_gam_rest_forbidden',
			__( 'You do not have permission to manage community challenges.', 'wb-gamification' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * List community challenges.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$status = (string) $request->get_param( 'status' );

		// "all" is admin-only; non-admins forced to "active".
		if ( 'all' === $status && true !== $this->admin_check() ) {
			$status = 'active';
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wb_gam_community_challenges';

		if ( 'all' === $status ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from $wpdb->prefix.
			$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id DESC", ARRAY_A ) ?: array();
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
					"SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC",
					$status
				),
				ARRAY_A
			) ?: array();
		}

		$items = array_map( array( $this, 'shape' ), $rows );

		return new WP_REST_Response(
			array(
				'items'    => $items,
				'total'    => count( $items ),
				'pages'    => 1,
				'has_more' => false,
			),
			200
		);
	}

	/**
	 * Read a single community challenge.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$id  = (int) $request['id'];
		$row = $this->fetch_one( $id );
		if ( null === $row ) {
			return new WP_Error(
				'wb_gam_community_challenge_not_found',
				__( 'Community challenge not found.', 'wb-gamification' ),
				array( 'status' => 404 )
			);
		}

		// The LIST route already refuses to show a non-active challenge to a non-admin. This one, on the
		// same public namespace, handed over any row you could name the ID of -- so walking 1, 2, 3...
		// read back the titles of drafts and retired challenges the owner had not published. Two routes
		// over the same table disagreeing about who may see what is not a policy, it is an oversight.
		//
		// Same answer as a challenge that does not exist: 404. Distinguishing "no such challenge" from
		// "exists, but not for you" is itself the leak.
		if ( 'active' !== (string) ( $row['status'] ?? '' ) && true !== $this->admin_check() ) {
			return new WP_Error(
				'wb_gam_community_challenge_not_found',
				__( 'Community challenge not found.', 'wb-gamification' ),
				array( 'status' => 404 )
			);
		}

		return new WP_REST_Response( $row, 200 );
	}

	/**
	 * Create a new community challenge.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$data  = $this->collect_payload( $request );
		$error = \WBGam\Engine\Clock::window_error( $data['starts_at'], $data['ends_at'] );
		if ( $error ) {
			return $error;
		}

		/**
		 * Filter - abort the create by returning WP_Error.
		 *
		 * @param array           $data    Sanitised payload.
		 * @param WP_REST_Request $request Request.
		 */
		$filtered = apply_filters( 'wb_gam_before_create_community_challenge', $data, $request );
		// @phpstan-ignore-next-line -- filter may return WP_Error to abort.
		if ( is_wp_error( $filtered ) ) {
			return $filtered;
		}
		if ( is_array( $filtered ) ) {
			$data = $filtered;
		}

		$data['global_progress'] = 0;

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT.
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'wb_gam_community_challenges',
			$data,
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%d' )
		);
		if ( false === $inserted ) {
			return new WP_Error( 'rest_create_failed', __( 'Could not create community challenge.', 'wb-gamification' ), array( 'status' => 500 ) );
		}

		$id  = (int) $wpdb->insert_id;
		$row = $this->fetch_one( $id );

		do_action( 'wb_gam_after_create_community_challenge', $row, $request );
		// Backwards-compatible legacy hook (kept until 1.1.0).
		do_action( 'wb_gam_community_challenge_created', $id, $data );

		return new WP_REST_Response( $row, 201 );
	}

	/**
	 * Update an existing community challenge.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$id      = (int) $request->get_param( 'id' );
		$current = $this->fetch_one( $id );
		if ( null === $current ) {
			return new WP_Error(
				'wb_gam_community_challenge_not_found',
				__( 'Community challenge not found.', 'wb-gamification' ),
				array( 'status' => 404 )
			);
		}

		// An emptied date gets the default, as when creating: without dates nothing counts.
		$starts = $request->get_param( 'starts_at' );
		$ends   = $request->get_param( 'ends_at' );
		$dates  = '' === $starts || '' === $ends ? self::window( (string) ( $starts ?? $current['starts_at'] ), (string) ( $ends ?? $current['ends_at'] ) ) : array();

		$updates = array();
		$formats = array();
		foreach ( array(
			'title'         => '%s',
			'description'   => '%s',
			'target_count'  => '%d',
			'target_action' => '%s',
			'starts_at'     => '%s',
			'ends_at'       => '%s',
			'bonus_points'  => '%d',
			'status'        => '%s',
		) as $field => $fmt ) {
			$value = $dates[ $field ] ?? $request->get_param( $field );
			if ( null !== $value ) {
				$updates[ $field ] = $value;
				$formats[]         = $fmt;
			}
		}

		if ( empty( $updates ) ) {
			return new WP_REST_Response( $current, 200 );
		}

		if ( isset( $updates['starts_at'] ) || isset( $updates['ends_at'] ) ) {
			$error = \WBGam\Engine\Clock::window_error( $updates['starts_at'] ?? $current['starts_at'], $updates['ends_at'] ?? $current['ends_at'] );
			if ( $error ) {
				return $error;
			}
		}

		/**
		 * Filter - abort the update by returning WP_Error.
		 *
		 * @param array           $updates Sanitised payload subset.
		 * @param array           $current Pre-update row.
		 * @param WP_REST_Request $request Request.
		 */
		$filtered = apply_filters( 'wb_gam_before_update_community_challenge', $updates, $current, $request );
		// @phpstan-ignore-next-line -- filter may return WP_Error to abort.
		if ( is_wp_error( $filtered ) ) {
			return $filtered;
		}
		if ( is_array( $filtered ) ) {
			$updates = $filtered;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- UPDATE.
		$updated = $wpdb->update(
			$wpdb->prefix . 'wb_gam_community_challenges',
			$updates,
			array( 'id' => $id ),
			$formats,
			array( '%d' )
		);
		if ( false === $updated ) {
			return new WP_Error( 'rest_update_failed', __( 'Could not update community challenge.', 'wb-gamification' ), array( 'status' => 500 ) );
		}

		$fresh = $this->fetch_one( $id );

		do_action( 'wb_gam_after_update_community_challenge', $fresh, $current, $request );
		do_action( 'wb_gam_community_challenge_updated', $id, $updates );

		return new WP_REST_Response( $fresh, 200 );
	}

	/**
	 * Delete a community challenge + cascade its contributions.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$id      = (int) $request->get_param( 'id' );
		$current = $this->fetch_one( $id );
		if ( null === $current ) {
			return new WP_Error(
				'wb_gam_community_challenge_not_found',
				__( 'Community challenge not found.', 'wb-gamification' ),
				array( 'status' => 404 )
			);
		}

		do_action( 'wb_gam_before_delete_community_challenge', $current, $request );

		global $wpdb;
		// Delete the challenge + cascade its contributions atomically so a
		// partial failure can't orphan contribution rows.
		$deleted = Transaction::run(
			function () use ( $wpdb, $id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- DELETE.
				if ( false === $wpdb->delete( $wpdb->prefix . 'wb_gam_community_challenges', array( 'id' => $id ), array( '%d' ) ) ) {
					return false;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- Cascade delete.
				return false !== $wpdb->delete(
					$wpdb->prefix . 'wb_gam_community_challenge_contributions',
					array( 'challenge_id' => $id ),
					array( '%d' )
				);
			}
		);
		if ( true !== $deleted ) {
			return new WP_Error( 'rest_delete_failed', __( 'Could not delete community challenge.', 'wb-gamification' ), array( 'status' => 500 ) );
		}

		do_action( 'wb_gam_after_delete_community_challenge', $current, $request );
		do_action( 'wb_gam_community_challenge_deleted', $id );

		return new WP_REST_Response(
			array(
				'deleted'  => true,
				'id'       => $id,
				'previous' => $current,
			),
			200
		);
	}

	/**
	 * The dates of a challenge, with the admin form's window for an empty one: from now, for 14 days (UTC, as stored).
	 *
	 * The engine counts only inside starts_at..ends_at, so a challenge saved without dates never counted anything.
	 *
	 * @param string $starts Start, or ''.
	 * @param string $ends   End, or ''.
	 * @return array{starts_at: string, ends_at: string}
	 */
	private static function window( string $starts, string $ends ): array {
		$starts = '' !== $starts ? $starts : gmdate( 'Y-m-d H:i:s' );
		return array(
			'starts_at' => $starts,
			// From today when it started earlier, or it would be over the moment it is saved.
			'ends_at'   => '' !== $ends ? $ends : gmdate( 'Y-m-d H:i:s', max( time(), (int) strtotime( $starts . ' UTC' ) ) + 14 * DAY_IN_SECONDS ),
		);
	}

	/**
	 * Collect + sanitise the create/update payload from the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	private function collect_payload( WP_REST_Request $request ): array {
		$window = self::window( (string) $request->get_param( 'starts_at' ), (string) $request->get_param( 'ends_at' ) );

		return array(
			'title'         => (string) $request->get_param( 'title' ),
			'description'   => (string) $request->get_param( 'description' ),
			'target_count'  => max( 1, (int) $request->get_param( 'target_count' ) ),
			'target_action' => (string) $request->get_param( 'target_action' ),
			'starts_at'     => $window['starts_at'],
			'ends_at'       => $window['ends_at'],
			'bonus_points'  => max( 0, (int) $request->get_param( 'bonus_points' ) ),
			'status'        => (string) ( $request->get_param( 'status' ) ?? 'active' ),
		);
	}

	/**
	 * REST args schema for create/update endpoints.
	 *
	 * @param bool $required_for_create Whether title/target_count are required.
	 * @return array<string, array<string, mixed>>
	 */
	private function save_args( bool $required_for_create = true ): array {
		$args = array(
			'title'         => array(
				'required'          => $required_for_create,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'description'   => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			'target_count'  => array(
				'required' => $required_for_create,
				'type'     => 'integer',
				'minimum'  => 1,
			),
			'target_action' => array(
				'type'              => 'string',
				// '*' is the "any action" sentinel the engine matches; sanitize_key() stripped it to '',
				// which matches nothing. An empty value means "any action" too.
				'sanitize_callback' => static function ( $value ): string {
					$value = sanitize_key( (string) $value );
					return '' === $value ? '*' : $value;
				},
				// Validate against the registered-actions list so admins can't
				// save a challenge against an unknown action_id (challenge
				// would silently never tick). Same enum-drift bug class as
				// free-shipping reward type (#9927682021). Closes audit
				// DATA-FLOW-ADMIN-REST-2026-05-27.md §G10. The `*` sentinel
				// means "any action" so it bypasses the lookup.
				'validate_callback' => static function ( $value ): bool {
					$value = (string) $value;
					if ( '*' === $value || '' === $value ) {
						return true;
					}
					$actions = \WBGam\Engine\Registry::get_actions();
					return array_key_exists( $value, $actions );
				},
			),
			'starts_at'     => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'ends_at'       => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'bonus_points'  => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'status'        => array(
				'type' => 'string',
				'enum' => array( 'active', 'inactive' ),
			),
		);

		// Defaults belong to create only. On update WordPress would fill every unsent field with them,
		// so a title-only update reset the reward to 100 and the action to "any".
		if ( $required_for_create ) {
			$args['target_action']['default'] = '*';
			$args['bonus_points']['default']  = 100;
		}

		return $args;
	}

	/**
	 * Fetch a single row, shaped for the REST response.
	 *
	 * @param int $id Challenge ID.
	 * @return array<string, mixed>|null
	 */
	private function fetch_one( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row read.
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wb_gam_community_challenges WHERE id = %d", $id ),
			ARRAY_A
		);
		return $row ? $this->shape( $row ) : null;
	}

	/**
	 * Normalise a DB row into the public REST shape.
	 *
	 * @param array<string, mixed> $row DB row.
	 * @return array<string, mixed>
	 */
	private function shape( array $row ): array {
		return array(
			'id'              => (int) $row['id'],
			'title'           => (string) $row['title'],
			'description'     => (string) ( $row['description'] ?? '' ),
			'target_count'    => (int) $row['target_count'],
			'target_action'   => (string) ( $row['target_action'] ?? '*' ),
			'global_progress' => (int) ( $row['global_progress'] ?? 0 ),
			'starts_at'       => (string) ( $row['starts_at'] ?? '' ),
			'ends_at'         => (string) ( $row['ends_at'] ?? '' ),
			'bonus_points'    => (int) ( $row['bonus_points'] ?? 0 ),
			'status'          => (string) ( $row['status'] ?? 'active' ),
			'percent'         => (int) $row['target_count'] > 0
				? (int) round( ( (int) $row['global_progress'] / (int) $row['target_count'] ) * 100 )
				: 0,
		);
	}

	/**
	 * JSON schema for a community challenge.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'wb-gamification-community-challenge',
			'type'       => 'object',
			'properties' => array(
				'id'              => array(
					'type'     => 'integer',
					'readonly' => true,
				),
				'title'           => array( 'type' => 'string' ),
				'description'     => array( 'type' => 'string' ),
				'target_count'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'target_action'   => array( 'type' => 'string' ),
				'global_progress' => array(
					'type'     => 'integer',
					'readonly' => true,
				),
				'starts_at'       => array( 'type' => 'string' ),
				'ends_at'         => array( 'type' => 'string' ),
				'bonus_points'    => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'status'          => array(
					'type' => 'string',
					'enum' => array( 'active', 'inactive' ),
				),
				'percent'         => array(
					'type'     => 'integer',
					'readonly' => true,
				),
			),
		);
	}
}
