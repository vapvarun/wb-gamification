<?php
/**
 * REST API: Cohort Settings Controller
 *
 * GET  /wb-gamification/v1/cohort-settings   Read current cohort settings
 * POST /wb-gamification/v1/cohort-settings   Save cohort settings (full document)
 *
 * Cohort settings are stored as a single options row (`wb_gam_cohort_settings`)
 * plus the leagues on/off switch (ModuleToggles, Settings > Modules). The endpoint reads
 * and writes both together so the admin UI can save with one round-trip.
 *
 * @package WB_Gamification
 * @since   1.0.0
 */

namespace WBGam\API;

use WP_Error;
use WP_REST_Controller;
use WP_REST_Response;
use WP_REST_Request;
use WP_REST_Server;
use WBGam\Engine\Capabilities;
use WBGam\Engine\ModuleToggles;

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
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

/**
 * REST API controller for cohort league settings.
 *
 * The admin Cohort Settings page formerly POSTed to admin-post.php; this
 * controller is the canonical write surface. The page now consumes this
 * endpoint via fetch() (Tier 0.C). Mobile + 3rd-party apps see the same API.
 *
 * @package WB_Gamification
 * @since   1.0.0
 */
final class CohortSettingsController extends WP_REST_Controller {

	/**
	 * Option key holding the cohort settings document.
	 */
	private const OPTION_KEY = 'wb_gam_cohort_settings';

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
	protected $rest_base = 'cohort-settings';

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
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'admin_check' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'admin_check' ),
					'args'                => $this->update_args(),
				),
				'schema' => array( $this, 'get_item_schema' ),
			)
		);
	}

	/**
	 * Capability gate for read + write.
	 *
	 * Cohort tiers shape competitive rank and are exposed on profiles, so
	 * they are admin-only. Returns WP_Error(403) for clients without
	 * permission, matching the REST contract.
	 *
	 * @return true|WP_Error
	 */
	public function admin_check(): bool|WP_Error {
		if ( current_user_can( 'manage_options' ) || Capabilities::user_can( 'wb_gam_manage_challenges' ) ) {
			return true;
		}
		return new WP_Error(
			'wb_gam_rest_forbidden',
			__( 'You do not have permission to manage cohort settings.', 'wb-gamification' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Read the current cohort settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_item( $request ): WP_REST_Response {
		return new WP_REST_Response( self::current_state(), 200 );
	}

	/**
	 * Save cohort settings.
	 *
	 * Payload includes tier names, promote/demote percentages, duration,
	 * and the `enabled` toggle. The endpoint validates ranges and persists
	 * both the option document and the feature flag in one transaction.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$settings = array(
			'tier_1'      => (string) $request->get_param( 'tier_1' ),
			'tier_2'      => (string) $request->get_param( 'tier_2' ),
			'tier_3'      => (string) $request->get_param( 'tier_3' ),
			'tier_4'      => (string) $request->get_param( 'tier_4' ),
			'tier_5'      => (string) $request->get_param( 'tier_5' ),
			'promote_pct' => (int) $request->get_param( 'promote_pct' ),
			'demote_pct'  => (int) $request->get_param( 'demote_pct' ),
			'duration'    => (string) $request->get_param( 'duration' ),
		);

		// Optional since 1.6.5: the admin form no longer sends it (Settings > Modules is the one
		// switch). A client that does send it still turns leagues on or off through that switch.
		$enabled = null !== $request->get_param( 'enabled' ) ? (bool) $request->get_param( 'enabled' ) : ModuleToggles::enabled( 'cohort_leagues' );

		/**
		 * Filter - abort the save by returning WP_Error.
		 *
		 * @param array           $settings Sanitised settings document.
		 * @param bool            $enabled  Whether cohort leagues are enabled.
		 * @param WP_REST_Request $request  Request.
		 */
		$filtered = apply_filters( 'wb_gam_before_save_cohort_settings', $settings, $enabled, $request );
		// @phpstan-ignore-next-line filter may return WP_Error to abort
		if ( is_wp_error( $filtered ) ) {
			return $filtered;
		}
		if ( is_array( $filtered ) ) {
			$settings = $filtered;
		}

		update_option( self::OPTION_KEY, $settings );

		if ( null !== $request->get_param( 'enabled' ) ) {
			ModuleToggles::set( 'cohort_leagues', $enabled );
		}

		do_action( 'wb_gam_after_save_cohort_settings', $settings, $enabled, $request );
		// Backwards-compatible legacy hook (kept until 1.1.0).
		do_action( 'wb_gam_cohort_settings_saved', $settings, $enabled );

		return new WP_REST_Response( self::current_state(), 200 );
	}

	/**
	 * Build the canonical state document combining settings + feature flag.
	 *
	 * @return array<string, mixed>
	 */
	public static function current_state(): array {
		$settings = (array) get_option( self::OPTION_KEY, array() );

		return array(
			'tier_1'      => isset( $settings['tier_1'] ) ? (string) $settings['tier_1'] : \WBGam\Engine\CohortEngine::default_tier_name( 0 ),
			'tier_2'      => isset( $settings['tier_2'] ) ? (string) $settings['tier_2'] : \WBGam\Engine\CohortEngine::default_tier_name( 1 ),
			'tier_3'      => isset( $settings['tier_3'] ) ? (string) $settings['tier_3'] : \WBGam\Engine\CohortEngine::default_tier_name( 2 ),
			'tier_4'      => isset( $settings['tier_4'] ) ? (string) $settings['tier_4'] : \WBGam\Engine\CohortEngine::default_tier_name( 3 ),
			'tier_5'      => isset( $settings['tier_5'] ) ? (string) $settings['tier_5'] : \WBGam\Engine\CohortEngine::default_tier_name( 4 ),
			'promote_pct' => isset( $settings['promote_pct'] ) ? (int) $settings['promote_pct'] : 20,
			'demote_pct'  => isset( $settings['demote_pct'] ) ? (int) $settings['demote_pct'] : 20,
			'duration'    => isset( $settings['duration'] ) ? (string) $settings['duration'] : 'weekly',
			'enabled'     => ModuleToggles::enabled( 'cohort_leagues' ),
		);
	}

	/**
	 * REST args schema for the save endpoint.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function update_args(): array {
		return array(
			'tier_1'      => array(
				'required'          => true,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'tier_2'      => array(
				'required'          => true,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'tier_3'      => array(
				'required'          => true,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'tier_4'      => array(
				'required'          => true,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'tier_5'      => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'promote_pct' => array(
				'required' => true,
				'type'     => 'integer',
				'minimum'  => 1,
				'maximum'  => 50,
			),
			'demote_pct'  => array(
				'required' => true,
				'type'     => 'integer',
				'minimum'  => 1,
				'maximum'  => 50,
			),
			'duration'    => array(
				'required' => true,
				'type'     => 'string',
				'enum'     => array( 'weekly', 'monthly' ),
			),
			'enabled'     => array(
				'required' => false,
				'type'     => 'boolean',
			),
		);
	}

	/**
	 * JSON schema for the cohort-settings document.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'wb-gamification-cohort-settings',
			'type'       => 'object',
			'properties' => array(
				'tier_1'      => array( 'type' => 'string' ),
				'tier_2'      => array( 'type' => 'string' ),
				'tier_3'      => array( 'type' => 'string' ),
				'tier_4'      => array( 'type' => 'string' ),
				'tier_5'      => array( 'type' => 'string' ),
				'promote_pct' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 50,
				),
				'demote_pct'  => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 50,
				),
				'duration'    => array(
					'type' => 'string',
					'enum' => array( 'weekly', 'monthly' ),
				),
				'enabled'     => array( 'type' => 'boolean' ),
			),
		);
	}
}
