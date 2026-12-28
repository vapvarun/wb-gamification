<?php
/**
 * WP Abilities API Registration
 *
 * Registers gamification abilities with the WP Abilities API (6.9+)
 * and provides a fallback REST endpoint for older WP versions.
 *
 * Abilities are for site administrators only: their own tools, the demo installer and an
 * assistant working for them. The REST routes stay open to the members they always served.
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
	 * What each ability does to the site: readonly, destructive, idempotent, open_world.
	 *
	 * Core picks the verb of the run endpoint from these: GET when read-only, DELETE when destructive
	 * and idempotent, POST otherwise. open_world: it can lead to an email or a webhook call.
	 *
	 * @var array<string, array{0:bool, 1:bool, 2:bool, 3:bool}>
	 */
	private const ANNOTATIONS = array(
		'read-leaderboard'     => array( true, false, true, false ),
		'read-member'          => array( true, false, true, false ),
		'read-badges'          => array( true, false, true, false ),
		'read-challenges'      => array( true, false, true, false ),
		'read-actions'         => array( true, false, true, false ),
		'read-member-badges'   => array( true, false, true, false ),
		'read-member-streak'   => array( true, false, true, false ),
		'submit-event'         => array( false, false, false, true ),
		'award-points'         => array( false, false, false, true ),
		'give-kudos'           => array( false, false, false, true ),
		'read-member-points'   => array( true, false, true, false ),
		'read-member-level'    => array( true, false, true, false ),
		'read-member-history'  => array( true, false, true, false ),
		'read-my-rank'         => array( true, false, true, false ),
		'read-my-kudos'        => array( true, false, true, false ),
		'read-my-visibility'   => array( true, false, true, false ),
		'set-my-visibility'    => array( false, false, true, false ),
		'manage-my-visibility' => array( false, false, true, false ),
		'list-rewards'         => array( true, false, true, false ),
		'redeem-reward'        => array( false, true, false, true ),
		'read-my-redemptions'  => array( true, false, true, false ),
		'read-levels'          => array( true, false, true, false ),
		'create-badge'         => array( false, false, false, true ),
		'update-badge'         => array( false, false, true, true ),
		'delete-badge'         => array( false, true, true, false ),
		'manage-badges'        => array( false, false, false, true ),
		'list-api-keys'        => array( true, false, true, false ),
		'create-api-key'       => array( false, false, false, false ),
		'revoke-api-key'       => array( false, true, true, false ),
		'delete-api-key'       => array( false, true, true, false ),
		'manage-api-keys'      => array( false, false, false, false ),
		'change-action'        => array( false, false, true, false ),
		'reset-action'         => array( false, true, true, false ),
		'set-action'           => array( false, true, true, false ),
		'deduct-points'        => array( false, true, false, false ),
		'award-badge'          => array( false, false, true, true ),
		'create-challenge'     => array( false, false, false, false ),
		'end-challenge'        => array( false, true, true, false ),
		'describe'             => array( true, false, true, false ),
		'get-settings'         => array( true, false, true, false ),
		'update-settings'      => array( false, false, true, false ),
		'get-setup-state'      => array( true, false, true, false ),
		'run-setup'            => array( false, false, true, false ),
		'get-demo-state'       => array( true, false, true, false ),
		'seed-demo'            => array( false, false, false, false ),
		'remove-demo'          => array( false, true, true, false ),
		'launch'               => array( false, true, true, false ),
		'export-settings'      => array( true, false, true, false ),
		'import-settings'      => array( false, true, false, false ), // Not promised: as a DELETE the whole document would have to fit in the address.
	);

	/** Rows a list answers when the caller does not say how many. */
	private const SHORT_LIST = 10;

	/** Where a list holds its rows, first match wins. */
	private const ROW_KEYS = array( 'items', 'rows', 'history', 'entries', 'settings' );

	/** Admin screen with the whole list, by ability. A list not named here has none. */
	private const SCREENS = array(
		'read-badges'               => 'wb-gamification-badges',
		'read-challenges'           => 'wb-gam-challenges',
		'read-actions'              => 'wb-gamification#points',
		'list-rewards'              => 'wb-gam-redemption',
		'read-levels'               => 'wb-gam-levels',
		'list-api-keys'             => 'wb-gam-api-keys',
		'list-rules'                => 'wb-gamification#rules',
		'list-point-types'          => 'wb-gam-point-types',
		'list-conversions'          => 'wb-gam-conversions',
		'list-webhooks'             => 'wb-gam-webhooks',
		'list-submissions'          => 'wb-gam-submissions',
		'list-community-challenges' => 'wb-gam-community-challenges',
		'list-redemptions'          => 'wb-gam-redemption',
		'list-members'              => 'wb-gamification-members',
		'list-kudos'                => 'wb-gamification-kudos-moderation',
	);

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
			wp_register_ability( $id, self::ability_args( $id, $ability ) );
		}
	}

	/**
	 * One ability, as wp_register_ability() takes it.
	 *
	 * @since 1.7.3
	 *
	 * @param string               $id      Ability name.
	 * @param array<string, mixed> $ability Definition from get_abilities().
	 * @return array<string, mixed>
	 */
	public static function ability_args( string $id, array $ability ): array {
		/**
		 * Filters whether AI tools (an MCP bridge, an AI chat) are offered this ability.
		 *
		 * The ability stays registered and in the abilities REST API either way.
		 *
		 * @since 1.7.3
		 *
		 * @param bool   $is_public Whether to offer it. Default true.
		 * @param string $id        Ability name.
		 */
		$is_public = (bool) apply_filters( 'wb_gam_ability_public', true, $id );

		return array(
			'label'               => $ability['label'],
			'description'         => $ability['description'],
			'category'            => $ability['category'],
			'execute_callback'    => self::make_execute_callback( $ability ),
			'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
			'input_schema'        => self::make_input_schema( $id, $ability ),
			'output_schema'       => $ability['output'],
			'meta'                => array(
				'annotations'  => $ability['annotations'],
				'show_in_rest' => true,
				'public'       => $is_public,
			),
		);
	}

	/**
	 * Whether a caller has to send confirm: true.
	 *
	 * @param array<string, mixed> $ability Ability definition from get_abilities().
	 * @return bool
	 */
	private static function needs_confirm( array $ability ): bool {
		return $ability['annotations']['destructive'] || ! empty( $ability['ask'] );
	}

	/**
	 * Derive the ability's JSON input schema from its parameter metadata.
	 *
	 * Core refuses to execute an ability with input unless an input schema
	 * exists, so every ability gets at least an empty object schema. The
	 * per-parameter `required` booleans collapse into the object-level
	 * `required` array JSON Schema expects.
	 *
	 * @param string               $id      Ability name.
	 * @param array<string, mixed> $ability Ability definition from get_abilities().
	 * @return array<string, mixed>
	 */
	private static function make_input_schema( string $id, array $ability ): array {
		$properties = array();
		$required   = array();

		$parameters = (array) ( $ability['parameters'] ?? array() );
		if ( ! empty( $ability['me_default'] ) ) {
			// Member reads: leave the id out to read your own record.
			$parameters = array(
				'id' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'WordPress user ID. Your own when left out.',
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

		if ( self::needs_confirm( $ability ) ) {
			$properties['confirm'] = array(
				'type'        => 'boolean',
				'enum'        => array( true ),
				'description' => 'Must be true. This removes or overwrites something, or reaches many people or an outside service, so ask the site owner first.',
			);
			$required[]            = 'confirm';
		}

		$schema = array(
			'type'                 => 'object',
			'additionalProperties' => false,
		);
		if ( array() !== $properties ) {
			$schema['properties'] = AbilityInputs::describe( substr( $id, strlen( 'wb-gamification/' ) ), $properties );
		}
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
			$input = is_array( $input ) ? $input : array();
			$list  = $ability['list'] ?? array();
			if ( $list ) {
				$input += $list['defaults'];
			}
			$asked = $input;
			if ( ! empty( $list['slice'] ) ) {
				unset( $input['page'], $input['per_page'] ); // The route answers the whole list.
			}
			if ( self::needs_confirm( $ability ) && empty( $ability['route_confirm'] ) ) {
				unset( $input['confirm'] ); // Core checked it; the route does not know it.
			}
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
					// An action id may hold a slash (MyPlugin/Do.Thing) and its route takes it whole.
					return 'action_id' === $matches[1] ? (string) $value : rawurlencode( (string) $value );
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
			if ( 'GET' === $method || 'DELETE' === $method ) {
				$request->set_query_params( $input );
			} else {
				$request->set_body_params( $input );
			}

			$response = rest_do_request( $request );
			if ( $response->is_error() ) {
				return $response->as_error();
			}

			$data = $response->get_data();
			// A route that answers a bare list: the total travels in a header an ability cannot send.
			if ( is_array( $data ) && array_is_list( $data ) && isset( $ability['output']['properties']['items'] ) ) {
				$data  = array( 'items' => $data );
				$total = $response->get_headers()['X-WP-Total'] ?? null;
				if ( null !== $total ) {
					$data['total'] = (int) $total;
				}
			}
			return $list && is_array( $data ) ? self::short_list( $data, $response->get_headers(), $ability, $asked ) : $data;
		};
	}

	/**
	 * Give a reading ability that answers a list its page inputs and the fields every list has.
	 *
	 * @param string               $name    Ability name without the prefix.
	 * @param array<string, mixed> $ability Definition.
	 * @return array<string, mixed>
	 */
	private static function as_list( string $name, array $ability ): array {
		$fields = $ability['output']['properties'];
		$key    = current( array_intersect( self::ROW_KEYS, array_keys( $fields ) ) );
		if ( ! $ability['annotations']['readonly'] || ! $key ) {
			return $ability;
		}

		$parameters = (array) ( $ability['parameters'] ?? array() );
		$size       = isset( $parameters['limit'] ) ? 'limit' : 'per_page';
		$slice      = ! isset( $parameters[ $size ] );
		if ( $slice ) {
			$parameters += array(
				'page'     => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'per_page' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			);
		}
		$parameters[ $size ]['default'] = self::SHORT_LIST;
		$parameters[ $size ]['maximum'] = min( 100, $parameters[ $size ]['maximum'] ?? 100 );

		$defaults = array( $size => self::SHORT_LIST );
		if ( isset( $parameters['page'] ) ) {
			$parameters['page']['default'] = 1;
			$defaults['page']              = 1;
			$fields                       += array( 'has_more' => array( 'type' => 'boolean' ) );
		}
		$screen = self::SCREENS[ $name ] ?? '';
		if ( $screen ) {
			$fields['more_url'] = array(
				'type'        => 'string',
				'description' => 'Admin screen with the whole list. Give the site owner this link when there is more. It may show more than the filters asked for.',
			);
		}

		$ability['parameters']           = $parameters;
		$ability['output']['properties'] = $fields;
		$ability['list']                 = compact( 'key', 'slice', 'defaults', 'screen' );
		return $ability;
	}

	/**
	 * One page of a list, with only the row fields its schema names.
	 *
	 * @param array<string, mixed> $data    Answer of the route.
	 * @param array<string, mixed> $headers Its headers.
	 * @param array<string, mixed> $ability Definition.
	 * @param array<string, mixed> $asked   Input, page and size filled in.
	 * @return array<string, mixed>
	 */
	private static function short_list( array $data, array $headers, array $ability, array $asked ): array {
		$list  = $ability['list'];
		$rows  = (array) ( $data[ $list['key'] ] ?? array() );
		$total = (int) ( $headers['X-WP-Total'] ?? $data['total'] ?? 0 );
		if ( $list['slice'] ) {
			$total = count( $rows );
			$rows  = array_slice( $rows, ( $asked['page'] - 1 ) * $asked['per_page'], (int) $asked['per_page'] );

			$data['total'] = $total;
			if ( isset( $data['pages'] ) ) {
				$data['pages'] = max( 1, (int) ceil( $total / $asked['per_page'] ) );
			}
		}

		$named = $ability['output']['properties'][ $list['key'] ]['items']['properties'] ?? array();

		$data[ $list['key'] ] = array_map( static fn( $row ): array => $named ? array_intersect_key( (array) $row, $named ) : (array) $row, $rows );
		if ( isset( $asked['page'] ) ) {
			$data['has_more'] = $asked['page'] * $asked['per_page'] < $total;
		}
		if ( $list['screen'] ) {
			$search           = (string) ( $asked['search'] ?? '' );
			$data['more_url'] = admin_url( 'admin.php?page=' . $list['screen'] . ( '' === $search ? '' : '&s=' . rawurlencode( $search ) ) );
		}
		return $data;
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
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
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
	 * Each is backed by the REST route that already does the job: its endpoint, methods and
	 * parameters. `annotations` are written per ability and true to what it does.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_abilities(): array {
		$base    = rest_url( self::NAMESPACE );
		$outputs = AbilityOutputs::all();

		$integer_or_null = array( 'integer', 'null' );
		$date            = array(
			'type'        => 'string',
			'maxLength'   => 32,
			'description' => 'UTC, such as 2026-10-01 09:30.',
		);
		$point_type      = array(
			'type'        => 'string',
			'pattern'     => '^[a-z0-9_-]*$',
			'description' => 'Point type id. The main one when left out.',
		);
		$badge_fields    = array(
			'name'          => array( 'type' => 'string' ),
			'description'   => array( 'type' => 'string' ),
			'image_url'     => array( 'type' => 'string' ),
			'category'      => array( 'type' => 'string' ),
			'is_credential' => array( 'type' => 'boolean' ),
			'validity_days' => array( 'type' => $integer_or_null ),
			'closes_at'     => $date,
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
		$new_badge       = array(
			'id'   => array( 'type' => 'string' ),
			'name' => array( 'type' => 'string' ),
		) + $badge_fields;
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
			'notification_mode'   => array(
				'type' => 'string',
				'enum' => \WBGam\Engine\MemberPrefs::NOTIFICATION_MODES,
			),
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
			'enabled'     => array( 'type' => 'boolean' ),
			'submittable' => array(
				'type'        => 'boolean',
				'description' => 'Members can send this in for review.',
			),
			'points'      => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'point_type'  => $point_type,
			'cooldown'    => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'daily_cap'   => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'weekly_cap'  => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
		);
		// One ability, one method.
		$one = static fn( string $label, string $description, string $path, string $method, array $parameters = array(), array $extra = array() ): array => array(
			'label'       => $label,
			'description' => $description,
			'endpoint'    => $base . $path,
			'methods'     => array( $method ),
			'parameters'  => $parameters,
			'category'    => 'gamification',
		) + $extra;

		$abilities = array(
			// === Read abilities ===
			'wb-gamification/read-leaderboard'     => array(
				'label'       => __( 'Read gamification leaderboard', 'wb-gamification' ),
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
					'point_type' => $point_type,
				),
				'category'    => 'gamification',
			),
			'wb-gamification/read-member'          => array(
				'label'       => __( 'Read member gamification profile', 'wb-gamification' ),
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
				'category'    => 'gamification',
			),
			'wb-gamification/read-badges'          => array(
				'label'       => __( 'List badge definitions', 'wb-gamification' ),
				'description' => 'Get all available badges with their name, image, description, and auto-award criteria.',
				'endpoint'    => $base . '/badges',
				'methods'     => array( 'GET' ),
				'category'    => 'gamification',
			),
			'wb-gamification/read-challenges'      => array(
				'label'       => __( 'List active challenges', 'wb-gamification' ),
				'description' => 'Get current challenges with target action, progress, deadline, and bonus points.',
				'endpoint'    => $base . '/challenges',
				'methods'     => array( 'GET' ),
				'category'    => 'gamification',
			),
			'wb-gamification/read-actions'         => array(
				'label'       => __( 'List registered gamification actions', 'wb-gamification' ),
				'description' => 'Enumerate all point-earning actions with their values, cooldowns, and categories.',
				'endpoint'    => $base . '/actions',
				'methods'     => array( 'GET' ),
				'category'    => 'gamification',
			),
			'wb-gamification/read-member-badges'   => array(
				'label'       => __( 'Get member earned badges', 'wb-gamification' ),
				'description' => 'List all badges a specific member has earned with dates.',
				'endpoint'    => $base . '/members/{id}/badges',
				'methods'     => array( 'GET' ),
				'me_default'  => true,
				'category'    => 'gamification',
			),
			'wb-gamification/read-member-streak'   => array(
				'label'       => __( 'Get member streak data', 'wb-gamification' ),
				'description' => 'Current streak count, longest streak, and contribution heatmap.',
				'endpoint'    => $base . '/members/{id}/streak',
				'methods'     => array( 'GET' ),
				'me_default'  => true,
				'category'    => 'gamification',
			),

			// === Write abilities ===
			'wb-gamification/submit-event'         => array(
				'label'       => __( 'Submit a gamification event', 'wb-gamification' ),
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
						'minimum'     => 0,
						'description' => 'Related object ID (post, comment, etc.)',
					),
					'metadata'  => array(
						'type'        => 'object',
						'description' => 'Additional context',
					),
				),
				'category'    => 'gamification',
			),
			'wb-gamification/award-points'         => array(
				'label'       => __( 'Manually award points', 'wb-gamification' ),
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
					'point_type' => $point_type,
				),
				'category'    => 'gamification',
			),
			'wb-gamification/give-kudos'           => array(
				'label'       => __( 'Give kudos to another member', 'wb-gamification' ),
				'description' => 'Thank a member with a message, as yourself or for another member (user_id). Past the daily number, kudos still send but earn no points.',
				'endpoint'    => $base . '/kudos',
				'methods'     => array( 'POST' ),
				'parameters'  => array(
					'receiver_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
					'message'     => array(
						'type'      => 'string',
						'maxLength' => 255,
					),
					'user_id'     => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => 'Member who gives it. You when left out.',
					),
				),
				'category'    => 'gamification',
			),

			// === Member outcomes (1.7.1) ===
			'wb-gamification/read-member-points'   => array(
				'label'       => __( 'Get member points', 'wb-gamification' ),
				'description' => 'A member\'s balance in each point type, and their points history, newest first, one page at a time.',
				'endpoint'    => $base . '/members/{id}/points',
				'methods'     => array( 'GET' ),
				'me_default'  => true,
				'parameters'  => array(
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'category'    => 'gamification',
			),
			'wb-gamification/read-member-level'    => array(
				'label'       => __( 'Get member level and next level', 'wb-gamification' ),
				'description' => 'Current level, the next level and the points still needed.',
				'endpoint'    => $base . '/members/{id}/level',
				'methods'     => array( 'GET' ),
				'me_default'  => true,
				'category'    => 'gamification',
			),
			'wb-gamification/read-member-history'  => array(
				'label'       => __( 'Get member points history', 'wb-gamification' ),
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
				'category'    => 'gamification',
			),
			'wb-gamification/read-my-rank'         => array(
				'label'       => __( 'Get my leaderboard rank', 'wb-gamification' ),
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
				'category'    => 'gamification',
			),
			'wb-gamification/read-my-kudos'        => array(
				'label'       => __( 'Get my kudos', 'wb-gamification' ),
				'description' => 'Kudos the current member gave and received, and how many they can still give today.',
				'endpoint'    => $base . '/kudos/me',
				'methods'     => array( 'GET' ),
				'category'    => 'gamification',
			),
			'wb-gamification/read-my-visibility'   => $one( __( 'Read my visibility choices', 'wb-gamification' ), 'Whether the member shows their level and points, stays off leaderboards, how they are notified and the zone times are shown in.', '/members/{id}/preferences', 'GET', array(), array( 'me_default' => true ) ),
			'wb-gamification/set-my-visibility'    => $one(
				__( 'Change my visibility choices', 'wb-gamification' ),
				'Change any of the member\'s visibility, notification and time zone choices.',
				'/members/{id}/preferences',
				'POST',
				$visibility,
				array( 'me_default' => true )
			),
			'wb-gamification/manage-my-visibility' => array(
				'label'       => __( 'Read or change my visibility choices', 'wb-gamification' ),
				'description' => 'Deprecated: use read-my-visibility and set-my-visibility. Read (input.method GET) or change (POST) the member\'s choices.',
				'endpoint'    => $base . '/members/{id}/preferences',
				'methods'     => array( 'GET', 'POST' ),
				'me_default'  => true,
				'parameters'  => $visibility,
				'category'    => 'gamification',
			),
			'wb-gamification/list-rewards'         => array(
				'label'       => __( 'List rewards in the store', 'wb-gamification' ),
				'description' => 'Rewards members can redeem, with their cost and point type.',
				'endpoint'    => $base . '/redemptions/items',
				'methods'     => array( 'GET' ),
				'category'    => 'gamification',
			),
			'wb-gamification/redeem-reward'        => array(
				'label'       => __( 'Redeem a reward', 'wb-gamification' ),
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
				'category'    => 'gamification',
			),
			'wb-gamification/read-my-redemptions'  => array(
				'label'       => __( 'Get my redemptions', 'wb-gamification' ),
				'description' => 'The latest 20 rewards the current member redeemed and their status.',
				'endpoint'    => $base . '/redemptions/me',
				'methods'     => array( 'GET' ),
				'category'    => 'gamification',
			),
			'wb-gamification/read-levels'          => array(
				'label'       => __( 'List levels', 'wb-gamification' ),
				'description' => 'Every level with the points it starts at.',
				'endpoint'    => $base . '/levels',
				'methods'     => array( 'GET' ),
				'category'    => 'gamification',
			),

			// === Admin abilities ===
			'wb-gamification/create-badge'         => $one(
				__( 'Create a badge', 'wb-gamification' ),
				'Add a badge definition, with an optional auto-award rule.',
				'/badges',
				'POST',
				array(
					'id'   => $badge_id['id'],
					'name' => array(
						'type'     => 'string',
						'required' => true,
					),
				) + $badge_fields
			),
			'wb-gamification/update-badge'         => $one( __( 'Update a badge', 'wb-gamification' ), 'Change the given fields of a badge definition.', '/badges/{id}', 'PUT', $badge_id + $badge_fields ),
			'wb-gamification/delete-badge'         => $one( __( 'Delete a badge', 'wb-gamification' ), 'Remove a badge definition.', '/badges/{id}', 'DELETE', $badge_id ),
			'wb-gamification/manage-badges'        => array(
				'label'       => __( 'Manage badge definitions', 'wb-gamification' ),
				'description' => 'Deprecated: use read-badges, create-badge, update-badge and delete-badge. List (input.method GET) or create (POST) badges.',
				'endpoint'    => $base . '/badges',
				'methods'     => array( 'GET', 'POST' ),
				'parameters'  => $new_badge,
				'category'    => 'gamification',
			),
			'wb-gamification/list-api-keys'        => $one( __( 'List API keys', 'wb-gamification' ), 'Every API key with its label, site and last use. Secrets are never returned.', '/api-keys', 'GET' ),
			'wb-gamification/create-api-key'       => $one(
				__( 'Create an API key', 'wb-gamification' ),
				'Create a key that acts as the current user. The secret is returned once.',
				'/api-keys',
				'POST',
				array(
					'label'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'site_id' => array( 'type' => 'string' ),
				)
			),
			'wb-gamification/revoke-api-key'       => $one( __( 'Revoke an API key', 'wb-gamification' ), 'Stop a key from working and keep its record.', '/api-keys/{id}/revoke', 'POST', $key_id ),
			'wb-gamification/delete-api-key'       => $one( __( 'Delete an API key', 'wb-gamification' ), 'Remove a key and its record.', '/api-keys/{id}', 'DELETE', $key_id ),
			'wb-gamification/manage-api-keys'      => array(
				'label'       => __( 'Manage API keys', 'wb-gamification' ),
				'description' => 'Deprecated: use list-api-keys, create-api-key, revoke-api-key and delete-api-key. List (input.method GET) or create (POST) keys.',
				'endpoint'    => $base . '/api-keys',
				'methods'     => array( 'GET', 'POST' ),
				'parameters'  => array(
					'label'   => array( 'type' => 'string' ),
					'site_id' => array( 'type' => 'string' ),
				),
				'category'    => 'gamification',
			),
			// === Owner outcomes (1.7.1) ===
			'wb-gamification/change-action'        => $one( __( 'Change how an action pays', 'wb-gamification' ), 'Switch an earning action on or off and set its points, point type and limits. The response carries the settings before the change under "previous".', '/actions/{action_id}/overrides', 'POST', $action_pay ),
			'wb-gamification/reset-action'         => $one( __( 'Restore how an action pays', 'wb-gamification' ), 'Restore an earning action\'s default settings.', '/actions/{action_id}/overrides', 'DELETE', $action_id ),
			'wb-gamification/set-action'           => array(
				'label'       => __( 'Change or restore how an action pays', 'wb-gamification' ),
				'description' => 'Deprecated: use change-action and reset-action. Run with DELETE; input.method POST (the default) changes the settings, DELETE restores the defaults.',
				'endpoint'    => $base . '/actions/{action_id}/overrides',
				'methods'     => array( 'POST', 'DELETE' ),
				'parameters'  => $action_pay,
				'category'    => 'gamification',
			),
			'wb-gamification/deduct-points'        => array(
				'label'       => __( 'Deduct points from a member', 'wb-gamification' ),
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
					'point_type' => $point_type,
				),
				'category'    => 'gamification',
			),
			'wb-gamification/award-badge'          => array(
				'label'       => __( 'Award a badge to a member', 'wb-gamification' ),
				'description' => 'Give a member a badge by hand. A member who already holds it keeps one copy.',
				'endpoint'    => $base . '/badges/{badge_id}/award',
				'methods'     => array( 'POST' ),
				'parameters'  => array(
					'badge_id'  => array(
						'type'     => 'string',
						'required' => true,
					),
					'user_id'   => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'earned_at' => array( 'description' => 'When it was earned, UTC, such as 2026-10-01 09:30. Now when left out; never in the future.' ) + $date,
				),
				'category'    => 'gamification',
			),
			'wb-gamification/create-challenge'     => array(
				'label'       => __( 'Create a challenge', 'wb-gamification' ),
				'description' => 'Start a challenge: an action members repeat to a target for bonus points, with optional start and end.',
				'endpoint'    => $base . '/challenges',
				'methods'     => array( 'POST' ),
				'parameters'  => array(
					'title'        => array(
						'type'     => 'string',
						'required' => true,
					),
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
					'starts_at'    => $date,
					'ends_at'      => $date,
				),
				'category'    => 'gamification',
			),
			'wb-gamification/end-challenge'        => array(
				'label'       => __( 'Delete a challenge', 'wb-gamification' ),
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
				'category'    => 'gamification',
			),

			// === Owner abilities every Wbcom plugin has, under the same names (1.7.3) ===
			'wb-gamification/describe'             => $one( __( 'Describe WB Gamification', 'wb-gamification' ), 'What the plugin is and does on this site: version, the kinds of demo content and the settings groups.', '/admin/describe', 'GET' ),
			'wb-gamification/get-settings'         => $one( __( 'Find settings', 'wb-gamification' ), 'Settings with their id, what they do, where they live in the admin, current value, default and choices. Search in plain words, or name one section. What each action pays is in read-actions.', '/admin/settings', 'GET', AdminController::find_args() ),
			'wb-gamification/update-settings'      => $one( __( 'Change settings', 'wb-gamification' ), 'Change one or more settings by id (find the ids with get-settings). All or nothing: when any value is wrong, nothing is changed and the answer says why. Returns the old and new value of each. With dry_run it only checks, and marks the changes that need confirm: true.', '/admin/settings', 'POST', AdminController::update_args() ),
			'wb-gamification/get-setup-state'      => $one( __( 'Get the setup state', 'wb-gamification' ), 'Whether members can use gamification, and each setup step with what is missing and where to fix it. Steps that are not required are advice.', '/admin/setup', 'GET' ),
			'wb-gamification/run-setup'            => $one( __( 'Finish the setup', 'wb-gamification' ), 'Creates the Gamification page when it is missing and saves the answers you send. A choice the owner already made is kept and listed in kept. launch opens it to members and needs confirm: true. With dry_run it only says what it would do.', '/admin/setup', 'POST', AdminController::setup_args() ),
			'wb-gamification/get-demo-state'       => $one( __( 'Get the demo state', 'wb-gamification' ), 'Whether demo content is on the site and how much of each kind.', '/admin/demo', 'GET' ),
			'wb-gamification/seed-demo'            => $one( __( 'Load the demo', 'wb-gamification' ), 'Adds sample members with points, badges, levels, kudos and challenges spread over the last months. No email is sent and no real member is notified. Loading twice adds nothing.', '/admin/demo', 'POST', AdminController::seed_args() ),
			'wb-gamification/remove-demo'          => $one( __( 'Remove the demo', 'wb-gamification' ), 'Deletes every member, badge, kudos and challenge the demo made, and the points it gave. The owner\'s own content and settings stay.', '/admin/demo', 'DELETE' ),
			'wb-gamification/launch'               => $one(
				__( 'Open or close gamification', 'wb-gamification' ),
				'Open gamification to members and visitors, or close it again. With reset, all points and achievements earned so far are cleared first.',
				'/tools/launch',
				'POST',
				array(
					'live'  => array(
						'type'        => 'boolean',
						'description' => 'true opens it, false closes it.',
						'required'    => true,
					),
					'reset' => array(
						'type'        => 'boolean',
						'description' => 'Clear every member\'s points and achievements before opening.',
					),
				)
			),
			'wb-gamification/export-settings'      => $one( __( 'Export settings', 'wb-gamification' ), 'The current settings as a document import-settings can apply on another site. Keys and other secrets are left out.', '/tools/export-settings', 'GET' ),
			'wb-gamification/import-settings'      => $one(
				__( 'Import settings', 'wb-gamification' ),
				'Replace the settings with those of a document from export-settings.',
				'/tools/import-settings',
				'POST',
				array(
					'document' => array(
						'type'        => 'object',
						'description' => 'A document from export-settings.',
						'required'    => true,
					),
				)
			),
		);

		foreach ( $abilities as $id => $ability ) {
			$name = substr( $id, strlen( 'wb-gamification/' ) );

			$abilities[ $id ]['annotations'] = array_combine( array( 'readonly', 'destructive', 'idempotent', 'open_world' ), self::ANNOTATIONS[ $name ] );
			$abilities[ $id ]['output']      = $outputs[ $name ];
		}

		foreach ( OwnerAbilities::all() as $name => $row ) {
			$abilities[ "wb-gamification/$name" ] = array(
				'annotations' => array_combine( array( 'readonly', 'destructive', 'idempotent', 'open_world' ), $row['notes'] ),
				'output'      => $row['output'],
			) + $one( $row['label'], $row['description'], $row['path'], $row['method'], $row['parameters'], array_intersect_key( $row, array_flip( array( 'ask', 'route_confirm' ) ) ) );
		}
		foreach ( $abilities as $id => $ability ) {
			$abilities[ $id ] = self::as_list( substr( $id, strlen( 'wb-gamification/' ) ), $ability );
		}
		return $abilities;
	}
}
