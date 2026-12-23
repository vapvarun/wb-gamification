<?php
/**
 * REST API: Admin Controller
 *
 * What an owner, or an assistant working for one, does across the whole plugin.
 * Every route needs manage_options, the capability of the screens behind it.
 *
 * GET    /wb-gamification/v1/admin/describe  What the plugin is and does on this site.
 * GET    /wb-gamification/v1/admin/settings  Find settings.
 * POST   /wb-gamification/v1/admin/settings  Change settings, all or none.
 * GET    /wb-gamification/v1/admin/setup     Setup steps.
 * POST   /wb-gamification/v1/admin/setup     Finish the setup.
 * GET    /wb-gamification/v1/admin/demo      Demo state.
 * POST   /wb-gamification/v1/admin/demo      Load the demo.
 * DELETE /wb-gamification/v1/admin/demo      Remove the demo.
 *
 * @package WB_Gamification
 * @since   1.7.3
 */

namespace WBGam\API;

use WBGam\Services\DemoService;
use WBGam\Services\SettingsService;
use WBGam\Services\SetupService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Describe, settings, setup and demo.
 */
final class AdminController {

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$route = fn( string $method, string $callback, array $args = array() ): array => array(
			'methods'             => $method,
			'callback'            => array( $this, $callback ),
			'permission_callback' => array( $this, 'permission_check' ),
			'args'                => $args,
		);
		register_rest_route( 'wb-gamification/v1', '/admin/describe', $route( WP_REST_Server::READABLE, 'describe' ) );
		register_rest_route(
			'wb-gamification/v1',
			'/admin/settings',
			array(
				$route( WP_REST_Server::READABLE, 'get_settings', self::find_args() ),
				$route( WP_REST_Server::CREATABLE, 'update_settings', self::update_args() ),
			)
		);
		register_rest_route(
			'wb-gamification/v1',
			'/admin/setup',
			array(
				$route( WP_REST_Server::READABLE, 'get_setup' ),
				$route( WP_REST_Server::CREATABLE, 'run_setup', self::setup_args() ),
			)
		);
		register_rest_route(
			'wb-gamification/v1',
			'/admin/demo',
			array(
				$route( WP_REST_Server::READABLE, 'get_demo' ),
				$route( WP_REST_Server::CREATABLE, 'seed_demo', self::seed_args() ),
				$route( WP_REST_Server::DELETABLE, 'remove_demo' ),
			)
		);
	}

	/**
	 * Administrators only.
	 *
	 * @return bool
	 */
	public function permission_check(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * What GET /admin/settings takes; the get-settings ability offers the same.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function find_args(): array {
		return array(
			'search'   => array(
				'type'        => 'string',
				'description' => 'Plain words, for example: weekly email.',
			),
			'section'  => array(
				'type'        => 'string',
				'description' => 'A section id from the sections list, for example kudos.',
			),
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 200,
			),
		);
	}

	/**
	 * What POST /admin/settings takes; the update-settings ability offers the same.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function update_args(): array {
		return array(
			'settings' => array(
				'type'                 => 'object',
				'required'             => true,
				// Core casts to the first type that fits, and 0 and 1 fit boolean: numbers go before it.
				'additionalProperties' => array( 'type' => array( 'string', 'integer', 'boolean', 'array' ) ),
				'description'          => 'Setting id and its new value, for example { "wb_gam_kudos_daily_limit": 8 }.',
			),
			'dry_run'  => array(
				'type'        => 'boolean',
				'description' => 'Check and say what would change, without changing it.',
			),
			'confirm'  => array(
				'type'        => 'boolean',
				'description' => 'Needed to delete history sooner, let points expire or hand out a role. Ask the site owner first.',
			),
		);
	}

	/**
	 * What POST /admin/setup takes; the run-setup ability offers the same.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function setup_args(): array {
		return array(
			'plugins'            => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'maxItems'    => 100,
				'description' => 'Plugins members earn for, by the names Setup shows. One left out stops earning. Leave it out to keep all.',
			),
			'pace'               => array(
				'type'        => 'string',
				'enum'        => array( 'relaxed', 'balanced', 'competitive', 'keep' ),
				'description' => 'How fast members can earn: relaxed halves the daily and weekly limits, competitive doubles them.',
			),
			'leaderboard'        => array(
				'type'        => 'string',
				'enum'        => array( 'gamification', 'jetonomy' ),
				'description' => 'Whose leaderboard members see, when Jetonomy is active.',
			),
			'profile_public'     => array(
				'type'        => 'boolean',
				'description' => 'Show members\' points, badges and rank to other people.',
			),
			'email_level_up'     => array(
				'type'        => 'boolean',
				'description' => 'Email a member who reaches a new level.',
			),
			'email_badge_earned' => array(
				'type'        => 'boolean',
				'description' => 'Email a member who earns a badge.',
			),
			'email_weekly'       => array(
				'type'        => 'boolean',
				'description' => 'Send the weekly recap email.',
			),
			'launch'             => array(
				'type'        => 'boolean',
				'description' => 'Open gamification to members and visitors. Needs confirm: true.',
			),
			'confirm'            => array(
				'type'        => 'boolean',
				'description' => 'The site owner agreed to launch.',
			),
			'dry_run'            => array(
				'type'        => 'boolean',
				'description' => 'Say what would happen without doing it.',
			),
		);
	}

	/**
	 * What POST /admin/demo takes; the seed-demo ability offers the same.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function seed_args(): array {
		return array(
			'kinds'      => array(
				'type'                 => 'object',
				'additionalProperties' => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'description'          => 'How many of each kind, such as {"members": 6, "kudos": 5}. Leave it out for all. describe lists the kinds.',
			),
			'profile'    => array(
				'type'                 => 'object',
				'additionalProperties' => array( 'type' => 'string' ),
				'description'          => 'business, audience, tone and language, for a content pack that words the demo. Without one it is in English.',
			),
			'people'     => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'integer' ),
				'maxItems'    => 100,
				'description' => 'User ids of sample members who earn instead of demo members. Their accounts are never removed.',
			),
			'start_date' => array(
				'type'        => 'string',
				'description' => 'The day of the oldest points, such as 2026-10-01. 90 days ago when left out.',
			),
			'dry_run'    => array(
				'type'        => 'boolean',
				'description' => 'Say what it would add, without adding it.',
			),
			'step'       => array(
				'type'        => 'string',
				'description' => 'The next_step of the last answer. This demo loads in one step, so it is always null.',
			),
		);
	}

	/**
	 * GET /admin/describe.
	 *
	 * @return WP_REST_Response
	 */
	public function describe(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'name'              => 'WB Gamification',
				'summary'           => __( 'Points, badges, levels, leaderboards, challenges, kudos and streaks for the things members already do on your site.', 'wb-gamification' ),
				'version'           => WB_GAM_VERSION,
				'pro_active'        => false,
				'license'           => 'not_needed',
				'does'              => array( 'meet', 'share' ),
				'demo_kinds'        => DemoService::kinds(),
				'settings_sections' => SettingsService::sections(),
				'needs'             => array(),
			)
		);
	}

	/**
	 * GET /admin/settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_settings( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			SettingsService::find(
				(string) $request['search'],
				(string) $request['section'],
				max( 1, (int) $request['page'] ),
				$request['per_page'] ? (int) $request['per_page'] : 100
			) + array( 'sections' => SettingsService::sections() )
		);
	}

	/**
	 * POST /admin/settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_settings( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::answer( SettingsService::update( (array) $request['settings'], (bool) $request['dry_run'], (bool) $request['confirm'] ) );
	}

	/**
	 * GET /admin/setup.
	 *
	 * @return WP_REST_Response
	 */
	public function get_setup(): WP_REST_Response {
		return new WP_REST_Response( SetupService::state() );
	}

	/**
	 * POST /admin/setup.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function run_setup( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$input = array_filter( array_intersect_key( $request->get_params(), self::setup_args() ), static fn( $value ): bool => null !== $value );
		return self::answer( SetupService::run( $input, (bool) $request['dry_run'] ) );
	}

	/**
	 * GET /admin/demo.
	 *
	 * @return WP_REST_Response
	 */
	public function get_demo(): WP_REST_Response {
		return new WP_REST_Response( DemoService::state() );
	}

	/**
	 * POST /admin/demo.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function seed_demo( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = DemoService::seed( $request->get_params() );
		if ( ! is_wp_error( $result ) ) {
			$result['created'] = (object) $result['created']; // {} rather than [] when nothing was made.
		}
		return self::answer( $result );
	}

	/**
	 * DELETE /admin/demo.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function remove_demo(): WP_REST_Response|WP_Error {
		return self::answer( DemoService::remove() );
	}

	/**
	 * A result as a response, an error as it is.
	 *
	 * @param array<string, mixed>|WP_Error $result Result.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function answer( array|WP_Error $result ): WP_REST_Response|WP_Error {
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
	}
}
