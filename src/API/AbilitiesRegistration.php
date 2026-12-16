<?php
/**
 * WP Abilities API Registration
 *
 * Registers gamification abilities with the WP Abilities API (6.9+)
 * and provides a fallback REST endpoint for older WP versions.
 * Enables AI agents (Claude, GPT, Gemini) and mobile apps to discover
 * what the gamification API offers.
 *
 * @package WB_Gamification
 */

namespace WBGam\API;

defined( 'ABSPATH' ) || exit;

/**
 * Registers gamification abilities with the WP Abilities API (6.9+).
 * Provides a fallback REST endpoint for older WP versions.
 *
 * @since 1.0.0
 */
final class AbilitiesRegistration {

	/**
	 * REST namespace for all gamification routes.
	 *
	 * @var string
	 */
	private const NAMESPACE = 'wb-gamification/v1';

	/**
	 * Boot abilities registration.
	 *
	 * Hooks into the WP Abilities API when available (WP 6.9+),
	 * and always registers the fallback REST endpoint.
	 *
	 * @return void
	 */
	public static function init(): void {
		// WP 6.9+ Abilities API. Registration MUST happen on
		// `wp_abilities_api_init` per core's contract - using the generic
		// `init` hook triggers a `_doing_it_wrong` notice on every page
		// load and the abilities silently fail to register. The category
		// must be registered first, on its own earlier hook, or every
		// ability referencing it triggers the same notice and is dropped.
		if ( function_exists( 'wp_register_ability' ) ) {
			add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
			add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
		}

		// Fallback REST endpoint - works on any WP version.
		add_action( 'rest_api_init', array( __CLASS__, 'register_fallback_route' ) );
	}

