<?php
/**
 * WB Gamification Registry
 *
 * Central registry for all actions, badge triggers, and challenge types.
 * Auto-discovers everything registered via the extension API.
 *
 * @package WB_Gamification
 */

namespace WBGam\Engine;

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
 * Central registry for all gamification actions, badge triggers, and challenge types.
 *
 * @package WB_Gamification
 */
final class Registry {

	/**
	 * Largest amount an owner can set for one action (Settings > Earning and the REST overrides route).
	 */
	public const POINTS_MAX = 9999;

	/**
	 * Registered gamification actions keyed by action ID.
	 *
	 * @var array<string, array>
	 */
	private static array $actions = array();

	/**
	 * Registered badge triggers keyed by trigger ID.
	 *
	 * @var array<string, array>
	 */
	private static array $badge_triggers = array();

	/**
	 * Registered challenge types keyed by type ID.
	 *
	 * @var array<string, array>
	 */
	private static array $challenge_types = array();

	/**
	 * Content-removal bindings: mode ('reverse'|'restore') => hook => action id => object-id callback.
	 *
	 * One listener per hook serves every action bound to it, so a deleted comment costs one ledger
	 * read however many comment actions are registered.
	 *
	 * @var array<string, array<string, array<string, callable>>>
	 */
	private static array $object_hooks = array();

	/**
	 * Whether the registry has already been initialised.
	 *
	 * @var bool
	 */
	private static bool $initialized = false;

	/**
	 * Initialize the registry - fires 'wb_gam_register' action
	 * so all extensions can register their actions.
	 */
	public static function init(): void {
		if ( self::$initialized ) {
			return;
		}
		self::$initialized = true;

		/**
		 * Hook for extensions to register their actions, badge triggers,
		 * and challenge types.
		 *
		 * @since 0.1.0
		 */
		do_action( 'wb_gam_register' );
	}

	/**
	 * Register a gamification action.
	 *
	 * @param array $args {
	 *   Action definition array.
	 *
	 *   @type string   $id             Unique action ID.
	 *   @type string   $label          Human-readable label (shown in admin).
	 *   @type string   $description    Optional description.
	 *   @type string   $hook           WordPress action hook to listen to.
	 *   @type callable $user_callback  Returns the user_id from hook arguments.
	 *   @type callable $once_per_object Optional. Returns the object id from hook arguments; a member earns once per object.
	 *   @type array    $reverse_on     Optional. Hook => callable returning the removed object id (or ids) from that
	 *                                  hook's arguments. Takes the award back for that object ({@see PointsEngine::reverse_object_awards()}).
	 *                                  Needs `once_per_object`, and `async => false` so the award exists before a delete can arrive.
	 *   @type array    $restore_on     Optional. Hook => callable returning the returned object id (or ids), 0 to skip.
	 *                                  Gives a taken-back award back ({@see PointsEngine::restore_object_awards()}).
	 *   @type string   $permanent      Why the award is never taken back (a milestone such as a course completed, a
	 *                                  win, a sign-up). Every trigger declares its exit: `reverse_on` or `permanent`.
	 *   @type callable $owner_callback Optional. Returns whose content the hook is about, from the hook arguments. The
	 *                                  award is skipped (`own_content`) when that is the member being paid.
	 *   @type callable $object_date    Optional. Object id => when the content was created (UTC 'Y-m-d H:i:s'). Content
	 *                                  from before the 1.6.8 update is treated as paid ({@see PointsEngine::is_legacy_object()}).
	 *   @type bool     $penalty        Optional. The action takes points away instead of giving them. The amount is the
	 *                                  action's points setting (a positive number), it never takes the balance below
	 *                                  zero, and it is not an earn: no badge, level-up announcement or multiplier.
	 *   @type int      $default_points Default points awarded. Admin can override.
	 *   @type string   $category       Optional category (buddypress, commerce, etc.).
	 *   @type string   $icon           Dashicon name or URL.
	 *   @type bool     $repeatable     Whether the action can be performed multiple times.
	 *   @type int      $cooldown       Seconds between earnings (0 = unlimited).
	 *   @type int      $daily_cap      Max times per day (0 = unlimited).
	 *   @type int      $weekly_cap     Max times per week (0 = unlimited).
	 * }
	 */
	public static function register_action( array $args ): void {
		$defaults = array(
			'description' => '',
			'category'    => 'general',
			'icon'        => 'icon-star',
			'repeatable'  => true,
			'cooldown'    => 0,
			'daily_cap'   => 0,
			'weekly_cap'  => 0,
			// null = derive from repeatable: true → async, false → sync.
			'async'       => null,
			// Empty string = primary point type (resolved at process() time).
			'point_type'  => '',
		);

		$action = wp_parse_args( $args, $defaults );

		// Validate point_type slug shape (we don't hit the DB here - resolution
		// happens at award-time in PointTypeService::resolve(), which falls back
		// to the primary type if the slug isn't registered).
		if ( '' !== $action['point_type'] ) {
			$action['point_type'] = (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $action['point_type'] ) );
		}

		if ( empty( $action['id'] ) || empty( $action['hook'] ) || ! is_callable( $action['user_callback'] ) ) {
			_doing_it_wrong( __METHOD__, 'WB Gamification: action must have id, hook, and user_callback.', '0.1.0' );
			return;
		}

		if ( isset( self::$actions[ $action['id'] ] ) ) {
			_doing_it_wrong(
				__METHOD__,
				sprintf(
					/* translators: 1: action ID, 2: plugin name */
					'Gamification action ID "%1$s" is already registered by "%2$s". Use a unique vendor-prefixed ID (e.g. "myplugin/action_name").',
					esc_html( $action['id'] ),
					esc_html( self::$actions[ $action['id'] ]['plugin'] ?? 'unknown' )
				),
				'1.0.0'
			);
			return;
		}

		self::$actions[ $action['id'] ] = $action;

		// Auto-hook to WordPress - routes through Engine::process() (Phase 0+).
		// $accepted_args=10 ensures hooks that pass multiple args (e.g. wp_login
		// passes $user_login + $user) forward all of them to user_callback.
		add_action(
			$action['hook'],
			static function ( ...$params ) use ( $action ) {
				self::guarded( (string) $action['id'], (string) $action['hook'], static fn() => self::fire( $action, $params ) );
			},
			10,
			10
		);