	/**
	 * Register the "gamification" ability category.
	 *
	 * Both `label` and `description` are required - omitting either makes
	 * `wp_register_ability_category()` silently return null.
	 *
	 * Only ever reached via the `wp_abilities_api_categories_init` hook, which itself does not
	 * exist before WP 6.9 (init()'s `function_exists( 'wp_register_ability' )` check is what gates
	 * that add_action call) -- so this is unreachable on an older core in practice. The direct
	 * guard here is for Plugin Check's benefit: it flags the call on its own version-compatibility
	 * data for `wp_register_ability_category()` specifically, and cannot see that the surrounding
	 * hook is itself core-gated.
	 *
	 * @return void
	 */
	public static function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			'gamification',
			array(
				'label'       => __( 'Gamification', 'wb-gamification' ),
				'description' => __( 'Points, badges, levels, leaderboards, challenges, and streaks provided by WB Gamification.', 'wb-gamification' ),
			)
		);
	}

	/**
	 * Register each gamification ability with the WP Abilities API.
	 *
	 * The discovery metadata from get_abilities() is mapped onto the args
	 * core actually validates: `execute_callback` and `permission_callback`
	 * are REQUIRED - without them WP_Ability::prepare_properties() throws,
	 * the registry emits `_doing_it_wrong`, and the ability is dropped.
	 * Execution proxies to the documented REST route, so the controller's
	 * own permission_callback, validation, and sanitization still apply.
	 *
	 * @return void
	 */
	public static function register_abilities(): void {
		foreach ( self::get_abilities() as $id => $ability ) {
			wp_register_ability(
				$id,
				array(
					'label'               => $ability['label'],
					'description'         => $ability['description'],
					'category'            => $ability['category'],
					'execute_callback'    => self::make_execute_callback( $ability ),
					'permission_callback' => self::make_permission_callback( $ability['auth'] ),
					'input_schema'        => self::make_input_schema( $ability ),
					'meta'                => array(
						'annotations'  => self::annotations( $ability ),
						'show_in_rest' => true,
					),
				)
			);
		}
	}

	/**
	 * Core's run endpoint accepts ONE verb per ability, chosen from these: GET when read-only, DELETE
	 * when destructive and idempotent, POST otherwise. So a delete-only ability has to be both.
	 *
	 * @since 1.7.2
	 *
	 * @param array<string, mixed> $ability Definition. Its own `annotations` win where the method alone misleads
	 *                                      (redeeming is a POST that spends points).
	 * @return array<string, bool>
	 */
	private static function annotations( array $ability ): array {
		$methods = $ability['methods'];
		return ( $ability['annotations'] ?? array() ) + array(
			'readonly'    => array( 'GET' ) === $methods,
			'destructive' => in_array( 'DELETE', $methods, true ),
			'idempotent'  => array( 'GET' ) === $methods || array( 'DELETE' ) === $methods,
		);
	}

	/**
	 * Derive the ability's JSON input schema from its parameter metadata.
	 *
	 * Core refuses to execute an ability with input unless an input schema
	 * exists, so every ability gets at least an empty object schema. The
	 * per-parameter `required` booleans collapse into the object-level
	 * `required` array JSON Schema expects.
	 *
	 * @param array<string, mixed> $ability Ability definition from get_abilities().
	 * @return array<string, mixed>
	 */
	private static function make_input_schema( array $ability ): array {
		$properties = array();
		$required   = array();

		$parameters = (array) ( $ability['parameters'] ?? array() );
		if ( ! empty( $ability['me_default'] ) ) {
			// Member reads: leave the id out to read your own record.
			$parameters = array(
				'id' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'WordPress user ID. Leave out to use the current member.',
				),
			) + $parameters;
		}

		foreach ( $parameters as $key => $param ) {
			if ( ! empty( $param['required'] ) ) {
				$required[] = $key;
			}
			unset( $param['required'] );
			$properties[ $key ] = $param;
		}

		if ( count( $ability['methods'] ) > 1 ) {
			$properties['method'] = array(
				'type'    => 'string',
				'enum'    => $ability['methods'],
				'default' => $ability['methods'][0],
			);
		}

		$schema = array(
			'type'       => 'object',
			'properties' => $properties,
		);
		if ( array() !== $required ) {
			$schema['required'] = $required;
		} else {
			// Core uses this when a caller sends no input (a plain GET .../run); without it the call is refused as "not an object".
			$schema['default'] = array();
		}

		return $schema;
	}

	/**
	 * Build the execute callback that proxies an ability to its REST route.
	 *
	 * @param array<string, mixed> $ability Ability definition from get_abilities().
	 * @return callable
	 */
	private static function make_execute_callback( array $ability ): callable {
		return static function ( $input = array() ) use ( $ability ) {
			$input  = is_array( $input ) ? $input : array();
			$suffix = substr( (string) $ability['endpoint'], strlen( rest_url( self::NAMESPACE ) ) );
			$route  = '/' . self::NAMESPACE . $suffix;

			// Fill path placeholders like {id} from the input.
			$route = preg_replace_callback(
				'/\{([a-z_]+)\}/',
				static function ( array $matches ) use ( &$input, $ability ): string {
					$value = $input[ $matches[1] ] ?? '';
					if ( '' === $value && 'id' === $matches[1] && ! empty( $ability['me_default'] ) ) {
						$value = get_current_user_id();
					}
					unset( $input[ $matches[1] ] );
					return rawurlencode( (string) $value );
				},
				$route
			);

			// Multi-method abilities (e.g. manage-badges) pick via input.method.
			$method = strtoupper( (string) ( $input['method'] ?? $ability['methods'][0] ) );
			unset( $input['method'] );
			if ( ! in_array( $method, $ability['methods'], true ) ) {
				return new \WP_Error(
					'wb_gam_ability_method_not_allowed',
					sprintf(
						/* translators: 1: HTTP method, 2: comma-separated list of allowed methods. */
						__( 'Method %1$s is not supported by this ability. Allowed: %2$s.', 'wb-gamification' ),
						$method,
						implode( ', ', $ability['methods'] )
					)
				);
			}

			$request = new \WP_REST_Request( $method, $route );
			if ( 'GET' === $method ) {
				$request->set_query_params( $input );
			} else {
				$request->set_body_params( $input );
			}

			$response = rest_do_request( $request );
			if ( $response->is_error() ) {
				return $response->as_error();
			}

			return $response->get_data();
		};
	}

	/**
	 * Map an ability's documented auth level to a permission callback.
	 *
	 * The REST controller behind each ability enforces its own permissions
	 * on execution; this gate mirrors the documented auth level so clients
	 * get an upfront answer from the Abilities API.
	 *
	 * @param string $auth Auth level: 'none', 'optional', 'required', 'admin', or 'cap:<plugin capability>'.
	 * @return callable
	 */
	private static function make_permission_callback( string $auth ): callable {
		if ( str_starts_with( $auth, 'cap:' ) ) {
			// The same plugin capability the REST route checks, so a role the owner delegated it to passes here too.
			$cap = substr( $auth, 4 );
			return static function () use ( $cap ): bool {
				return \WBGam\Engine\Capabilities::user_can( $cap );
			};
		}
		switch ( $auth ) {
			case 'admin':
				return static function (): bool {
					return current_user_can( 'manage_options' );
				};
			case 'required':
				return static function (): bool {
					return is_user_logged_in();
				};
			default:
				// 'none' / 'optional' - the proxied endpoint is public.
				return static function (): bool {
					return true;
				};
		}
	}

	/**
	 * Register the fallback /abilities REST route.
	 *
	 * @return void
	 */
	public static function register_fallback_route(): void {
		register_rest_route(
			self::NAMESPACE,
			'/abilities',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_abilities_response' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Build the REST response for the /abilities endpoint.
	 *
	 * @return \WP_REST_Response
	 */
	public static function get_abilities_response(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'plugin'      => 'wb-gamification',
				'version'     => WB_GAM_VERSION,
				'description' => 'Complete gamification engine for WordPress - points, badges, levels, leaderboards, challenges, streaks.',
				'abilities'   => self::get_abilities(),
			),
			200
		);
	}

	/**
	 * All gamification abilities with their metadata.
	 *
	 * Each ability describes an API capability - its endpoint, HTTP methods,
	 * parameters, and auth requirements - so AI agents and mobile apps
	 * can discover and invoke the right operations.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_abilities(): array {
		$base = rest_url( self::NAMESPACE );

		$integer_or_null = array( 'integer', 'null' );
		$badge_fields    = array(
			'name'          => array( 'type' => 'string' ),
			'description'   => array( 'type' => 'string' ),
			'image_url'     => array( 'type' => 'string' ),
			'category'      => array( 'type' => 'string' ),
			'is_credential' => array( 'type' => 'boolean' ),
			'validity_days' => array( 'type' => $integer_or_null ),
			'closes_at'     => array( 'type' => 'string' ),
			'max_earners'   => array( 'type' => $integer_or_null ),
			'backfill'      => array(
				'type'        => 'boolean',
				'description' => 'Also award the badge to members who already qualify. Default false.',
			),
			'condition'     => array(
				'type'        => 'object',
				'description' => 'Auto-award rule: { match: "all"|"any", conditions: [ { type, ... } ] }.',
			),
		);
		$badge_id        = array(
			'id' => array(
				'type'        => 'string',
				'description' => 'Badge identifier.',
				'required'    => true,
			),
		);
		$key_id          = array(
			'id' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => 'API key id, from list-api-keys.',
				'required'    => true,
			),
		);
		$visibility      = array(
			'show_rank'           => array( 'type' => 'boolean' ),
			'leaderboard_opt_out' => array( 'type' => 'boolean' ),
			'notification_mode'   => array( 'type' => 'string' ),
			'timezone'            => array(
				'type'        => 'string',
				'description' => 'Zone times are shown in, e.g. Asia/Kolkata. Empty follows the site.',
			),
		);
		$action_id       = array(
			'action_id' => array(
				'type'     => 'string',
				'required' => true,
			),
		);
		$action_pay      = $action_id + array(
			'enabled'    => array( 'type' => 'boolean' ),
			'points'     => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'point_type' => array( 'type' => 'string' ),
			'cooldown'   => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'daily_cap'  => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'weekly_cap' => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
		);
		// One ability, one method: see annotations().
		$one = static fn( string $label, string $description, string $path, string $method, array $parameters, string $auth, array $extra = array() ): array => array(
			'label'       => $label,
			'description' => $description,
			'endpoint'    => $base . $path,
			'methods'     => array( $method ),
			'parameters'  => $parameters,
			'auth'        => $auth,
			'category'    => 'gamification',
		) + $extra;

		return array(
			// === Read abilities ===
			'wb-gamification/read-leaderboard'     => array(
				'label'       => 'Read gamification leaderboard',
				'description' => 'Retrieve ranked member lists by points for any period (daily, weekly, monthly, all-time), one page at a time with a cursor and a total. Supports group scoping and currencies.',
				'endpoint'    => $base . '/leaderboard',
				'methods'     => array( 'GET' ),
				'parameters'  => array(
					// Period values must match LeaderboardController::get_scope_args()
					// - singular forms (`day`, `week`, `month`, `all`). Plural forms
					// (`daily`, `weekly`, `monthly`) get rejected by the controller's
					// sanitize_key + enum check. Enum-drift bug caught by
					// wppqa_check_enum_consistency 2026-05-03.
					'period'     => array(
						'type'    => 'string',
						'enum'    => array( 'all', 'day', 'week', 'month' ),
						'default' => 'all',
					),
					'limit'      => array(
						'type'    => 'integer',
						'default' => 10,
						'maximum' => 100,
					),
					// Forward-only paging: pass the previous response's `next_cursor` back. The response
					// also carries `total`, `has_more` and `offset`. A cursor needs a logged-in caller.
					'cursor'     => array(
						'type'    => 'string',
						'default' => '',
					),
					'point_type' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'auth'        => 'none',
				'category'    => 'gamification',
			),
			'wb-gamification/read-member'          => array(
				'label'       => 'Read member gamification profile',
				'description' => 'Get a member\'s total points, current level, earned badges, active streak, and rank.',
				'endpoint'    => $base . '/members/{id}',
				'methods'     => array( 'GET' ),
				'parameters'  => array(
					'id' => array(
						'type'        => 'integer',
						'description' => 'WordPress user ID',
						'required'    => true,
					),
				),
				'auth'        => 'optional',
				'category'    => 'gamification',
			),
			'wb-gamification/read-badges'          => array(
				'label'       => 'List badge definitions',
				'description' => 'Get all available badges with their name, image, description, and auto-award criteria.',
				'endpoint'    => $base . '/badges',
				'methods'     => array( 'GET' ),
				'auth'        => 'none',
				'category'    => 'gamification',
			),
			'wb-gamification/read-challenges'      => array(
				'label'       => 'List active challenges',
				'description' => 'Get current challenges with target action, progress, deadline, and bonus points.',
				'endpoint'    => $base . '/challenges',
				'methods'     => array( 'GET' ),
				'auth'        => 'optional',
				'category'    => 'gamification',
			),
			'wb-gamification/read-actions'         => array(
				'label'       => 'List registered gamification actions',
				'description' => 'Enumerate all point-earning actions with their values, cooldowns, and categories.',
				'endpoint'    => $base . '/actions',
				'methods'     => array( 'GET' ),
				'auth'        => 'none',
				'category'    => 'gamification',
			),
			'wb-gamification/read-member-badges'   => array(
				'label'       => 'Get member earned badges',
				'description' => 'List all badges a specific member has earned with dates.',
				'endpoint'    => $base . '/members/{id}/badges',
				'methods'     => array( 'GET' ),
				'me_default'  => true,
				'auth'        => 'optional',
				'category'    => 'gamification',
			),
			'wb-gamification/read-member-streak'   => array(
				'label'       => 'Get member streak data',
				'description' => 'Current streak count, longest streak, and contribution heatmap.',
				'endpoint'    => $base . '/members/{id}/streak',
				'methods'     => array( 'GET' ),
				'me_default'  => true,
				'auth'        => 'optional',
				'category'    => 'gamification',
			),

			// === Write abilities ===
			'wb-gamification/submit-event'         => array(
				'label'       => 'Submit a gamification event',
				'description' => 'Report a user action (e.g. post published, course completed) for point evaluation. The engine applies rules, cooldowns, and multipliers automatically.',
				'endpoint'    => $base . '/events',
				'methods'     => array( 'POST' ),
				'parameters'  => array(
					'action_id' => array(
						'type'        => 'string',
						'description' => 'Registered action ID',
						'required'    => true,
					),
					'user_id'   => array(
						'type'        => 'integer',
						'description' => 'User who performed the action',
						'required'    => true,
					),
					'object_id' => array(
						'type'        => 'integer',
						'description' => 'Related object ID (post, comment, etc.)',
						'default'     => 0,
					),
					'metadata'  => array(
						'type'        => 'object',
						'description' => 'Additional context',
						'default'     => new \stdClass(),
					),
				),
				'auth'        => 'required',
				'category'    => 'gamification',
			),
			'wb-gamification/award-points'         => array(
				'label'       => 'Manually award points',
				'description' => 'Give a member points by hand, with an optional note saying why. Recorded in their points history. Bypasses action rules.',
				// The hand-award route, as deduct-points uses: POST /events only takes registered actions,
				// so the 1.7.0 shape (action_id "manual") was refused with "Unknown action" (card 10550216563).
				'endpoint'    => $base . '/points/award',
				'methods'     => array( 'POST' ),
				'parameters'  => array(
					'user_id'    => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'points'     => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => \WBGam\Engine\PointsEngine::MAX_MANUAL_POINTS,
						'description' => 'The points to give.',
						'required'    => true,
					),
					'note'       => array(
						'type'        => 'string',
						'description' => 'Why the points are given. Kept in the points history.',
					),
					'point_type' => array( 'type' => 'string' ),
				),
				'auth'        => 'cap:wb_gam_award_manual',
				'category'    => 'gamification',
			),
			'wb-gamification/give-kudos'           => array(
				'label'       => 'Give kudos to another member',
				'description' => 'Send peer recognition with a message. Subject to daily limit.',
				'endpoint'    => $base . '/kudos',
				'methods'     => array( 'POST' ),
				'parameters'  => array(
					'receiver_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
					'message'     => array(
						'type'      => 'string',
						'maxLength' => 280,
					),
				),
				'auth'        => 'required',
				'category'    => 'gamification',
			),

			// === Member outcomes (1.7.1) ===
			'wb-gamification/read-member-points'   => array(
				'label'       => 'Get member points',
				'description' => 'A member\'s balance in each point type. Leave id out for your own.',
				'endpoint'    => $base . '/members/{id}/points',
				'methods'     => array( 'GET' ),
				'me_default'  => true,
				'auth'        => 'optional',
				'category'    => 'gamification',
			),
			'wb-gamification/read-member-level'    => array(
				'label'       => 'Get member level and next level',
				'description' => 'Current level, the next level and the points still needed. Leave id out for your own.',
				'endpoint'    => $base . '/members/{id}/level',
				'methods'     => array( 'GET' ),
				'me_default'  => true,
				'auth'        => 'optional',
				'category'    => 'gamification',
			),
			'wb-gamification/read-member-history'  => array(
				'label'       => 'Get member points history',
				'description' => 'What a member earned or lost and why, newest first, one page at a time. Members read their own; owners read anyone\'s.',
				'endpoint'    => $base . '/members/{id}/events',
				'methods'     => array( 'GET' ),
				'me_default'  => true,
				'parameters'  => array(
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
					'action'   => array(
						'type'        => 'string',
						'description' => 'Comma-separated action ids to filter by.',
					),
				),
				'auth'        => 'required',
				'category'    => 'gamification',
			),
			'wb-gamification/read-my-rank'         => array(
				'label'       => 'Get my leaderboard rank',
				'description' => 'The current member\'s rank and points on the leaderboard for a period.',
				'endpoint'    => $base . '/leaderboard/me',
				'methods'     => array( 'GET' ),
				'parameters'  => array(
					'period' => array(
						'type'    => 'string',
						'enum'    => array( 'all', 'day', 'week', 'month' ),
						'default' => 'all',
					),
				),
				'auth'        => 'required',
				'category'    => 'gamification',
			),
			'wb-gamification/read-my-kudos'        => array(
				'label'       => 'Get my kudos',
				'description' => 'Kudos the current member gave and received, and how many they can still give today.',
				'endpoint'    => $base . '/kudos/me',
				'methods'     => array( 'GET' ),
				'auth'        => 'required',
				'category'    => 'gamification',
			),
			'wb-gamification/read-my-visibility'   => $one( 'Read my visibility choices', 'Whether the member shows their level and points, stays off leaderboards, how they are notified and the zone times are shown in.', '/members/{id}/preferences', 'GET', array(), 'required', array( 'me_default' => true ) ),
			'wb-gamification/set-my-visibility'    => $one(
				'Change my visibility choices',
				'Change any of the member\'s visibility, notification and time zone choices.',
				'/members/{id}/preferences',
				'POST',
				$visibility,
				'required',
				array(
					'me_default'  => true,
					'annotations' => array( 'idempotent' => true ),
				)
			),
			'wb-gamification/manage-my-visibility' => array(
				'label'       => 'Read or change my visibility choices',
				'description' => 'Deprecated: use read-my-visibility and set-my-visibility. Read (input.method GET) or change (POST) the member\'s choices.',
				'endpoint'    => $base . '/members/{id}/preferences',
				'methods'     => array( 'GET', 'POST' ),
				'me_default'  => true,
				'parameters'  => $visibility,
				'annotations' => array( 'idempotent' => true ),
				'auth'        => 'required',
				'category'    => 'gamification',
			),
			'wb-gamification/list-rewards'         => array(
				'label'       => 'List rewards in the store',
				'description' => 'Rewards members can redeem, with their cost and point type.',
				'endpoint'    => $base . '/redemptions/items',
				'methods'     => array( 'GET' ),
				'auth'        => 'none',
				'category'    => 'gamification',
			),
			'wb-gamification/redeem-reward'        => array(
				'label'       => 'Redeem a reward',
				'description' => 'Spend the current member\'s points on one reward. Refused while the member is excluded or suspended, or short of points.',
				'endpoint'    => $base . '/redemptions',
				'methods'     => array( 'POST' ),
				'parameters'  => array(
					'item_id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
				),
				'annotations' => array( 'destructive' => true ),
				'auth'        => 'required',
				'category'    => 'gamification',
			),
			'wb-gamification/read-my-redemptions'  => array(
				'label'       => 'Get my redemptions',
				'description' => 'Rewards the current member redeemed and their status.',
				'endpoint'    => $base . '/redemptions/me',
				'methods'     => array( 'GET' ),
				'auth'        => 'required',
				'category'    => 'gamification',
			),
			'wb-gamification/read-levels'          => array(
				'label'       => 'List levels',
				'description' => 'Every level with the points it starts at.',
				'endpoint'    => $base . '/levels',
				'methods'     => array( 'GET' ),
				'auth'        => 'none',
				'category'    => 'gamification',
			),

			// === Admin abilities ===
			'wb-gamification/create-badge'         => $one(
				'Create a badge',
				'Add a badge definition, with an optional auto-award rule.',
				'/badges',
				'POST',
				array(
					'id'   => $badge_id['id'],
					'name' => array(
						'type'     => 'string',
						'required' => true,
					),
				) + $badge_fields,
				'cap:wb_gam_manage_badges'
			),
			'wb-gamification/update-badge'         => $one( 'Update a badge', 'Change the given fields of a badge definition.', '/badges/{id}', 'PUT', $badge_id + $badge_fields, 'cap:wb_gam_manage_badges' ),
			'wb-gamification/delete-badge'         => $one( 'Delete a badge', 'Remove a badge definition.', '/badges/{id}', 'DELETE', $badge_id, 'cap:wb_gam_manage_badges' ),
			'wb-gamification/manage-badges'        => array(
				'label'       => 'Manage badge definitions',
				'description' => 'Deprecated: use read-badges, create-badge, update-badge and delete-badge. List (input.method GET) or create (POST) badges.',
				'endpoint'    => $base . '/badges',
				'methods'     => array( 'GET', 'POST', 'PUT', 'DELETE' ),
				'auth'        => 'cap:wb_gam_manage_badges',
				'category'    => 'gamification',
			),
			'wb-gamification/list-api-keys'        => $one( 'List API keys', 'Every API key with its label, site and last use. Secrets are never returned.', '/api-keys', 'GET', array(), 'admin' ),
			'wb-gamification/create-api-key'       => $one(
				'Create an API key',
				'Create a key that acts as the current user. The secret is returned once.',
				'/api-keys',
				'POST',
				array(
					'label'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'site_id' => array( 'type' => 'string' ),
				),
				'admin'
			),
			'wb-gamification/revoke-api-key'       => $one( 'Revoke an API key', 'Stop a key from working and keep its record.', '/api-keys/{id}/revoke', 'POST', $key_id, 'admin', array( 'annotations' => array( 'destructive' => true ) ) ),
			'wb-gamification/delete-api-key'       => $one( 'Delete an API key', 'Remove a key and its record.', '/api-keys/{id}', 'DELETE', $key_id, 'admin' ),
			'wb-gamification/manage-api-keys'      => array(
				'label'       => 'Manage API keys',
				'description' => 'Deprecated: use list-api-keys, create-api-key, revoke-api-key and delete-api-key. List (input.method GET) or create (POST) keys.',
				'endpoint'    => $base . '/api-keys',
				'methods'     => array( 'GET', 'POST', 'DELETE' ),
				'auth'        => 'admin',
				'category'    => 'gamification',
			),
			// === Owner outcomes (1.7.1) ===
			'wb-gamification/change-action'        => $one( 'Change how an action pays', 'Switch an earning action on or off and set its points, point type and limits. The response carries the settings before the change under "previous".', '/actions/{action_id}/overrides', 'POST', $action_pay, 'cap:wb_gam_manage_rules', array( 'annotations' => array( 'idempotent' => true ) ) ),
			'wb-gamification/reset-action'         => $one( 'Restore how an action pays', 'Restore an earning action\'s default settings.', '/actions/{action_id}/overrides', 'DELETE', $action_id, 'cap:wb_gam_manage_rules' ),
			'wb-gamification/set-action'           => array(
				'label'       => 'Change or restore how an action pays',
				'description' => 'Deprecated: use change-action and reset-action. Run with DELETE; input.method POST (the default) changes the settings, DELETE restores the defaults.',
				'endpoint'    => $base . '/actions/{action_id}/overrides',
				'methods'     => array( 'POST', 'DELETE' ),
				'parameters'  => $action_pay,
				'annotations' => array( 'idempotent' => true ),
				'auth'        => 'cap:wb_gam_manage_rules',
				'category'    => 'gamification',
			),
			'wb-gamification/deduct-points'        => array(
				'label'       => 'Deduct points from a member',
				'description' => 'Take points from a member with a note saying why. Recorded in their points history; never below zero.',
				'endpoint'    => $base . '/points/award',
				'methods'     => array( 'POST' ),
				'parameters'  => array(
					'user_id'    => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'points'     => array(
						'type'        => 'integer',
						'minimum'     => -\WBGam\Engine\PointsEngine::MAX_MANUAL_POINTS,
						'maximum'     => -1,
						'description' => 'A negative number: the points to take.',
						'required'    => true,
					),
					// The route's `note` is what the ledger keeps (its `reason` is only the award toast).
					'note'       => array(
						'type'        => 'string',
						'minLength'   => 1,
						'description' => 'Why the points are taken. Kept in the points history.',
						'required'    => true,
					),
					'point_type' => array( 'type' => 'string' ),
				),
				'annotations' => array( 'destructive' => true ),
				'auth'        => 'cap:wb_gam_award_manual',
				'category'    => 'gamification',
			),
			'wb-gamification/award-badge'          => array(
				'label'       => 'Award a badge to a member',
				'description' => 'Give a member a badge by hand. A member who already holds it keeps one copy.',
				'endpoint'    => $base . '/badges/{badge_id}/award',
				'methods'     => array( 'POST' ),
				'parameters'  => array(
					'badge_id' => array(
						'type'     => 'string',
						'required' => true,
					),
					'user_id'  => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
				),
				'annotations' => array( 'idempotent' => true ),
				'auth'        => 'cap:wb_gam_manage_badges',
				'category'    => 'gamification',
			),
			'wb-gamification/create-challenge'     => array(
				'label'       => 'Create a challenge',
				'description' => 'Start a challenge: an action members repeat to a target for bonus points, with optional start and end.',
				'endpoint'    => $base . '/challenges',
				'methods'     => array( 'POST' ),
				'parameters'  => array(
					'title'        => array(
						'type'     => 'string',
						'required' => true,
					),
					'description'  => array( 'type' => 'string' ),
					'action_id'    => array(
						'type'     => 'string',
						'required' => true,
					),
					'target'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'bonus_points' => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'starts_at'    => array( 'type' => 'string' ),
					'ends_at'      => array( 'type' => 'string' ),
				),
				'auth'        => 'cap:wb_gam_manage_challenges',
				'category'    => 'gamification',
			),
			'wb-gamification/end-challenge'        => array(
				'label'       => 'Delete a challenge',
				'description' => 'Remove a challenge. Points members already earned from it stay.',
				'endpoint'    => $base . '/challenges/{id}',
				'methods'     => array( 'DELETE' ),
				'parameters'  => array(
					'id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
				),
				'auth'        => 'cap:wb_gam_manage_challenges',
				'category'    => 'gamification',
			),
		);
	}
}