		foreach ( array(
			'reverse_on' => 'reverse',
			'restore_on' => 'restore',
		) as $key => $mode ) {
			foreach ( (array) ( $action[ $key ] ?? array() ) as $hook => $object_callback ) {
				if ( ! is_callable( $object_callback ) ) {
					continue;
				}
				if ( ! isset( self::$object_hooks[ $mode ][ $hook ] ) ) {
					add_action(
						$hook,
						static function ( ...$params ) use ( $mode, $hook ) {
							self::guarded( $mode, (string) $hook, static fn() => self::fire_object_hook( $mode, (string) $hook, $params ) );
						},
						10,
						10
					);
				}
				self::$object_hooks[ $mode ][ $hook ][ $action['id'] ] = $object_callback;
			}
		}
	}

	/**
	 * `reverse_on` / `restore_on` for a trigger whose object is a WordPress comment.
	 *
	 * A trashed, spammed, deleted or unapproved comment takes its award back. One that comes back
	 * approved gives it back, unless its award hook already paid again on the way back in.
	 * Shared by every comment-based manifest (WordPress, WooCommerce reviews, MediaVerse comments).
	 *
	 * @since 1.6.8
	 *
	 * @param string $comment_type Only comments of this type (e.g. MediaVerse's 'mvs_comment'); '' for any.
	 * @return array{object_date: callable, reverse_on: array<string, callable>, restore_on: array<string, callable>}
	 */
	public static function comment_object_hooks( string $comment_type = '' ): array {
		$ours = static fn( $comment ): bool => $comment instanceof \WP_Comment && ( '' === $comment_type || $comment_type === $comment->comment_type );
		// Most of these hooks pass the comment's id, the status hooks pass the comment.
		$id_of    = static fn( $comment ): int => (int) ( $comment instanceof \WP_Comment ? $comment->comment_ID : $comment );
		$removed  = static fn( $comment ): int => $ours( get_comment( $id_of( $comment ) ) ) ? $id_of( $comment ) : 0;
		$returned = static function ( $comment ) use ( $ours, $id_of ): int {
			$comment_id = $id_of( $comment );
			$comment    = get_comment( $comment_id );
			return $ours( $comment ) && '1' === (string) $comment->comment_approved ? $comment_id : 0;
		};
		return array(
			'object_date' => static fn( $comment_id ): string => (string) get_comment( (int) $comment_id )?->comment_date_gmt,
			'reverse_on'  => array(
				'trashed_comment'                => $removed,
				'spammed_comment'                => $removed,
				'delete_comment'                 => $removed,
				'comment_approved_to_unapproved' => $removed,
			),
			'restore_on'  => array(
				'untrashed_comment'              => $returned,
				'unspammed_comment'              => $returned,
				'comment_unapproved_to_approved' => $returned,
			),
		);
	}

	/**
	 * `object_date` for a trigger whose object is a WordPress post: when it was published.
	 *
	 * @since 1.6.8
	 *
	 * @return callable Post id => post_date_gmt ('0000-00-00 00:00:00' for an unpublished draft).
	 */
	public static function post_object_date(): callable {
		return static fn( $post_id ): string => (string) get_post_field( 'post_date_gmt', (int) $post_id );
	}

	/**
	 * `object_date` + `reverse_on` for a trigger whose object is a WordPress post of one type: trash
	 * or delete takes the award back; publishing again pays again through the trigger's own hook.
	 *
	 * @since 1.6.8
	 *
	 * @param string $post_type Post type the trigger pays for.
	 * @return array{object_date: callable, reverse_on: array<string, callable>}
	 */
	public static function post_object_hooks( string $post_type ): array {
		$removed = static fn( $post_id ): int => get_post_type( (int) $post_id ) === $post_type ? (int) $post_id : 0;
		return array(
			'object_date' => self::post_object_date(),
			'reverse_on'  => array(
				'wp_trash_post'      => $removed,
				'before_delete_post' => $removed,
			),
		);
	}

	/**
	 * One object id for an award that is about a pair, not a row: a member in a group, a follow, a
	 * reaction by one member on one item.
	 *
	 * A reversal takes back every award for its action and object id, so the id must be unique to
	 * the award: key a course, group or space seat with the member, never by the shared id alone.
	 * Build the same key on the way in (`once_per_object`) and out (`reverse_on`).
	 *
	 * 60 bits of md5 (object_id is BIGINT UNSIGNED), so keys stay distinct at any realistic site
	 * size; a collision would let one member's removal take back another member's award.
	 *
	 * @since 1.6.8
	 *
	 * @param int|string ...$parts The pair, e.g. ( $user_id, $group_id ) or ( $reactor, 'post', $item ).
	 * @return int Positive key.
	 */
	public static function object_key( ...$parts ): int {
		return max( 1, (int) hexdec( substr( md5( implode( ':', array_map( 'strval', $parts ) ) ), 0, 15 ) ) );
	}

	/**
	 * Run a listener inside another plugin's request without letting it fail that request.
	 *
	 * A trigger runs inside the partner's do_action. If its callback throws - a partner changed an
	 * argument type - log it and move on: failing to award or reverse points must never fail the
	 * partner's save or delete.
	 *
	 * @param string   $what Action id, or 'reverse' / 'restore'.
	 * @param string   $hook Hook that fired.
	 * @param callable $run  The work.
	 * @return void
	 */
	private static function guarded( string $what, string $hook, callable $run ): void {
		try {
			$run();
		} catch ( \Throwable $e ) {
			Log::error(
				'Gamification trigger failed; points unchanged.',
				array(
					'action_id' => $what,
					'hook'      => $hook,
					'error'     => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Content was removed or returned: reverse or restore every bound action's award for it.
	 *
	 * @param string $mode   'reverse' or 'restore'.
	 * @param string $hook   Hook that fired.
	 * @param array  $params Its arguments.
	 * @return void
	 */
	private static function fire_object_hook( string $mode, string $hook, array $params ): void {
		$targets = array();
		foreach ( self::$object_hooks[ $mode ][ $hook ] ?? array() as $action_id => $object_callback ) {
			$ids = array_filter( array_map( 'intval', (array) call_user_func_array( $object_callback, $params ) ) );
			if ( $ids ) {
				$targets[ $action_id ] = $ids;
			}
		}
		if ( ! $targets ) {
			return;
		}
		if ( 'reverse' === $mode ) {
			PointsEngine::reverse_object_awards( $targets );
		} else {
			PointsEngine::restore_object_awards( $targets );
		}
	}

	/**
	 * Run one registered trigger for a fired hook: resolve the member, build the event, award.
	 *
	 * @param array $action Registered action.
	 * @param array $params Arguments the hook was fired with.
	 * @return void
	 */
	private static function fire( array $action, array $params ): void {
		$user_id = (int) call_user_func_array( $action['user_callback'], $params );
		if ( $user_id <= 0 ) {
			/** This filter is documented in src/Engine/PointsEngine.php - see wb_gam_award_skipped. */
			do_action(
				'wb_gam_award_skipped',
				$user_id,
				(string) $action['id'],
				'not_eligible',
				array()
			);
			return;
		}

		// Acting on your own content earns nothing: owner_callback names whose content the hook is
		// about, and a member is never paid for their own.
		if ( isset( $action['owner_callback'] ) && is_callable( $action['owner_callback'] ) && (int) call_user_func_array( $action['owner_callback'], $params ) === $user_id ) {
			/** This filter is documented in src/Engine/PointsEngine.php - see wb_gam_award_skipped. */
			do_action( 'wb_gam_award_skipped', $user_id, (string) $action['id'], 'own_content', array() );
			return;
		}

		// Optionally extract metadata from hook args via metadata_callback.
		$metadata = isset( $action['metadata_callback'] ) && is_callable( $action['metadata_callback'] )
			? (array) call_user_func_array( $action['metadata_callback'], $params )
			: array();

		// Dynamic point scaling - when the manifest declares a
		// points_callback, invoke it with the hook args so the action
		// can scale points by rank, streak length, order total, etc.
		// Result is stashed in metadata['_dynamic_points'] and picked
		// up by Engine::process() in place of default_points. The
		// metadata field travels through Action Scheduler intact, so
		// the value computed here is still authoritative when the
		// async job runs later. Returning 0 or a negative value falls
		// back to default_points (Engine::process drops awards at 0
		// regardless).
		if ( isset( $action['points_callback'] ) && is_callable( $action['points_callback'] ) ) {
			$dynamic = (int) call_user_func_array( $action['points_callback'], $params );
			if ( $dynamic > 0 ) {
				$metadata['_dynamic_points'] = $dynamic;
			}
		}

		// Resolve the currency this action awards via the canonical
		// helper so both ledger-write AND rate-limit checks see the
		// same value. PointsEngine::insert_point_row() and
		// Engine::persist_event() read metadata['point_type'] when set.
		if ( ! isset( $metadata['point_type'] ) ) {
			$resolved = self::resolve_action_point_type( $action );
			if ( '' !== $resolved ) {
				$metadata['point_type'] = $resolved;
			}
		}

		$event = new Event(
			array(
				'action_id' => $action['id'],
				'user_id'   => $user_id,
				'object_id' => isset( $action['once_per_object'] ) ? (int) call_user_func_array( $action['once_per_object'], $params ) : 0,
				'metadata'  => $metadata,
			)
		);

		// Repeatable actions run async by default - high-volume and must not
		// block the request path. Non-repeatable once-only actions run sync
		// so callers get immediate confirmation. $action['async'] overrides.
		if ( $action['async'] ?? $action['repeatable'] ) {
			Engine::process_async( $event );
		} else {
			Engine::process( $event );
		}
	}

	/**
	 * Register a badge trigger.
	 *
	 * @param array $args Badge trigger definition (id, hook, condition).
	 */
	public static function register_badge_trigger( array $args ): void {
		if ( empty( $args['id'] ) || empty( $args['hook'] ) || ! is_callable( $args['condition'] ) ) {
			_doing_it_wrong( __METHOD__, 'WB Gamification: badge trigger must have id, hook, and condition.', '0.1.0' );
			return;
		}

		self::$badge_triggers[ $args['id'] ] = $args;

		add_action(
			$args['hook'],
			static function () use ( $args ) {
				$params = func_get_args();

				// Prefer user_callback (works in cron/CLI); fall back to get_current_user_id().
				$user_id = isset( $args['user_callback'] ) && is_callable( $args['user_callback'] )
					? (int) call_user_func_array( $args['user_callback'], $params )
					: get_current_user_id();

				if ( $user_id > 0 && call_user_func_array( $args['condition'], array_merge( $params, array( $user_id ) ) ) ) {
					BadgeEngine::award_badge( $user_id, $args['id'] );
				}
			}
		);
	}

	/**
	 * Register a challenge type.
	 *
	 * @param array $args Challenge type definition (id, action_id, countable).
	 */
	public static function register_challenge_type( array $args ): void {
		if ( empty( $args['id'] ) || empty( $args['action_id'] ) ) {
			_doing_it_wrong( __METHOD__, 'WB Gamification: challenge type must have id and action_id.', '0.1.0' );
			return;
		}

		self::$challenge_types[ $args['id'] ] = wp_parse_args( $args, array( 'countable' => true ) );
	}

	/**
	 * Human, translatable label for an action category slug.
	 *
	 * Categories are slugs chosen by each manifest ('member-blog', 'careers'). Members see
	 * them as group headings, so a raw slug read as leaked code ("MEMBER-BLOG"). Known family
	 * categories get a translatable label; anything else reads as words ("my-plugin" becomes
	 * "My Plugin") and can be relabelled with the filter.
	 *
	 * @since 1.6.5
	 *
	 * @param string $slug Category slug.
	 * @return string
	 */
	public static function category_label( string $slug ): string {
		$labels = array(
			'general'     => __( 'General', 'wb-gamification' ),
			'wordpress'   => __( 'WordPress', 'wb-gamification' ),
			'social'      => __( 'Social', 'wb-gamification' ),
			'forums'      => __( 'Forums', 'wb-gamification' ),
			'community'   => __( 'Community', 'wb-gamification' ),
			'content'     => __( 'Content', 'wb-gamification' ),
			'engagement'  => __( 'Engagement', 'wb-gamification' ),
			'media'       => __( 'Media', 'wb-gamification' ),
			'learning'    => __( 'Learning', 'wb-gamification' ),
			'listings'    => __( 'Listings', 'wb-gamification' ),
			'careers'     => __( 'Careers', 'wb-gamification' ),
			'commerce'    => __( 'Commerce', 'wb-gamification' ),
			'events'      => __( 'Events', 'wb-gamification' ),
			'competition' => __( 'Competition', 'wb-gamification' ),
			'member-blog' => __( 'Member Blog', 'wb-gamification' ),
			'buddypress'  => __( 'BuddyPress', 'wb-gamification' ),
		);

		$label = $labels[ $slug ] ?? ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );

		/**
		 * Filter the label shown for an action category (How to Earn group headings, REST).
		 *
		 * @since 1.6.5
		 * @param string $label Label.
		 * @param string $slug  Category slug from the manifest.
		 */
		return (string) apply_filters( 'wb_gam_category_label', $label, $slug );
	}

	/**
	 * The refusal for an action no plugin on this site registers, or null.
	 *
	 * @since 1.7.3
	 *
	 * @param string $action_id Action ID.
	 * @return \WP_Error|null
	 */
	public static function unknown_action_error( string $action_id ): ?\WP_Error {
		return isset( self::get_actions()[ $action_id ] ) ? null : new \WP_Error(
			'wb_gam_unknown_action',
			/* translators: %s: action ID that was sent. */
			sprintf( __( 'No plugin on this site has the action "%s". The action list shows the ones you can use.', 'wb-gamification' ), $action_id ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Get all registered actions.
	 *
	 * @return array<string, array>
	 */
	public static function get_actions(): array {
		$overrides = self::get_overrides();
		$out       = array();
		foreach ( self::$actions as $id => $action ) {
			$action     = self::resolve_text( $action );
			$out[ $id ] = empty( $overrides ) ? $action : self::apply_overrides( $action, $overrides );
		}
		return $out;
	}

	/**
	 * The actions a member can earn points with now, each listed once: switched on, worth points, no penalties.
	 *
	 * Some actions are registered twice so one thing is rewarded once whichever way it happens (an Eventonomy
	 * ticket order paid at once, or later through a card gateway in Pro); members see the action, not the plumbing.
	 *
	 * @since 1.7.4
	 *
	 * @return array<string, array>
	 */
	public static function ways_to_earn(): array {
		$ways = array();
		$seen = array();
		foreach ( self::get_actions() as $id => $action ) {
			if ( ! empty( $action['penalty'] ) || ! Engine::is_action_enabled( (string) $id ) || self::action_points( (string) $id ) <= 0 ) {
				continue;
			}
			$same = ( $action['category'] ?? 'general' ) . '|' . ( $action['label'] ?? $id );
			if ( ! isset( $seen[ $same ] ) ) {
				$seen[ $same ] = true;
				$ways[ $id ]   = $action;
			}
		}
		return $ways;
	}

	/**
	 * Turn a manifest's lazy `label` / `description` / `done_label` into text.
	 *
	 * Manifests load before `init`, when a translation call would load the plugin's text domain too
	 * early (a notice since WP 6.7, and the wrong locale for a user-locale switch). So a manifest gives
	 * `static fn(): string => __( 'Create a post', 'wb-gamification' )` and the words are resolved
	 * here, on read. A plain string, from another plugin's registration, passes through unchanged.
	 *
	 * @since 1.6.5
	 *
	 * @param array $action Registered action.
	 * @return array Action with `label` and `description` as strings.
	 */
	private static function resolve_text( array $action ): array {
		foreach ( array( 'label', 'description', 'done_label' ) as $key ) {
			if ( isset( $action[ $key ] ) && $action[ $key ] instanceof \Closure ) {
				$action[ $key ] = (string) $action[ $key ]();
			}
		}
		return $action;
	}

	/**
	 * Read the per-action override option.
	 *
	 * Site admins can edit `cooldown`, `daily_cap`, and `weekly_cap` per
	 * action without forking the manifest. The override row is stored in
	 * the `wb_gam_action_overrides` option, keyed by action_id.
	 *
	 * Empty / missing override values fall through to manifest defaults.
	 *
	 * @return array<string, array{cooldown?:int, daily_cap?:int, weekly_cap?:int}>
	 */
	private static function get_overrides(): array {
		$opt = get_option( 'wb_gam_action_overrides', array() );
		return is_array( $opt ) ? $opt : array();
	}

	/**
	 * Layer admin overrides onto a manifest action definition.
	 *
	 * Override keys: cooldown (seconds), daily_cap (count), weekly_cap (count).
	 * A value of 0 means "no limit"; only positive overrides are applied so
	 * an empty override row doesn't silently disable a manifest cap.
	 *
	 * @param array $action    Manifest action.
	 * @param array $overrides Full overrides option (see `get_overrides()`).
	 * @return array Action with admin overrides applied.
	 */
	private static function apply_overrides( array $action, array $overrides ): array {
		$id = $action['id'] ?? '';
		if ( '' === $id || empty( $overrides[ $id ] ) || ! is_array( $overrides[ $id ] ) ) {
			return $action;
		}
		foreach ( array( 'cooldown', 'daily_cap', 'weekly_cap' ) as $key ) {
			if ( isset( $overrides[ $id ][ $key ] ) ) {
				$val = (int) $overrides[ $id ][ $key ];
				if ( $val >= 0 ) {
					$action[ $key ] = $val;
				}
			}
		}
		return $action;
	}

	/**
	 * Get all registered badge triggers.
	 *
	 * @return array<string, array>
	 */
	public static function get_badge_triggers(): array {
		return self::$badge_triggers;
	}

	/**
	 * Get all registered challenge types.
	 *
	 * @return array<string, array>
	 */
	public static function get_challenge_types(): array {
		return self::$challenge_types;
	}

	/**
	 * Suggest registered action IDs similar to an unknown one.
	 *
	 * Used by the Engine to turn silent "action not in registry" misses into
	 * actionable "did you mean…" hints - the #1 footgun is a typo'd action_id
	 * that resolves to `$action === null`, drops `$points` to 0, and returns
	 * false from `Engine::process()` without surfacing anything to the caller
	 * or the debug log. Worked example: `wc_product_review` (singular) ->
	 * suggests `wc_product_reviewed` (manifest's canonical past-tense form).
	 *
	 * Matching strategy (combined for breadth):
	 *   1. Substring match - catches singular/plural and missing tense
	 *      affixes (`wc_product_review` ⊂ `wc_product_reviewed`).
	 *   2. Levenshtein distance ≤ 3 - catches transpositions and single-char
	 *      typos.
	 *
	 * Results are deduplicated and ranked by score, capped at $limit. When
	 * nothing fits the bar, an empty array is returned - "no suggestions"
	 * is more honest than namespace-prefix noise that doesn't help the
	 * caller. The owning plugin may simply be inactive, in which case the
	 * canonical action isn't registered to be suggested.
	 *
	 * @since 1.5.0
	 *
	 * @param string $action_id The unknown / typo'd action_id.
	 * @param int    $limit     Max suggestions to return.
	 * @return string[] Suggested action IDs, best-match first.
	 */
	public static function suggest_similar( string $action_id, int $limit = 3 ): array {
		if ( '' === $action_id || $limit <= 0 ) {
			return array();
		}

		$candidates = array_keys( self::$actions );
		if ( empty( $candidates ) ) {
			return array();
		}

		$lower  = strtolower( $action_id );
		$scored = array();

		foreach ( $candidates as $candidate ) {
			$cand_lower = strtolower( $candidate );

			// Substring either direction - strongest signal.
			if ( false !== strpos( $cand_lower, $lower ) || false !== strpos( $lower, $cand_lower ) ) {
				$scored[ $candidate ] = -1;
				continue;
			}

			$distance = levenshtein( $lower, $cand_lower );
			if ( $distance <= 3 ) {
				$scored[ $candidate ] = $distance;
			}
		}

		if ( empty( $scored ) ) {
			return array();
		}

		asort( $scored );

		return array_slice( array_keys( $scored ), 0, $limit );
	}

	/**
	 * The points an action awards: the owner's setting, else the action's default.
	 *
	 * @since 1.6.5
	 *
	 * @param string $id Action ID.
	 * @return int 0 for an unregistered action.
	 */
	public static function action_points( string $id ): int {
		$action = self::get_action( $id );
		return null === $action ? 0 : (int) get_option( 'wb_gam_points_' . $id, $action['default_points'] ?? 0 );
	}

	/**
	 * The action an action also counts as (its `counts_as`), or '' for none.
	 *
	 * Answers "which other action's badges and challenges does this event feed", e.g. a
	 * comment approved from moderation counts as a comment. Pair: actions_counting_as().
	 *
	 * @param string $id Action id.
	 * @return string
	 */
	public static function counts_as( string $id ): string {
		return (string) ( self::get_action( $id )['counts_as'] ?? '' );
	}

	/**
	 * The action itself plus every action that declares `counts_as` it.
	 *
	 * Answers "which ledger action ids count toward this action", for action counts.
	 * Pair: counts_as().
	 *
	 * @param string $id Action id.
	 * @return string[]
	 */
	public static function actions_counting_as( string $id ): array {
		$ids = array( $id );
		foreach ( self::get_actions() as $other_id => $other ) {
			if ( $id === ( $other['counts_as'] ?? '' ) ) {
				$ids[] = (string) $other_id;
			}
		}
		return $ids;
	}

	/**
	 * Get a single registered action by ID.
	 *
	 * @param string $id Action ID to look up.
	 * @return array|null Action definition or null if not registered.
	 */
	public static function get_action( string $id ): ?array {
		if ( ! isset( self::$actions[ $id ] ) ) {
			return null;
		}
		$overrides = self::get_overrides();
		$action    = self::resolve_text( self::$actions[ $id ] );
		return empty( $overrides ) ? $action : self::apply_overrides( $action, $overrides );
	}

	/**
	 * An action's own daily and weekly limits, as its plugin declared them (before any owner
	 * override). Setup's pace choice scales these; 0 means no limit.
	 *
	 * @since 1.7.0
	 *
	 * @param string $id Action ID.
	 * @return array{daily_cap:int, weekly_cap:int}
	 */
	public static function manifest_limits( string $id ): array {
		$action = self::$actions[ $id ] ?? array();
		return array(
			'daily_cap'  => max( 0, (int) ( $action['daily_cap'] ?? 0 ) ),
			'weekly_cap' => max( 0, (int) ( $action['weekly_cap'] ?? 0 ) ),
		);
	}

	/**
	 * Whether members may submit this action for review (Submit Achievement).
	 *
	 * The owner's tick wins both ways: when `wb_gam_action_overrides[ $id ]['submittable']` is set,
	 * that is the answer. Only when the owner has not chosen does the manifest's
	 * `'submittable' => true` open it. Everything else is closed: nothing is submittable until the
	 * owner opens it.
	 *
	 * @since 1.6.8
	 *
	 * @param string $id Action ID.
	 * @return bool False for an unregistered action.
	 */
	public static function is_submittable( string $id ): bool {
		if ( ! isset( self::$actions[ $id ] ) ) {
			return false;
		}
		$overrides = self::get_overrides();
		if ( isset( $overrides[ $id ]['submittable'] ) ) {
			return (bool) $overrides[ $id ]['submittable'];
		}
		return true === ( self::$actions[ $id ]['submittable'] ?? false );
	}

	/**
	 * Resolve an action_id to a human-readable label.
	 *
	 * Used by surfaces that display history rows (points-history block,
	 * the [wb_gam_points_history] shortcode, the REST history response,
	 * admin diagnostics) so members see "Write a meaningful comment"
	 * instead of "mvs_give_comment".
	 *
	 * Resolution order:
	 *   1. Manifest `label` field, if the action is currently registered.
	 *   2. Built-in label for engine-emitted action_ids (manual award and
	 *      adjustments, redemption and refunds, kudos, login bonus, streak
	 *      milestone, challenges, level, badge, points expiry) that have no
	 *      manifest entry because they're fired directly by the engine.
	 *   3. The `wb_gam_action_label` filter, run on every id with the label so
	 *      far: integrations name ids they award without registering (e.g.
	 *      Jetonomy's mirrored reputation), and a site can rename any reason.
	 *   4. Title-cased action_id (e.g. "Mvs Give Comment") as a final
	 *      fallback so a deactivated plugin doesn't leave history rows
	 *      with an unrecognisable identifier.
	 *
	 * @since 1.0.1
	 *
	 * @param string $action_id Action identifier (may be from a deactivated plugin).
	 * @param bool   $done      True where the row is something that happened (history, toasts): "Published a
	 *                          blog post", not the earning guide's "Publish a blog post".
	 * @return string Display label. Always returns a non-empty string when
	 *                $action_id is non-empty.
	 */
	public static function label_for( string $action_id, bool $done = false ): string {
		if ( '' === $action_id ) {
			return '';
		}

		$action = self::get_action( $action_id );
		$label  = $done ? (string) ( $action['done_label'] ?? self::done_labels()[ $action_id ] ?? '' ) : '';
		if ( '' === $label && is_array( $action ) && ! empty( $action['label'] ) ) {
			$label = (string) $action['label'];
		}

		if ( '' === $label ) {
			$built_in = array(
				'manual'                                 => __( 'Manual award', 'wb-gamification' ),
				'manual_award'                           => __( 'Manual award', 'wb-gamification' ),
				'manual_admin'                           => __( 'Manual award', 'wb-gamification' ),
				'manual_debit'                           => __( 'Manual adjustment', 'wb-gamification' ),
				'manual_admin_deduct'                    => __( 'Manual adjustment', 'wb-gamification' ),
				'debit'                                  => __( 'Debit', 'wb-gamification' ),
				'redemption'                             => __( 'Redemption', 'wb-gamification' ),
				'give_kudos'                             => __( 'Gave kudos', 'wb-gamification' ),
				'receive_kudos'                          => __( 'Received kudos', 'wb-gamification' ),
				// Awarded by the engine itself, never registered as actions. Without a translated
				// label here they fell through to the title-cased id ("Login Bonus") in every language.
				'login_bonus'                            => __( 'Daily login bonus', 'wb-gamification' ),
				'streak_milestone'                       => __( 'Streak milestone', 'wb-gamification' ),
				'challenge_completed'                    => __( 'Completed a challenge', 'wb-gamification' ),
				'community_challenge_completed'          => __( 'Community challenge completed', 'wb-gamification' ),
				'level_up'                               => __( 'Reached a new level', 'wb-gamification' ),
				'badge_earned'                           => __( 'Earned a badge', 'wb-gamification' ),
				'points_redeemed'                        => __( 'Redeemed a reward', 'wb-gamification' ),
				'redemption_refund'                      => __( 'Reward refunded', 'wb-gamification' ),
				'kudos_revoked'                          => __( 'Kudos withdrawn', 'wb-gamification' ),
				'kudos_sent_for'                         => __( 'Kudos sent by an admin in this member\'s name', 'wb-gamification' ),
				'manual_bulk_award'                      => __( 'Manual award', 'wb-gamification' ),
				'manual_admin_reset'                     => __( 'Points reset by an admin', 'wb-gamification' ),
				'streak_adjusted'                        => __( 'Streak changed by an admin', 'wb-gamification' ),
				'streak_reset'                           => __( 'Streak reset by an admin', 'wb-gamification' ),
				'points_decay'                           => __( 'Points expired', 'wb-gamification' ),
				'wc_order_refunded'                      => __( 'Order refunded', 'wb-gamification' ),
				'wc_order_completed_removed'             => __( 'Order refunded', 'wb-gamification' ),
				// Taken back, but no content went away: "(content removed)" below would be untrue.
				'evnm_rsvp_going_removed'                => __( 'Registration cancelled', 'wb-gamification' ),
				'evnm_event_attended_removed'            => __( 'Event check-in undone', 'wb-gamification' ),
				'evnm_follow_removed'                    => __( 'Unfollowed an event or organizer', 'wb-gamification' ),
				'evnm_ticket_purchased_removed'          => __( 'Order cancelled or refunded', 'wb-gamification' ),
				'evnm_ticket_purchased_gateway_removed'  => __( 'Order cancelled or refunded', 'wb-gamification' ),
				'wpss_order_completed_removed'           => __( 'Order cancelled or refunded', 'wb-gamification' ),
				'wc_first_purchase_removed'              => __( 'Order refunded', 'wb-gamification' ),
				'wc_wishlist_add_removed'                => __( 'Wishlist item removed', 'wb-gamification' ),
				'bn_reaction_received_removed'           => __( 'Reaction removed', 'wb-gamification' ),
				'bp_reactions_received_removed'          => __( 'Reaction removed', 'wb-gamification' ),
				'mvs_receive_like_removed'               => __( 'Reaction removed', 'wb-gamification' ),
				'jetonomy_pro_reaction_added_removed'    => __( 'Reaction removed', 'wb-gamification' ),
				'bn_poll_voted_removed'                  => __( 'Poll vote removed', 'wb-gamification' ),
				'jetonomy_pro_poll_voted_removed'        => __( 'Poll vote removed', 'wb-gamification' ),
				'bn_post_bookmarked_removed'             => __( 'Bookmark removed', 'wb-gamification' ),
				'mvs_receive_favorite_removed'           => __( 'Favorite removed', 'wb-gamification' ),
				'bn_followed_removed'                    => __( 'Lost a follower', 'wb-gamification' ),
				'mvs_receive_follow_removed'             => __( 'Lost a follower', 'wb-gamification' ),
				'mvs_give_follow_removed'                => __( 'Unfollowed a member', 'wb-gamification' ),
				'bn_connected_removed'                   => __( 'Connection removed', 'wb-gamification' ),
				'bp_friends_accepted_removed'            => __( 'Friendship removed', 'wb-gamification' ),
				'bn_space_joined_removed'                => __( 'No longer a member of a space', 'wb-gamification' ),
				'jetonomy_space_joined_removed'          => __( 'No longer a member of a space', 'wb-gamification' ),
				'jetonomy_join_request_approved_removed' => __( 'No longer a member of a space', 'wb-gamification' ),
				'bp_groups_join_removed'                 => __( 'No longer a member of a group', 'wb-gamification' ),
				'jetonomy_membership_activated_removed'  => __( 'Membership ended', 'wb-gamification' ),
				'learnomy_student_enrolled_removed'      => __( 'Enrollment ended', 'wb-gamification' ),
				'ld_course_enrolled_removed'             => __( 'Enrollment ended', 'wb-gamification' ),
				'tutor_course_enrolled_removed'          => __( 'Enrollment ended', 'wb-gamification' ),
				'learnomy_pro_cohort_joined_removed'     => __( 'No longer a member of a cohort', 'wb-gamification' ),
				'learnomy_certificate_issued_removed'    => __( 'Certificate withdrawn', 'wb-gamification' ),
				'wcb_application_submitted_removed'      => __( 'Application withdrawn or deleted', 'wb-gamification' ),
				'wcb_candidate_hired_removed'            => __( 'Hire undone', 'wb-gamification' ),
				// Actions since removed: their past points still show in history, the Dashboard,
				// analytics and exports, so they keep their names instead of a title-cased id.
				'bn_connection_requested'                => __( 'Send a connection request', 'wb-gamification' ),
				'bn_dm_sent'                             => __( 'Send a direct message', 'wb-gamification' ),
				'bn_profile_updated'                     => __( 'Update your profile', 'wb-gamification' ),
				'bp_media_upload'                        => __( 'Upload media', 'wb-gamification' ),
				'bp_publish_post'                        => __( 'Publish a member blog post', 'wb-gamification' ),
				'give_recurring_donation'                => __( 'Make a recurring donation payment', 'wb-gamification' ),
				'jetonomy_pro_conversation_created'      => __( 'Start a Jetonomy conversation', 'wb-gamification' ),
				'jetonomy_pro_dm_received'               => __( 'Receive a Jetonomy private message', 'wb-gamification' ),
				'jetonomy_pro_message_sent'              => __( 'Send a Jetonomy private message', 'wb-gamification' ),
				'learnomy_instructor_application'        => __( 'Apply to teach', 'wb-gamification' ),
				'listora_favorite_added'                 => __( 'Favorite a listing', 'wb-gamification' ),
				'mvs_bookmark_photo'                     => __( 'Bookmark a photo', 'wb-gamification' ),
				'mvs_give_follow'                        => __( 'Follow another member', 'wb-gamification' ),
				'wpss_review_approved'                   => __( 'Review approved by a moderator', 'wb-gamification' ),
				// Actions the starter badges, challenges and wizard templates name, so they read
				// right on sites where that integration is not active (same words as its manifest).
				'bn_post_created'                        => __( 'Create a post', 'wb-gamification' ),
				'bn_comment_created'                     => __( 'Write a comment', 'wb-gamification' ),
				'bn_reaction_received'                   => __( 'Receive a reaction on your content', 'wb-gamification' ),
				'bn_connected'                           => __( 'Have a connection request accepted', 'wb-gamification' ),
				'bn_space_joined'                        => __( 'Join a space', 'wb-gamification' ),
				'bn_profile_completed'                   => __( 'Complete your profile', 'wb-gamification' ),
				'bp_activity_update'                     => __( 'Post an activity update', 'wb-gamification' ),
				'bp_activity_comment'                    => __( 'Comment on an activity', 'wb-gamification' ),
				'bp_friends_accepted'                    => __( 'Accept a friendship', 'wb-gamification' ),
				'bp_groups_join'                         => __( 'Join a group', 'wb-gamification' ),
				'bp_groups_create'                       => __( 'Create a group', 'wb-gamification' ),
				'bp_profile_complete'                    => __( 'Complete extended profile', 'wb-gamification' ),
				'bp_reactions_received'                  => __( 'Receive a reaction', 'wb-gamification' ),
				'bp_polls_created'                       => __( 'Create a poll', 'wb-gamification' ),
				'learnomy_lesson_completed'              => __( 'Complete a lesson', 'wb-gamification' ),
				'learnomy_course_completed'              => __( 'Complete a course', 'wb-gamification' ),
				'learnomy_student_enrolled'              => __( 'Enrol in a course', 'wb-gamification' ),
				'learnomy_certificate_issued'            => __( 'Earn a certificate', 'wb-gamification' ),
			);
			$label    = $built_in[ $action_id ] ?? '';
		}

		// Any other reversal row reads as the action it takes back: "Publish a blog post (content removed)".
		if ( '' === $label ) {
			foreach ( array(
				PointsEngine::REMOVED_SUFFIX  => /* translators: %s: the action that earned the points, e.g. "Publish a blog post". */ __( '%s (content removed)', 'wb-gamification' ),
				PointsEngine::RESTORED_SUFFIX => /* translators: %s: the action that earned the points, e.g. "Publish a blog post". */ __( '%s (content restored)', 'wb-gamification' ),
			) as $suffix => $format ) {
				$base = substr( $action_id, 0, -strlen( $suffix ) );
				if ( '' !== $base && str_ends_with( $action_id, $suffix ) ) {
					$label = sprintf( $format, self::label_for( $base, $done ) );
					break;
				}
			}
		}

		/**
		 * The label members see for an action: name it, or rename it.
		 *
		 * The one label every surface uses (toasts, points history, REST, analytics). An
		 * integration that awards ids it does not register returns a translated string when
		 * $label is ''. A site can rename any reason, e.g. 'login_bonus' to "Daily check-in";
		 * return $label unchanged for every id you do not handle.
		 *
		 * @since 1.6.5
		 * @since 1.6.6 Runs for every id, with the registered or built-in label (or '').
		 *
		 * @param string $label     The label so far; '' when nothing has named it yet.
		 * @param string $action_id Action identifier.
		 */
		$label = (string) apply_filters( 'wb_gam_action_label', $label, $action_id );
		if ( '' !== $label ) {
			return $label;
		}

		return ucwords( str_replace( array( '_', '-' ), ' ', $action_id ) );
	}

	/**
	 * What a member did, for each bundled action whose label is an instruction.
	 *
	 * Kept here, not in the manifests, so history still reads right after an integration is switched
	 * off. Another plugin's manifest names its own with `done_label`.
	 *
	 * @return array<string, string>
	 */
	private static function done_labels(): array {
		return array(
			'wp_publish_post'                   => __( 'Published a blog post', 'wb-gamification' ),
			'wp_first_post'                     => __( 'Published your first post', 'wb-gamification' ),
			'wp_leave_comment'                  => __( 'Left a comment', 'wb-gamification' ),
			'wp_comment_approved'               => __( 'Had a comment approved', 'wb-gamification' ),
			'wp_post_receives_comment'          => __( 'Received a comment on a post', 'wb-gamification' ),
			'wp_user_register'                  => __( 'Joined the site', 'wb-gamification' ),
			'wp_first_login'                    => __( 'Logged in for the first time', 'wb-gamification' ),
			'wp_profile_complete'               => __( 'Completed WordPress profile', 'wb-gamification' ),
			'bn_post_created'                   => __( 'Created a post', 'wb-gamification' ),
			'bn_post_shared'                    => __( 'Shared a post', 'wb-gamification' ),
			'bn_comment_created'                => __( 'Wrote a comment', 'wb-gamification' ),
			'bn_reaction_received'              => __( 'Received a reaction on your content', 'wb-gamification' ),
			'bn_poll_voted'                     => __( 'Voted on a poll', 'wb-gamification' ),
			'bn_post_bookmarked'                => __( 'Bookmarked a post', 'wb-gamification' ),
			'bn_followed'                       => __( 'Gained a follower', 'wb-gamification' ),
			'bn_first_follow'                   => __( 'Followed a member for the first time', 'wb-gamification' ),
			'bn_connected'                      => __( 'Had a connection request accepted', 'wb-gamification' ),
			'bn_connection_requested'           => __( 'Sent a connection request', 'wb-gamification' ),
			'bn_space_joined'                   => __( 'Joined a space', 'wb-gamification' ),
			'bn_space_created'                  => __( 'Created a space', 'wb-gamification' ),
			'bn_profile_completed'              => __( 'Completed your profile', 'wb-gamification' ),
			'bn_profile_updated'                => __( 'Updated your profile', 'wb-gamification' ),
			'bn_onboarding_completed'           => __( 'Completed onboarding', 'wb-gamification' ),
			'bn_dm_sent'                        => __( 'Sent a direct message', 'wb-gamification' ),
			'bp_activity_update'                => __( 'Posted an activity update', 'wb-gamification' ),
			'bp_activity_comment'               => __( 'Commented on an activity', 'wb-gamification' ),
			'bp_friends_accepted'               => __( 'Accepted a friendship', 'wb-gamification' ),
			'bp_groups_join'                    => __( 'Joined a group', 'wb-gamification' ),
			'bp_groups_create'                  => __( 'Created a group', 'wb-gamification' ),
			'bp_profile_complete'               => __( 'Completed extended profile', 'wb-gamification' ),
			'bp_reactions_received'             => __( 'Received a reaction', 'wb-gamification' ),
			'bp_polls_created'                  => __( 'Created a poll', 'wb-gamification' ),
			'bp_avatar_upload'                  => __( 'Uploaded a profile photo', 'wb-gamification' ),
			'bp_cover_upload'                   => __( 'Uploaded a cover photo', 'wb-gamification' ),
			'bp_group_cover_upload'             => __( 'Uploaded a group cover photo', 'wb-gamification' ),
			'bp_message_sent'                   => __( 'Sent a private message', 'wb-gamification' ),
			'bp_media_upload'                   => __( 'Uploaded media', 'wb-gamification' ),
			'bp_publish_post'                   => __( 'Published a member blog post', 'wb-gamification' ),
			'bbp_new_topic'                     => __( 'Created a forum topic', 'wb-gamification' ),
			'bbp_new_reply'                     => __( 'Posted a forum reply', 'wb-gamification' ),
			'bbp_topic_closed'                  => __( 'Had a forum topic closed', 'wb-gamification' ),
			'jetonomy_space_joined'             => __( 'Joined a space', 'wb-gamification' ),
			'jetonomy_join_request_approved'    => __( 'Got approved into a gated space', 'wb-gamification' ),
			'jetonomy_trust_level_up'           => __( 'Got promoted to a higher trust level', 'wb-gamification' ),
			'jetonomy_membership_activated'     => __( 'Activated a membership', 'wb-gamification' ),
			'jetonomy_pro_poll_created'         => __( 'Created a poll', 'wb-gamification' ),
			'jetonomy_pro_poll_voted'           => __( 'Voted on a poll', 'wb-gamification' ),
			'jetonomy_pro_reaction_added'       => __( 'Sent a reaction', 'wb-gamification' ),
			'jetonomy_pro_conversation_created' => __( 'Started a Jetonomy conversation', 'wb-gamification' ),
			'jetonomy_pro_dm_received'          => __( 'Received a Jetonomy private message', 'wb-gamification' ),
			'jetonomy_pro_message_sent'         => __( 'Sent a Jetonomy private message', 'wb-gamification' ),
			'mvs_upload_photo'                  => __( 'Uploaded a photo', 'wb-gamification' ),
			'mvs_create_album'                  => __( 'Added items to an album', 'wb-gamification' ),
			'mvs_receive_like'                  => __( 'Received a like on a photo', 'wb-gamification' ),
			'mvs_receive_comment'               => __( 'Received a comment on a photo', 'wb-gamification' ),
			'mvs_receive_follow'                => __( 'Gained a new follower', 'wb-gamification' ),
			'mvs_receive_favorite'              => __( 'Had a photo bookmarked', 'wb-gamification' ),
			'mvs_give_comment'                  => __( 'Wrote a meaningful comment', 'wb-gamification' ),
			'mvs_battle_win'                    => __( 'Won a photo battle', 'wb-gamification' ),
			'mvs_challenge_participate'         => __( 'Entered a photo challenge', 'wb-gamification' ),
			'mvs_challenge_winner'              => __( 'Placed in a photo challenge', 'wb-gamification' ),
			'mvs_tournament_round_win'          => __( 'Won a tournament round', 'wb-gamification' ),
			'mvs_tournament_win'                => __( 'Won a tournament', 'wb-gamification' ),
			'mvs_streak_milestone'              => __( 'Hit an upload streak milestone', 'wb-gamification' ),
			'mvs_bookmark_photo'                => __( 'Bookmarked a photo', 'wb-gamification' ),
			'mvs_give_follow'                   => __( 'Followed another member', 'wb-gamification' ),
			'learnomy_lesson_completed'         => __( 'Completed a lesson', 'wb-gamification' ),
			'learnomy_quiz_passed'              => __( 'Passed a quiz', 'wb-gamification' ),
			'learnomy_course_completed'         => __( 'Completed a course', 'wb-gamification' ),
			'learnomy_student_enrolled'         => __( 'Enrolled in a course', 'wb-gamification' ),
			'learnomy_certificate_issued'       => __( 'Earned a certificate', 'wb-gamification' ),
			'learnomy_review_submitted'         => __( 'Reviewed a course', 'wb-gamification' ),
			'learnomy_instructor_application'   => __( 'Applied to teach', 'wb-gamification' ),
			'learnomy_pro_path_completed'       => __( 'Completed a learning path', 'wb-gamification' ),
			'learnomy_pro_path_enrolled'        => __( 'Enrolled in a learning path', 'wb-gamification' ),
			'learnomy_pro_assignment_submitted' => __( 'Submitted an assignment', 'wb-gamification' ),
			'learnomy_pro_cohort_joined'        => __( 'Joined a cohort', 'wb-gamification' ),
			'learnomy_pro_gift_redeemed'        => __( 'Redeemed a course gift', 'wb-gamification' ),
			'ld_course_completed'               => __( 'Completed a LearnDash course', 'wb-gamification' ),
			'ld_lesson_completed'               => __( 'Completed a LearnDash lesson', 'wb-gamification' ),
			'ld_topic_completed'                => __( 'Completed a LearnDash topic', 'wb-gamification' ),
			'ld_quiz_passed'                    => __( 'Passed a LearnDash quiz', 'wb-gamification' ),
			'ld_assignment_approved'            => __( 'Had an assignment approved', 'wb-gamification' ),
			'ld_course_enrolled'                => __( 'Enrolled in a LearnDash course', 'wb-gamification' ),
			'ld_assignment_uploaded'            => __( 'Submitted a LearnDash assignment', 'wb-gamification' ),
			'ld_group_completed'                => __( 'Completed a LearnDash group', 'wb-gamification' ),
			'tutor_course_completed'            => __( 'Completed a Tutor LMS course', 'wb-gamification' ),
			'tutor_lesson_completed'            => __( 'Completed a Tutor LMS lesson', 'wb-gamification' ),
			'tutor_quiz_passed'                 => __( 'Passed a Tutor LMS quiz', 'wb-gamification' ),
			'tutor_course_enrolled'             => __( 'Enrolled in a Tutor LMS course', 'wb-gamification' ),
			'tutor_review_posted'               => __( 'Reviewed a Tutor LMS course', 'wb-gamification' ),
			'tutor_question_asked'              => __( 'Asked a question in a Tutor LMS course', 'wb-gamification' ),
			'llms_course_completed'             => __( 'Completed a LifterLMS course', 'wb-gamification' ),
			'llms_lesson_completed'             => __( 'Completed a LifterLMS lesson', 'wb-gamification' ),
			'llms_quiz_passed'                  => __( 'Passed a LifterLMS quiz', 'wb-gamification' ),
			'llms_course_enrolled'              => __( 'Enrolled in a LifterLMS course', 'wb-gamification' ),
			'llms_membership_joined'            => __( 'Joined a LifterLMS membership', 'wb-gamification' ),
			'llms_achievement_earned'           => __( 'Earned a LifterLMS achievement', 'wb-gamification' ),
			'llms_certificate_earned'           => __( 'Earned a LifterLMS certificate', 'wb-gamification' ),
			'evnm_rsvp_going'                   => __( 'Reserved a place at an event', 'wb-gamification' ),
			'evnm_event_created'                => __( 'Submitted an event', 'wb-gamification' ),
			'evnm_ticket_purchased'             => __( 'Completed a ticket order', 'wb-gamification' ),
			'evnm_ticket_purchased_gateway'     => __( 'Paid for a ticket order after checkout', 'wb-gamification' ),
			'evnm_event_attended'               => __( 'Attended an event', 'wb-gamification' ),
			'evnm_follow'                       => __( 'Followed an event or organizer', 'wb-gamification' ),
			'tec_rsvp_registered'               => __( 'Replied to an event', 'wb-gamification' ),
			'tec_ticket_purchased'              => __( 'Purchased an event ticket', 'wb-gamification' ),
			'tec_event_checked_in'              => __( 'Checked in to an event', 'wb-gamification' ),
			'listora_listing_submitted'         => __( 'Submitted a listing', 'wb-gamification' ),
			'listora_listing_published'         => __( 'Had a listing approved', 'wb-gamification' ),
			'listora_review_written'            => __( 'Wrote a review', 'wb-gamification' ),
			'listora_claim_approved'            => __( 'Claimed a listing', 'wb-gamification' ),
			'listora_listing_renewed'           => __( 'Renewed a listing', 'wb-gamification' ),
			'listora_favorite_added'            => __( 'Saved a listing', 'wb-gamification' ),
			'listora_need_submitted'            => __( 'Posted a need', 'wb-gamification' ),
			'listora_need_published'            => __( 'Had a need approved', 'wb-gamification' ),
			'listora_need_response'             => __( 'Responded to a need', 'wb-gamification' ),
			'wcb_job_posted'                    => __( 'Posted a job', 'wb-gamification' ),
			'wcb_job_approved'                  => __( 'Had a job approved', 'wb-gamification' ),
			'wcb_application_submitted'         => __( 'Applied to a job', 'wb-gamification' ),
			'wcb_candidate_hired'               => __( 'Got hired', 'wb-gamification' ),
			'wcb_candidate_registered'          => __( 'Joined as a candidate', 'wb-gamification' ),
			'wcb_employer_registered'           => __( 'Joined as an employer', 'wb-gamification' ),
			'wcbp_resume_published'             => __( 'Published your resume', 'wb-gamification' ),
			'wc_order_completed'                => __( 'Paid for an order', 'wb-gamification' ),
			'wc_first_purchase'                 => __( 'Made your first purchase', 'wb-gamification' ),
			'wc_product_reviewed'               => __( 'Left a product review', 'wb-gamification' ),
			'wc_wishlist_add'                   => __( 'Added a product to wishlist (YITH)', 'wb-gamification' ),
			'wc_add_to_cart'                    => __( 'Added a product to cart', 'wb-gamification' ),
			'wpss_order_completed'              => __( 'Completed a service order', 'wb-gamification' ),
			'wpss_review_created'               => __( 'Reviewed a service', 'wb-gamification' ),
			'give_donation_completed'           => __( 'Completed a donation', 'wb-gamification' ),
			'give_first_donation'               => __( 'Made your first donation', 'wb-gamification' ),
			'give_recurring_donation'           => __( 'Made a recurring donation payment', 'wb-gamification' ),
			'mp_membership_activated'           => __( 'Activated a MemberPress membership', 'wb-gamification' ),
			'mp_membership_renewed'             => __( 'Renewed a MemberPress membership', 'wb-gamification' ),
			'mp_first_membership'               => __( 'Joined as a member for the first time', 'wb-gamification' ),
		);
	}

	/**
	 * Resolve the currency slug an action should award.
	 *
	 * Single source of truth used by both the award path
	 * (Registry::register_action() closure) and the rate-limit path
	 * (PointsEngine::passes_rate_limits()) so cap counts and ledger writes
	 * always agree on which currency the action belongs to.
	 *
	 * Resolution order:
	 *   1. Admin override - `wb_gam_point_type_<action_id>` option
	 *   2. Manifest declaration - `$action['point_type']`
	 *   3. Empty string - caller passes through `PointTypeService::resolve()`
	 *      which falls back to the primary slug.
	 *
	 * @param array $action Registered action config.
	 * @return string Resolved point-type slug, or empty for "use primary".
	 */
	public static function resolve_action_point_type( array $action ): string {
		$action_id = (string) ( $action['id'] ?? '' );
		if ( '' !== $action_id ) {
			$override = (string) get_option( 'wb_gam_point_type_' . $action_id, '' );
			if ( '' !== $override ) {
				return $override;
			}
		}
		return (string) ( $action['point_type'] ?? '' );
	}

	/**
	 * Drop every per-action currency mapping that points at a deleted point type,
	 * so no action keeps a stale `wb_gam_point_type_<action_id>` option.
	 *
	 * Covers registered actions. A mapping left by a plugin that is not active is
	 * harmless: PointsEngine::resolve_type() sends an unknown slug to the default type.
	 *
	 * @param string $slug Slug of the point type that was deleted.
	 */
	public static function clear_point_type_overrides( string $slug ): void {
		foreach ( array_keys( self::$actions ) as $action_id ) {
			if ( (string) get_option( 'wb_gam_point_type_' . $action_id, '' ) === $slug ) {
				delete_option( 'wb_gam_point_type_' . $action_id );
			}
		}
	}
}
