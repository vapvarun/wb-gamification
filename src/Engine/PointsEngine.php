<?php
/**
 * WB Gamification Points Engine
 *
 * Data-access layer for the points ledger.
 * The main award pipeline now lives in Engine::process() - this class
 * provides the rate-limit checks and DB write methods that Engine calls.
 *
 * External callers should use Engine::process(Event) or the helper
 * functions in functions.php. Direct calls to award() are legacy.
 *
 * @package WB_Gamification
 */

namespace WBGam\Engine;

use WBGam\Services\PointTypeService;

// Registry lives in the same namespace; no `use` needed but referencing
// here for readers - see WBGam\Engine\Registry::resolve_action_point_type().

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
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

/**
 * Data-access layer for the points ledger - rate-limit checks and DB write methods.
 *
 * Multi-currency support (since 1.0.0): every read/write method accepts an
 * optional `point_type` parameter that scopes the operation to one currency.
 * Defaults preserve single-currency behaviour: callers that don't pass a type
 * read/write the primary type (typically slug `points`).
 *
 * @package WB_Gamification
 */
final class PointsEngine {

	/**
	 * Most points one manual award or deduction may move, per member: a typo guard that the
	 * Award Points screen, its bulk form and this route all share (Basecamp 10570510377).
	 */
	public const MAX_MANUAL_POINTS = 10000;

	/** Suffix of the ledger row that takes an award back when its content is removed. */
	public const REMOVED_SUFFIX = '_removed';

	/** Suffix of the ledger row that gives it back when the content returns. */
	public const RESTORED_SUFFIX = '_restored';

	/**
	 * Members being deleted in this request: their content's removal writes no reversal.
	 *
	 * @var array<int, true>
	 */
	private static array $deleting_users = array();

	/**
	 * Resolve a point-type input to a known slug. Centralised so every method
	 * shares the same back-compat fallback (= primary type).
	 *
	 * @param string|null $type Raw input.
	 */
	public static function resolve_type( ?string $type ): string {
		static $service = null;
		if ( null === $service ) {
			$service = new PointTypeService();
		}
		return $service->resolve( $type );
	}

	/**
	 * Whether a user is allowed to earn points at all.
	 *
	 * Site owners exclude staff, bots, or specific accounts from gamification
	 * without writing code via Settings > Access:
	 *   - `wb_gam_excluded_roles` (array of role slugs) - any user with one of
	 *     these roles cannot earn.
	 *   - `wb_gam_excluded_users` (array of user IDs) - these accounts cannot earn.
	 *   - `wb_gam_sandboxed` user meta (truthy) - per-user veto (also used by
	 *     adapters to neutralise trial / abusive accounts).
	 *
	 * Enforced once, at the single award choke point (passes_rate_limits), so it
	 * covers the sync AND async award paths and every caller. Logged-out users
	 * (id <= 0) never earn.
	 *
	 * @param int $user_id User to test.
	 * @return bool True if the user may earn points.
	 */
	public static function user_can_earn( int $user_id ): bool {
		$can = true;

		if ( $user_id <= 0 ) {
			$can = false;
		} elseif ( self::is_excluded_user( $user_id ) ) {
			// Covers excluded roles, explicitly-excluded accounts and the per-member flag: one
			// source of truth for one rule.
			$can = false;
		} elseif ( ! Launch::can_earn( $user_id ) ) {
			// Not live yet: only administrators and staff earn, to test.
			$can = false;
		}

		/**
		 * Filter whether a user can earn points.
		 *
		 * Fires after the admin exclusion settings (roles / users / sandbox)
		 * are applied, so code can extend or override the owner's choices.
		 *
		 * @since 1.5.3
		 *
		 * @param bool $can     Whether the user may earn.
		 * @param int  $user_id User being tested.
		 */
		return (bool) apply_filters( 'wb_gam_user_can_earn', $can, $user_id );
	}

	/**
	 * Is this ONE member excluded from earning?
	 *
	 * Replaces excluded_user_ids(), which answered a question nobody asked: it expanded every
	 * excluded ROLE into every user id holding it -- get_users( [ 'role__in' => ... ] ) with no
	 * limit -- and handed back the array. On a 100k-member site with "subscriber" excluded that
	 * was a hundred thousand ids in memory, built to answer "is user 42 excluded?".
	 *
	 * There is no request cache here because there is nothing expensive left to cache:
	 * get_userdata() is already cached by WordPress, and the option is autoloaded.
	 *
	 * @param int $user_id User to test.
	 * @return bool True if this member may never earn.
	 */
	public static function is_excluded_user( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		// Members > Exclude (per-member flag, also set by adapters for trial or abusive accounts).
		// One meaning of "excluded" everywhere: earning, bulk award, badges and every board.
		if ( get_user_meta( $user_id, 'wb_gam_sandboxed', true ) ) {
			return true;
		}

		// Explicitly-named accounts. An admin types these one at a time, so the list is bounded
		// by human patience -- a handful, never a hundred thousand.
		$ids = array_map( 'absint', (array) get_option( 'wb_gam_excluded_users', array() ) );
		if ( in_array( $user_id, $ids, true ) ) {
			return true;
		}

		$roles = array_filter( (array) get_option( 'wb_gam_excluded_roles', array() ) );
		if ( ! $roles ) {
			return false;
		}

		// Ask THIS user what roles they hold -- one cached lookup. Do NOT ask the site for every
		// user who holds an excluded role: that is the question that produced a 100k-element
		// array, and every caller of the old excluded_user_ids() only ever wanted to know about
		// one member anyway.
		$user = get_userdata( $user_id );

		return $user ? (bool) array_intersect( (array) $user->roles, $roles ) : false;
	}

	/**
	 * The exclusion set as a SQL fragment, for queries that must rank or count members.
	 *
	 * The bug this replaces: an excluded ROLE was expanded into every user id it contained and
	 * imploded into `AND user_id NOT IN (%d, %d, ...)`. Exclude "subscriber" on a 100k-member
	 * site -- and subscriber IS most members -- and that is a prepared statement with a hundred
	 * thousand placeholders. It exceeds max_allowed_packet and the leaderboard dies outright.
	 *
	 * A role is a PREDICATE, not a list. Predicates belong in SQL, where the database can answer
	 * them without anyone building an array first.
	 *
	 * @param string $alias SQL alias of the table whose `user_id` is being filtered.
	 * @return array{0:string,1:array<int,mixed>} [ SQL fragment, values to bind, in order ].
	 */
	public static function exclusion_sql( string $alias ): array {
		global $wpdb;

		[ $sql, $values ] = self::build_exclusion_sql(
			array_map( 'absint', (array) get_option( 'wb_gam_excluded_users', array() ) ),
			array_map( 'sanitize_key', (array) get_option( 'wb_gam_excluded_roles', array() ) ),
			$alias,
			$wpdb->get_blog_prefix() . 'capabilities',
			$wpdb->usermeta
		);

		// Members > Exclude: an anti-join on the indexed (user_id) usermeta rows, the same length
		// whatever the member count (Basecamp 10565465867: they stayed on every board).
		$sql     .= ' AND NOT EXISTS ( SELECT 1 FROM ' . $wpdb->usermeta . ' ums'
			. ' WHERE ums.user_id = ' . $alias . '.user_id AND ums.meta_key = %s'
			. " AND ums.meta_value NOT IN ( '', '0' ) )";
		$values[] = 'wb_gam_sandboxed';

		return array( $sql, $values );
	}

	/**
	 * Build the exclusion fragment from explicit inputs.
	 *
	 * Split out from exclusion_sql() with no WordPress in it, so the invariant that matters can
	 * actually be tested: **the placeholder count is a function of what the ADMIN configured,
	 * never of how many members the site has.** See ExclusionScaleTest.
	 *
	 * @param int[]    $user_ids       Explicitly excluded user IDs (admin-typed, bounded).
	 * @param string[] $roles        Excluded role slugs (a site has a handful).
	 * @param string   $alias          SQL alias of the table being filtered.
	 * @param string   $cap_key        The capabilities meta key (e.g. `wp_capabilities`).
	 * @param string   $usermeta_table Fully-qualified usermeta table name.
	 * @return array{0:string,1:array<int,mixed>} [ SQL fragment, ordered bind values ].
	 */
	public static function build_exclusion_sql( array $user_ids, array $roles, string $alias, string $cap_key, string $usermeta_table ): array {
		$sql    = '';
		$values = array();

		// Deliberately no WordPress in this method -- not absint(), not $wpdb->esc_like(). It
		// takes everything it needs as arguments so the invariant it exists to protect (the
		// placeholder count never tracks the member count) can be tested without booting WP.
		// A rule that can only be checked against a live site is a rule nobody checks.
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
		if ( $user_ids ) {
			// A short admin-typed list is exactly what IN() is for. This one cannot run away.
			$sql   .= ' AND ' . $alias . '.user_id NOT IN (' . implode( ',', array_fill( 0, count( $user_ids ), '%d' ) ) . ')';
			$values = array_merge( $values, $user_ids );
		}

		$roles = array_values( array_unique( array_filter( $roles ) ) );
		if ( $roles ) {
			// WordPress stores roles as a serialised map in one usermeta row, so membership of a
			// role is a LIKE on `"role_name"` -- ugly, but it is how core models it, and it lets
			// the database answer "is this member a subscriber?" without PHP materialising a
			// single id.
			$likes = array();
			$binds = array();
			foreach ( $roles as $role ) {
				$likes[] = 'um.meta_value LIKE %s';
				// Same escaping $wpdb->esc_like() performs, inlined so this method stays free of
				// WordPress. A role slug is sanitize_key()'d by the caller, so this is belt and
				// braces rather than the only guard.
				$binds[] = '%"' . addcslashes( (string) $role, '_%\\' ) . '"%';
			}

			$sql .= ' AND NOT EXISTS ( SELECT 1 FROM ' . $usermeta_table . ' um'
				. ' WHERE um.user_id = ' . $alias . '.user_id'
				. ' AND um.meta_key = %s'
				. ' AND ( ' . implode( ' OR ', $likes ) . ' ) )';

			// Order matters: meta_key is bound BEFORE the LIKEs, because that is the order the
			// placeholders appear in. Get this wrong and prepare() binds the capability key into
			// a user id, silently.
			$values[] = $cap_key;
			$values   = array_merge( $values, $binds );
		}

		return array( $sql, $values );
	}

	// ── Internal methods called by Engine ─────────────────────────────────────

	/**
	 * Human-readable explanation for an award-skip reason.
	 *
	 * FOR API RESPONSES AND LOGS ONLY. This copy must never be rendered to a
	 * member or an admin as a notification, toast, or notice.
	 *
	 * The distinction is who asked. A caller that POSTs to /events has explicitly
	 * fired an award and is entitled to know why it did not land - that is
	 * diagnostic data it requested. A member browsing the site asked nothing:
	 * they posted, they reacted, they commented, and their action SUCCEEDED. The
	 * only thing that did not happen is an invisible points increment they never
	 * asked about. Telling them "you've hit your daily limit" reads as though the
	 * action failed, gives them nothing to act on, and fires again and again
	 * precisely because an active member keeps being active. A points cap is an
	 * anti-farming guard: the site's business, not the member's.
	 *
	 * Skip toasts shipped in 1.4.1, were made opt-in in 1.6.3, and the toast
	 * mechanism was removed outright in 1.6.4 (see NotificationBridge::init).
	 * These strings survive only because an API caller can use them.
	 *
	 * @since 1.6.4
	 *
	 * @param string $reason Closed-set reason as fired on `wb_gam_award_skipped`.
	 * @return string Translated explanation, or '' for an unknown/internal reason.
	 */
	public static function skip_reason_message( string $reason ): string {
		switch ( $reason ) {
			case 'cooldown':
				return __( "You're on cooldown for this action - try again in a bit.", 'wb-gamification' );
			case 'daily_cap':
				return __( "You've hit your daily limit for this action. Resets tomorrow.", 'wb-gamification' );
			case 'weekly_cap':
				return __( "You've hit your weekly limit for this action. Resets next week.", 'wb-gamification' );
			case 'not_repeatable':
				return __( 'This action only awards points once.', 'wb-gamification' );
			case 'excluded':
				return __( 'This account is excluded from earning points.', 'wb-gamification' );
			default:
				// Engine-internal vetoes (sandboxed, not_eligible, pre_change_veto)
				// have no caller-facing explanation.
				return '';
		}
	}

	/**
	 * Check cooldown, repeatable, daily, and weekly caps for a registered action.
	 *
	 * Called by Engine::process() before persisting anything.
	 *
	 * Skips are broadcast on `wb_gam_award_skipped` (with reason + context) rather
	 * than returned, because this returns a bare bool. An API caller that needs the
	 * reason captures that action for the duration of its own call - see
	 * EventsController::create_item.
	 *
	 * @param int    $user_id   User to check.
	 * @param string $action_id Action to check.
	 * @param array  $action    Action config from Registry.
	 * @param int    $object_id Object the award is for (lesson, quiz). 0 when the action has none.
	 * @return bool             True if the award is allowed to proceed.
	 */
	public static function passes_rate_limits( int $user_id, string $action_id, array $action, int $object_id = 0 ): bool {
		// Earning exclusion (admins / staff / bots / specific accounts). This is
		// the single gate both the sync (Engine::process) and async
		// (Engine::process_async) paths pass through, so excluded users never
		// earn regardless of how the event arrived.
		if ( ! self::user_can_earn( $user_id ) ) {
			/** This filter is documented in src/Engine/PointsEngine.php - see wb_gam_award_skipped. */
			do_action( 'wb_gam_award_skipped', $user_id, $action_id, 'excluded', array() );
			return false;
		}

		// Resolve the currency this action awards - must match the resolution
		// used by the award path (Registry::register_action closure) so the
		// daily/weekly cap counts the SAME ledger the action will actually
		// write to. Reads admin-override first, then manifest, then primary.
		$type = self::resolve_type( Registry::resolve_action_point_type( $action ) ?: null );

		// Cooldown check.
		$cooldown = (int) ( $action['cooldown'] ?? 0 );
		if ( $cooldown > 0 && self::is_on_cooldown( $user_id, $action_id, $cooldown, $type ) ) {
			/** This filter is documented in src/Engine/PointsEngine.php - see wb_gam_award_skipped. */
			do_action(
				'wb_gam_award_skipped',
				$user_id,
				$action_id,
				'cooldown',
				array(
					'cooldown_seconds' => $cooldown,
					'point_type'       => $type,
				)
			);
			return false;
		}

		// Repeatable check. A trigger keyed per object counts its net award, so one whose points were
		// taken back can pay again (an avatar deleted and uploaded again), but never twice at once
		// (a second order can't be a "first purchase" while the first still stands).
		if ( ! ( $action['repeatable'] ?? true ) && ( isset( $action['once_per_object'] ) ? self::has_net_award( $user_id, $action_id ) : self::get_action_count( $user_id, $action_id, $type ) > 0 ) ) {
			/** This filter is documented in src/Engine/PointsEngine.php - see wb_gam_award_skipped. */
			do_action(
				'wb_gam_award_skipped',
				$user_id,
				$action_id,
				'non_repeatable',
				array( 'point_type' => $type )
			);
			return false;
		}

		// One award per member per object (a retaken quiz, a replayed lesson).
		if ( $object_id > 0 && isset( $action['once_per_object'] ) && ( self::has_object_award( $user_id, $action_id, $object_id ) || self::is_legacy_object( $action, $object_id ) ) ) {
			/** This filter is documented in src/Engine/PointsEngine.php - see wb_gam_award_skipped. */
			do_action(
				'wb_gam_award_skipped',
				$user_id,
				$action_id,
				'non_repeatable',
				array(
					'point_type' => $type,
					'object_id'  => $object_id,
				)
			);
			return false;
		}

		// Daily cap check.
		$daily_cap = (int) ( $action['daily_cap'] ?? 0 );
		if ( $daily_cap > 0 ) {
			$daily_used = self::get_today_count( $user_id, $action_id, $type );
			if ( $daily_used >= $daily_cap ) {
				/** This filter is documented in src/Engine/PointsEngine.php - see wb_gam_award_skipped. */
				do_action(
					'wb_gam_award_skipped',
					$user_id,
					$action_id,
					'daily_cap',
					array(
						'daily_cap_used' => $daily_used,
						'daily_cap_max'  => $daily_cap,
						'point_type'     => $type,
					)
				);
				return false;
			}
		}

		// Weekly cap check.
		$weekly_cap = (int) ( $action['weekly_cap'] ?? 0 );
		if ( $weekly_cap > 0 ) {
			$weekly_used = self::get_week_count( $user_id, $action_id, $type );
			if ( $weekly_used >= $weekly_cap ) {
				/**
				 * Fires when the engine intentionally skips an award.
				 *
				 * Listeners can surface a contextual hint to the user - a toast
				 * ("you've already racked up your daily 50 reactions"), a
				 * leaderboard banner, an admin diagnostics row - instead of
				 * leaving the member to wonder why nothing happened.
				 *
				 * Reasons emitted by the engine itself:
				 *   - cooldown        - within action.cooldown window
				 *   - non_repeatable  - already-claimed action.repeatable=false trigger
				 *   - daily_cap       - action.daily_cap reached
				 *   - weekly_cap      - action.weekly_cap reached
				 *   - not_eligible    - the action's own user_callback returned 0: the
				 *                       event pays nobody (your own content, a share, a
				 *                       waitlisted RSVP, a free plan, a copy already paid).
				 *                       user_id is 0. Was `self_action` before 1.6.8.
				 *   - own_content     - the action's owner_callback says the content is the
				 *                       member's own (reacting to your own post).
				 *
				 * Reasons emitted by adapters (e.g. Jetonomy):
				 *   - sandboxed        - wb_gam_sandboxed user meta veto
				 *   - pre_change_veto  - adapter filter returned 0 for any
				 *                        non-sandbox reason
				 *   - insufficient_balance - debit refused due to balance
				 *
				 * Zero performance cost when nothing is listening - WP's
				 * default do_action behaviour.
				 *
				 * @since 1.0.1
				 *
				 * @param int    $user_id   User who would have been awarded.
				 * @param string $action_id Action that was triggered.
				 * @param string $reason    Closed-set machine reason (above list).
				 * @param array  $context   Optional payload. Common keys:
				 *                          - point_type (string)
				 *                          - cooldown_seconds (int)
				 *                          - daily_cap_used (int) / daily_cap_max (int)
				 *                          - weekly_cap_used (int) / weekly_cap_max (int)
				 *                          - object_id (int)
				 */
				do_action(
					'wb_gam_award_skipped',
					$user_id,
					$action_id,
					'weekly_cap',
					array(
						'weekly_cap_used' => $weekly_used,
						'weekly_cap_max'  => $weekly_cap,
						'point_type'      => $type,
					)
				);
				return false;
			}
		}

		return true;
	}

	/**
	 * Insert a row into the points ledger, linked to the event.
	 *
	 * Called by Engine::process() after all checks have passed.
	 *
	 * A row is a SPEND when the event carries `_spend` (set by debit( ..., spend: true ) and by a
	 * spend's refund): it moves the balance but not the points the member earned, so levels and
	 * leaderboards ignore it.
	 *
	 * @param Event $event  The source event (provides event_id and context).
	 * @param int   $points Points to record.
	 * @return bool         True on success.
	 */
	public static function insert_point_row( Event $event, int $points, ?string $type = null ): bool {
		global $wpdb;

		// Caller (Engine::process) resolves $type ONCE up-front and passes it
		// explicitly so the rate-limit check + this writer agree on which
		// currency the award lands in. Falling back to metadata only when no
		// caller resolution was supplied (legacy direct invocations).
		// See plan/PRIVACY-MODEL.md adjacent: filter contracts shouldn't
		// silently override engine-resolved invariants.
		if ( null === $type ) {
			$type = self::resolve_type( $event->metadata['point_type'] ?? null );
		}

		// created_at is UTC for every writer. An imported row keeps its historical occurred-at, so
		// "points this month" and streak windows reflect the real timeline rather than the import date.
		// $event->created_at is ISO-8601 (Engine converts it), so strtotime() yields a true epoch.
		if ( ! empty( $event->metadata['_import'] ) ) {
			$ts         = strtotime( (string) $event->created_at );
			$created_at = false !== $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : current_time( 'mysql', true );
		} else {
			$created_at = current_time( 'mysql', true );
		}

		$inserted = $wpdb->insert(
			$wpdb->prefix . 'wb_gam_points',
			array(
				'event_id'   => $event->event_id,
				'user_id'    => $event->user_id,
				'action_id'  => $event->action_id,
				'points'     => $points,
				'point_type' => $type,
				'object_id'  => $event->object_id ?: null,
				'created_at' => $created_at,
				'is_spend'   => empty( $event->metadata['_spend'] ) ? 0 : 1,
			),
			array( '%s', '%d', '%s', '%d', '%s', '%d', '%s', '%d' )
		);

		if ( ! $inserted ) {
			Log::error(
				'PointsEngine::insert_point_row - ledger insert failed',
				array(
					'user_id'    => $event->user_id,
					'action_id'  => $event->action_id,
					'points'     => $points,
					'point_type' => $type,
					'event_id'   => $event->event_id,
					'db_error'   => $wpdb->last_error,
				)
			);
			return false;
		}

		// Propagate the materialised-total UPSERT result back up. When this
		// returns false, the caller (PointsEngine::debit, Engine::process)
		// is inside a Transaction::run frame and the rollback signal makes
		// the ledger insert above unwind too - without this, the ledger
		// would commit but `wb_gam_user_totals` would stay stale forever.
		// Closes audit §G12.
		if ( ! self::bump_user_total( $event->user_id, $type, $points, ! empty( $event->metadata['_spend'] ) ) ) {
			return false;
		}

		// Cache-bust before COMMIT - safe today because there is NO step
		// between this point and the outer COMMIT that can fail or
		// rollback (Engine::process line ~388, Transaction::run closure
		// returns truthy → COMMIT). Audit/DATA-FLOW-AWARD-2026-05-27.md §G19
		// flagged the pattern as fragile rather than buggy: if a future
		// commit adds a fallible step between `insert_point_row` and
		// `COMMIT`, this cache-bust would need to move to AFTER the commit.
		// Adding a `// AUDIT-G19` marker so the next maintainer reads this
		// docblock when they add new transaction body steps.
		wp_cache_delete( self::cache_key_total( $event->user_id, $type ), 'wb_gamification' );
		wp_cache_delete( self::cache_key_earned( $event->user_id, $type ), 'wb_gamification' );

		return true;
	}

	/**
	 * Make sure the member has a balance row for a currency, so there is always a row to lock.
	 *
	 * Two first-time debits for the same member must serialise on something; with no row there is
	 * nothing to lock and both read zero. A no-op once the row exists.
	 *
	 * @param int    $user_id User.
	 * @param string $type    Resolved point type slug.
	 */
	public static function ensure_total_row( int $user_id, string $type ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Primary-key insert-if-absent on the plugin's own table. ON DUPLICATE KEY (not INSERT IGNORE) takes the exclusive row lock at once; INSERT IGNORE takes a shared lock, and two concurrent debits then deadlock on the FOR UPDATE that follows.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->prefix}wb_gam_user_totals (user_id, point_type, total, earned) VALUES (%d, %s, 0, 0) ON DUPLICATE KEY UPDATE total = total", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user_id,
				$type
			)
		);
	}

	/**
	 * The member's spendable balance, read under a row lock. Call inside a transaction.
	 *
	 * `wb_gam_user_totals` is the balance: insert_point_row() bumps it inside the same transaction as
	 * every ledger row. The ledger is history, and history may be pruned (LogPruner), so summing it
	 * answered "how much history is left", not "how much does this member hold". A member who held
	 * 500 points was refused a 400-point spend once their older rows were gone.
	 *
	 * @param int    $user_id User.
	 * @param string $type    Resolved point type slug.
	 * @return int Current balance.
	 */
	public static function lock_balance( int $user_id, string $type ): int {
		global $wpdb;
		self::ensure_total_row( $user_id, $type );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Row lock; must read current data, never a cache.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT total FROM {$wpdb->prefix}wb_gam_user_totals WHERE user_id = %d AND point_type = %s FOR UPDATE", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user_id,
				$type
			)
		);
	}

	/**
	 * Debit points from a user's balance - atomic + audited.
	 *
	 * Goes through the same unified write path as {@see award()}: every
	 * debit produces a `wb_gam_events` row (the audit-log invariant) and
	 * a `wb_gam_points` row inside a single transaction with a
	 * `SELECT … FOR UPDATE` balance lock so concurrent debits can't
	 * drive the balance negative (the Jetonomy + Redemption race fix).
	 *
	 * Re-entrant: when called inside an outer Transaction::run (e.g.
	 * from RedemptionEngine::redeem which composes debit + stock +
	 * redemption-record writes), the inner transaction is a no-op and
	 * the outer scope owns commit/rollback. Standalone callers (e.g.
	 * JetonomyIntegration::handle_change) get their own transaction
	 * for free.
	 *
	 * Two call styles supported:
	 *   1. Modern (preferred):
	 *        $event = new Event([
	 *            'action_id' => 'redemption',
	 *            'user_id'   => $user_id,
	 *            'metadata'  => [ 'item_id' => $id, 'point_type' => $type ],
	 *        ]);
	 *        $result = PointsEngine::debit( $user_id, $cost, 'redemption', $event, $type );
	 *
	 *   2. Legacy (kept for back-compat with existing callers):
	 *        $result = PointsEngine::debit( $user_id, $cost, 'redemption', $event_id_string, $type );
	 *
	 * @param int          $user_id   User to debit.
	 * @param int          $amount    Positive integer; stored as negative in the ledger.
	 * @param string       $action_id Action context label (e.g. 'redemption').
	 * @param Event|string $event     Either an Event object (preferred) or a UUID string referencing
	 *                                a pre-persisted event. Legacy string form is auto-promoted to
	 *                                a synthetic Event so the audit-log invariant holds.
	 * @param string|null  $type      Optional point-type slug. Defaults to primary type.
	 * @return array{success: bool, reason?: string, event_id?: string, new_balance?: int}
	 *                                Structured result. `success=false` arrives with a `reason`:
	 *                                `insufficient_balance` | `event_persist_failed` | `ledger_write_failed`.
	 */
	public static function debit( int $user_id, int $amount, string $action_id, Event|string $event = '', ?string $type = null, bool $spend = false ): array {
		$resolved_type = self::resolve_type( $type );
		$amount        = abs( $amount );

		// Promote legacy `$event_id` string to a synthetic Event so the
		// audit-log invariant ALWAYS holds - every wb_gam_points row gets
		// a matching wb_gam_events row regardless of how the caller invoked.
		if ( ! ( $event instanceof Event ) ) {
			$caller_event_id = (string) $event;
			$event           = new Event(
				array(
					// Honour caller-supplied event_id when present
					// (RedemptionEngine passes its own UUID so the
					// redemption row's event_id matches the audit row).
					// Pass at construction time - Event::event_id is
					// readonly and can't be overwritten afterwards.
					'event_id'   => '' !== $caller_event_id ? $caller_event_id : null,
					'action_id'  => $action_id,
					'user_id'    => $user_id,
					'point_type' => $resolved_type,
					'metadata'   => array(
						'points_cost'    => -$amount,
						'point_type'     => $resolved_type,
						'_legacy_caller' => 1,
					),
				)
			);
		}

		// A spend lowers the balance but not what the member earned (their level and rank).
		if ( $spend ) {
			$event->metadata['_spend'] = true;
		}

		$result = Transaction::run(
			function () use ( $user_id, $amount, $event, $resolved_type, $spend ) {
				global $wpdb;

				// Atomic balance check with row lock - prevents the TOCTOU
				// race where two concurrent debits both read balance=N,
				// both subtract, and the balance lands at N - 2*amount.
				$balance = self::lock_balance( $user_id, $resolved_type );

				if ( $balance < $amount ) {
					// A member spending more than they hold is ordinary: the caller answers it (400
					// wb_gam_redemption_insufficient). Only a system debit (refund, decay, admin
					// deduction) that cannot be covered is worth a warning in the log.
					if ( ! $spend ) {
						Log::warning(
							'PointsEngine::debit - insufficient balance',
							array(
								'user_id'    => $user_id,
								'action_id'  => $event->action_id,
								'requested'  => $amount,
								'balance'    => $balance,
								'point_type' => $resolved_type,
							)
						);
					}
					return array(
						'success' => false,
						'reason'  => 'insufficient_balance',
					);
				}

				// Audit-log invariant: every ledger row has a matching
				// events row. Persist the event FIRST so the points row's
				// FK target exists.
				if ( ! Engine::persist_event( $event ) ) {
					Log::error(
						'PointsEngine::debit - event persist failed',
						array(
							'user_id'  => $user_id,
							'event_id' => $event->event_id,
							'db_error' => $wpdb->last_error,
						)
					);
					return array(
						'success' => false,
						'reason'  => 'event_persist_failed',
					);
				}

				if ( ! self::insert_point_row( $event, -$amount, $resolved_type ) ) {
					// insert_point_row already logged.
					return array(
						'success' => false,
						'reason'  => 'ledger_write_failed',
					);
				}

				return array(
					'success'     => true,
					'event_id'    => $event->event_id,
					'new_balance' => $balance - $amount,
				);
			}
		);

		// A removal (deduction, decay, reversal) can lower the level; apply it now rather than on the
		// member's next award. Silent: LevelEngine announces only a climb.
		if ( ! $spend && ! empty( $result['success'] ) ) {
			LevelEngine::maybe_level_up( $user_id );
		}

		// A debit never fires `wb_gam_points_awarded` - BadgeEngine, ChallengeEngine and
		// NotificationBridge all listen for it, and firing it here would evaluate badges and
		// challenges against a removal and toast the member "points awarded" for points taken
		// away. But the leaderboard rank cache (LeaderboardEngine::get_user_rank()) is keyed on
		// the same object-cache stamp that hook bumps, so a debit with no award anywhere else on
		// the site in the next two minutes left a member's own rank strip showing their
		// pre-debit total until the cache's own TTL expired. Bump the stamp directly -- the one
		// side effect debit and award both need, without the other three.
		if ( ! empty( $result['success'] ) ) {
			LeaderboardEngine::invalidate_rows(); // Points changed, who is on the board did not (Basecamp 10570384111).
		}

		return $result;
	}

	/**
	 * Apply a delta to the materialised user-totals row.
	 *
	 * Atomic UPSERT - `INSERT ... ON DUPLICATE KEY UPDATE` so the row is
	 * created on first award and incremented on every subsequent write.
	 * Read path (get_total) does a single PK lookup against this table
	 * instead of SUM-aggregating the ledger.
	 *
	 * PUBLIC because surfaces that perform direct ledger inserts
	 * (PointTypeConversionService's atomic credit path) must explicitly
	 * keep the materialised total in lockstep - failing to call this after
	 * a direct INSERT would silently drift the cached balance from truth.
	 *
	 * Returns true on success, false when the UPSERT failed (the parent
	 * Transaction::run frame inspects this so the whole ledger-write
	 * sequence rolls back rather than committing a wb_gam_points row
	 * whose materialised total never reflected the change). Pre-1.4.1
	 * this method returned void and the failure was logged-and-forgotten,
	 * leaving stale balances visible for the user's lifetime until a
	 * manual backfill ran - audit/DATA-FLOW-AWARD-2026-05-27.md §G12.
	 *
	 * @param int    $user_id User affected.
	 * @param string $type    Resolved point-type slug.
	 * @param int    $delta   Signed delta to apply (positive for award, negative for debit).
	 * @return bool           True on success or no-op (delta=0); false when the UPSERT failed.
	 */
	public static function bump_user_total( int $user_id, string $type, int $delta, bool $spend = false ): bool {
		if ( 0 === $delta ) {
			return true;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- atomic UPSERT.
		$ok = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->prefix}wb_gam_user_totals (user_id, point_type, total, earned)
				 VALUES (%d, %s, %d, %d)
				 ON DUPLICATE KEY UPDATE total = total + VALUES(total), earned = earned + VALUES(earned)",
				$user_id,
				$type,
				$delta,
				$spend ? 0 : $delta // `earned` moves with every row except a spend.
			)
		);

		if ( false === $ok ) {
			Log::error(
				'PointsEngine::bump_user_total - UPSERT failed',
				array(
					'user_id'    => $user_id,
					'point_type' => $type,
					'delta'      => $delta,
					'db_error'   => $wpdb->last_error,
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * Cache key for a user/type balance lookup. Single source of truth so
	 * every read/write site uses the same key shape.
	 *
	 * @param int    $user_id User ID.
	 * @param string $type    Resolved point-type slug.
	 */
	public static function cache_key_total( int $user_id, string $type ): string {
		return "wb_gam_total_{$user_id}_{$type}";
	}

	/**
	 * Cache key for a user/type earned lookup.
	 *
	 * @param int    $user_id User ID.
	 * @param string $type    Resolved point-type slug.
	 */
	public static function cache_key_earned( int $user_id, string $type ): string {
		return "wb_gam_earned_{$user_id}_{$type}";
	}

	/**
	 * Points a member has earned: every ledger row except spends.
	 *
	 * Buying a reward or exchanging currency never lowers it; an admin deduction, decay or a
	 * reversed award does. Levels, leaderboards and point-milestone badges read this.
	 *
	 * @since 1.6.5
	 *
	 * @param int         $user_id User ID.
	 * @param string|null $type    Point type; null for the primary type.
	 * @return int
	 */
	public static function get_earned( int $user_id, ?string $type = null ): int {
		$type   = self::resolve_type( $type );
		$key    = self::cache_key_earned( $user_id, $type );
		$earned = wp_cache_get( $key, 'wb_gamification' );
		if ( false === $earned ) {
			global $wpdb;
			$earned = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT earned FROM {$wpdb->prefix}wb_gam_user_totals WHERE user_id = %d AND point_type = %s",
					$user_id,
					$type
				)
			);
			wp_cache_set( $key, $earned, 'wb_gamification', 300 );
		}
		return (int) $earned;
	}

	/**
	 * Start a member's earned points over (the admin "reset points" action).
	 *
	 * After the balancing debit, the member's past spends are all that is left between balance and
	 * earned, so they are reclassified as ordinary history: both are zero, and `earned` still equals
	 * the sum of the member's non-spend rows.
	 *
	 * @since 1.6.5
	 *
	 * @param int         $user_id User ID.
	 * @param string|null $type    Point type; null for the primary type.
	 * @return void
	 */
	public static function reset_earned( int $user_id, ?string $type = null ): void {
		global $wpdb;
		$type = self::resolve_type( $type );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wb_gam_points SET is_spend = 0 WHERE user_id = %d AND point_type = %s AND is_spend = 1", $user_id, $type ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wb_gam_user_totals SET earned = total WHERE user_id = %d AND point_type = %s", $user_id, $type ) );
		wp_cache_delete( self::cache_key_earned( $user_id, $type ), 'wb_gamification' );
	}

	// ── Legacy / public API ────────────────────────────────────────────────────

	/**
	 * Process a registered action - legacy entry point.
	 *
	 * Creates an Event and routes through Engine::process() so all award
	 * paths share the same pipeline.
	 *
	 * @param string $action_id Action ID.
	 * @param int    $user_id   User to award.
	 * @param int    $object_id Optional context object (post_id, comment_id, etc.).
	 * @return bool             True if points were awarded.
	 */
	public static function process_action( string $action_id, int $user_id, int $object_id = 0 ): bool {
		return Engine::process(
			new Event(
				array(
					'action_id' => $action_id,
					'user_id'   => $user_id,
					'object_id' => $object_id,
				)
			)
		);
	}

	/**
	 * Manually award points to a user.
	 *
	 * Bypasses cooldown/cap checks (it's a manual, admin-controlled award).
	 * Carries the points value in metadata so Engine can read it when the
	 * action_id is not in the Registry.
	 *
	 * @param int         $user_id   User to award.
	 * @param string      $action_id Action context (use 'manual' for admin awards).
	 * @param int         $points    Points to award.
	 * @param int         $object_id Optional context object.
	 * @param string|null $type   Optional currency slug. Defaults to primary.
	 * @param bool        $force     Skip the earning-exclusion gate. True only for
	 *                               deliberate admin / CLI grants where an operator
	 *                               explicitly chose the recipient.
	 * @return bool
	 */
	public static function award( int $user_id, string $action_id, int $points, int $object_id = 0, ?string $type = null, bool $force = false, bool $spend = false ): bool {
		if ( $points <= 0 || $user_id <= 0 ) {
			return false;
		}

		// Earning exclusion. award() is the direct entry point for automatic
		// rewards (login bonus, community-challenge bonus, approved submissions)
		// that don't pass through Engine::process's rate-limit gate, so the
		// exclusion is enforced here too. Deliberate admin/CLI grants pass
		// $force = true to override.
		if ( ! $force && ! self::user_can_earn( $user_id ) ) {
			/** This filter is documented in src/Engine/PointsEngine.php - see wb_gam_award_skipped. */
			do_action( 'wb_gam_award_skipped', $user_id, $action_id, 'excluded', array() );
			return false;
		}

		$metadata = array(
			'points' => $points,
			'manual' => true,
		);
		if ( null !== $type && '' !== $type ) {
			$metadata['point_type'] = self::resolve_type( $type );
		}
		if ( $spend ) {
			$metadata['_spend'] = true; // A spend's refund: back to the balance, not to earned.
		}

		return Engine::process(
			new Event(
				array(
					'action_id' => $action_id,
					'user_id'   => $user_id,
					'object_id' => $object_id,
					'metadata'  => $metadata,
				)
			)
		);
	}

	/**
	 * Award the same number of points to many users in one round-trip.
	 *
	 * For bulk-import scenarios (LMS course completion of 5000 students,
	 * BP group sync, CSV import). Inserts both event-log and points-ledger
	 * rows via batched multi-VALUES INSERT instead of N round-trips.
	 *
	 * Bypasses rate-limit / cooldown checks - caller is admin-controlled.
	 * Does NOT fire `wb_gam_points_awarded` per row (to avoid
	 * stampeding badge / streak / level evaluations); fires the bulk hook
	 * `wb_gam_points_awarded_batch` once with the user-id list.
	 *
	 * @param int[]       $user_ids  Users to award. Duplicates allowed.
	 * @param string      $action_id Action context label (e.g. 'csv_import').
	 * @param int         $points    Points awarded to each user.
	 * @param string|null $type      Optional currency slug. Defaults to primary.
	 * @param bool        $force     Skip the earning-exclusion filter. True only
	 *                               for deliberate admin / CLI bulk grants.
	 * @return int                   Number of ledger rows inserted (0 on failure).
	 */
	public static function award_batch( array $user_ids, string $action_id, int $points, ?string $type = null, bool $force = false ): int {
		if ( empty( $user_ids ) || $points <= 0 ) {
			return 0;
		}
		$user_ids = array_values( array_filter( $user_ids, static fn( $u ) => (int) $u > 0 ) );

		// Drop excluded members (roles, explicit accounts, Members > Exclude) unless this is a
		// deliberate admin grant. One meta-cache prime for the batch keeps it to one round-trip
		// (Basecamp 10565467063: Bulk Award paid members excluded on the Members screen).
		if ( ! $force ) {
			update_meta_cache( 'user', array_map( 'intval', $user_ids ) );
			// $user_ids is one batch, not the site. Asking "is this member excluded?" per row is
			// a cached lookup each; building the whole excluded set to diff against was what
			// pulled 100k ids into memory.
			$user_ids = array_values(
				array_filter(
					$user_ids,
					static fn( $uid ) => ! self::is_excluded_user( (int) $uid )
				)
			);
		}

		if ( empty( $user_ids ) ) {
			return 0;
		}

		global $wpdb;
		$type    = self::resolve_type( $type );
		$now_utc = gmdate( 'Y-m-d H:i:s' );

		// Chunk to keep packet size under MySQL's max_allowed_packet (default 64MB
		// covers ~500k rows; 5000 is the conservative ceiling for shared hosts).
		$chunks = array_chunk( $user_ids, 5000 );
		$total  = 0;

		foreach ( $chunks as $chunk ) {
			$event_rows  = array();
			$point_rows  = array();
			$event_ph    = array();
			$point_ph    = array();
			$event_args  = array();
			$point_args  = array();
			$ids_for_evt = array();

			foreach ( $chunk as $uid ) {
				$uid                      = (int) $uid;
				$event_id                 = wp_generate_uuid4();
				$ids_for_evt[ $event_id ] = $uid;

				$event_ph[]   = '(%s, %d, %d, %s, %s, %s, %s, %s)';
				$event_args[] = $event_id;
				$event_args[] = $uid;
				$event_args[] = 0; // object_id
				$event_args[] = $action_id;
				$event_args[] = wp_json_encode(
					array(
						'points'     => $points,
						'manual'     => true,
						'batch'      => true,
						'point_type' => $type,
					)
				);
				$event_args[] = $type;
				$event_args[] = ''; // site_id
				$event_args[] = $now_utc;

				$point_ph[]   = '(%s, %d, %s, %d, %s, %d, %s)';
				$point_args[] = $event_id;
				$point_args[] = $uid;
				$point_args[] = $action_id;
				$point_args[] = $points;
				$point_args[] = $type;
				$point_args[] = 0; // object_id
				$point_args[] = $now_utc;
			}

			// Atomic chunk: events + points + user_totals UPSERT all in one
			// transaction. Without this, a partial failure (max_allowed_packet
			// exceeded, connection drop, FK constraint) leaves orphan rows in
			// either table. Every chunk either fully commits or fully rolls back.
			$wpdb->query( 'START TRANSACTION' );

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk INSERT, single statement, parameterized via prepare().
			$events_ok = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->prefix}wb_gam_events (id, user_id, object_id, action_id, metadata, point_type, site_id, created_at) VALUES " . implode( ',', $event_ph ),
					...$event_args
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( false === $events_ok ) {
				$wpdb->query( 'ROLLBACK' );
				Log::error(
					'PointsEngine::award_batch - events INSERT failed',
					array(
						'chunk_size' => count( $chunk ),
						'db_error'   => $wpdb->last_error,
					)
				);
				continue;
			}

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk INSERT, single statement.
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->prefix}wb_gam_points (event_id, user_id, action_id, points, point_type, object_id, created_at) VALUES " . implode( ',', $point_ph ),
					...$point_args
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( false === $inserted ) {
				$wpdb->query( 'ROLLBACK' );
				Log::error(
					'PointsEngine::award_batch - points INSERT failed',
					array(
						'chunk_size' => count( $chunk ),
						'db_error'   => $wpdb->last_error,
					)
				);
				continue;
			}

			// Bulk-update materialised user-totals - group duplicate UIDs first
			// (chunk may contain the same uid N times for an N-point award).
			$counts      = array_count_values( array_map( 'intval', $chunk ) );
			$totals_ph   = array();
			$totals_args = array();
			foreach ( $counts as $uid => $count ) {
				$totals_ph[]   = '(%d, %s, %d, %d)';
				$totals_args[] = $uid;
				$totals_args[] = $type;
				$totals_args[] = $points * $count;
				$totals_args[] = $points * $count;
			}
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk UPSERT.
			$totals_ok = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->prefix}wb_gam_user_totals (user_id, point_type, total, earned) VALUES " . implode( ',', $totals_ph ) .
					' ON DUPLICATE KEY UPDATE total = total + VALUES(total), earned = earned + VALUES(earned)',
					...$totals_args
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( false === $totals_ok ) {
				$wpdb->query( 'ROLLBACK' );
				Log::error(
					'PointsEngine::award_batch - user_totals UPSERT failed',
					array(
						'chunk_size' => count( $chunk ),
						'db_error'   => $wpdb->last_error,
					)
				);
				continue;
			}

			$wpdb->query( 'COMMIT' );
			$total += (int) $inserted;

			// Bust the per-type total cache for every affected user. One
			// wp_cache_delete per UID is unavoidable with the per-key shape;
			// O(n) on chunk size, but free without a remote roundtrip on
			// most object-cache backends.
			foreach ( array_keys( $counts ) as $uid ) {
				wp_cache_delete( self::cache_key_total( (int) $uid, $type ), 'wb_gamification' );
				wp_cache_delete( self::cache_key_earned( (int) $uid, $type ), 'wb_gamification' );
			}
		}

		/**
		 * Fires once after a batch award completes.
		 *
		 * Use this to schedule async badge/level recompute for the affected
		 * users instead of running them per-row inside the hot loop.
		 *
		 * @param int[]  $user_ids  Users awarded.
		 * @param string $action_id Action context.
		 * @param int    $points    Points per user.
		 * @param string $type      Currency slug.
		 * @param int    $total     Ledger rows inserted.
		 */
		do_action( 'wb_gam_points_awarded_batch', $user_ids, $action_id, $points, $type, $total );

		return $total;
	}

	// ── Penalties ─────────────────────────────────────────────────────────────

	/**
	 * Take points away for a penalty action (a registered action with `penalty => true`).
	 *
	 * The amount is the action's points setting, capped at what the member holds: a penalty never
	 * drives the balance below zero, and a member with nothing to lose loses nothing. What was
	 * actually taken is the ledger row, and the amount asked for travels in the event metadata
	 * (`penalty_requested`), so a later reversal gives back exactly what was taken.
	 *
	 * @param Event $event  The event being processed (user, action, object, resolved point type).
	 * @param int   $amount Points the action asks for, a positive number.
	 * @return bool True when points were taken.
	 */
	public static function penalize( Event $event, int $amount ): bool {
		if ( $amount <= 0 || $event->user_id <= 0 ) {
			return false;
		}

		$type = self::resolve_type( $event->point_type );
		$take = min( $amount, self::get_total( $event->user_id, $type ) );
		if ( $take <= 0 ) {
			/** This filter is documented in src/Engine/PointsEngine.php - see wb_gam_award_skipped. */
			do_action( 'wb_gam_award_skipped', $event->user_id, $event->action_id, 'no_balance', array( 'requested' => $amount ) );
			return false;
		}

		$event->metadata['penalty_requested'] = $amount;
		$result                               = self::debit( $event->user_id, $take, $event->action_id, $event, $type );

		return ! empty( $result['success'] );
	}

	// ── Read methods ──────────────────────────────────────────────────────────

	/**
	 * Get total points for a user, optionally scoped to a single point type.
	 *
	 * @param int         $user_id User ID to look up.
	 * @param string|null $type    Optional point-type slug. Defaults to primary type.
	 * @return int Total points balance.
	 */
	public static function get_total( int $user_id, ?string $type = null ): int {
		$type      = self::resolve_type( $type );
		$cache_key = self::cache_key_total( $user_id, $type );
		$cached    = wp_cache_get( $cache_key, 'wb_gamification' );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		global $wpdb;
		// Read from the materialised user-totals table - single-row PK lookup,
		// O(log n) instead of full-aggregation O(rows-per-user). Falls back to
		// SUM only when the row is missing (covers the brief window between a
		// fresh install and the user's first award, plus any backfill drift).
		$total = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT total FROM {$wpdb->prefix}wb_gam_user_totals
				  WHERE user_id = %d AND point_type = %s",
				$user_id,
				$type
			)
		);

		if ( null === $total ) {
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(points), 0)
					   FROM {$wpdb->prefix}wb_gam_points
					  WHERE user_id = %d AND point_type = %s",
					$user_id,
					$type
				)
			);
		} else {
			$total = (int) $total;
		}

		wp_cache_set( $cache_key, $total, 'wb_gamification', 300 );

		return $total;
	}

	/**
	 * Warm the get_total() cache for many users in one round-trip.
	 *
	 * Any surface that renders a points figure per row (BP member
	 * directory, leaderboard, member lists, REST list endpoints) would
	 * otherwise call get_total() per user and hit the DB N times. Calling
	 * this once with the page's user IDs collapses that to at most TWO
	 * queries (materialised totals + a single SUM fallback for users whose
	 * row hasn't materialised yet) and seeds the exact per-user cache key
	 * get_total() reads - so every subsequent get_total() in the request is
	 * a cache hit. Safe to call repeatedly; missing users are primed to 0.
	 *
	 * @param int[]       $user_ids Users to prime.
	 * @param string|null $type     Point type slug; defaults to primary.
	 * @return void
	 */
	public static function prime_totals( array $user_ids, ?string $type = null ): void {
		$type = self::resolve_type( $type );
		$ids  = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static fn( $id ) => $id > 0 ) ) );
		if ( empty( $ids ) ) {
			return;
		}

		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// Materialised totals - single PK-range read.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is built from an int count; all values pass through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, total, earned FROM {$wpdb->prefix}wb_gam_user_totals
				  WHERE point_type = %s AND user_id IN ( $placeholders )",
				array_merge( array( $type ), $ids )
			),
			OBJECT_K
		);

		$missing = array();
		foreach ( $ids as $uid ) {
			if ( isset( $rows[ $uid ] ) ) {
				wp_cache_set( self::cache_key_earned( $uid, $type ), (int) $rows[ $uid ]->earned, 'wb_gamification', 300 );
				wp_cache_set( self::cache_key_total( $uid, $type ), (int) $rows[ $uid ]->total, 'wb_gamification', 300 );
			} else {
				$missing[] = $uid;
			}
		}

		// SUM fallback for users without a materialised row - one query for
		// the whole missing set, mirroring get_total()'s own fallback.
		if ( ! empty( $missing ) ) {
			$mp = implode( ',', array_fill( 0, count( $missing ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $mp is built from an int count; all values pass through prepare().
			$sums = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT user_id, COALESCE(SUM(points),0) total FROM {$wpdb->prefix}wb_gam_points
					  WHERE point_type = %s AND user_id IN ( $mp )
					  GROUP BY user_id",
					array_merge( array( $type ), $missing )
				),
				OBJECT_K
			);
			foreach ( $missing as $uid ) {
				$val = isset( $sums[ $uid ] ) ? (int) $sums[ $uid ]->total : 0;
				wp_cache_set( self::cache_key_total( $uid, $type ), $val, 'wb_gamification', 300 );
			}
		}
	}

	/**
	 * Get every per-type balance for a user as a slug => total map.
	 *
	 * Single SQL aggregation across all types - used by Hub block, member
	 * profile, and the GET /members/{id}/points multi-currency response.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,int> Map of type-slug => integer balance.
	 */
	public static function get_totals_by_type( int $user_id ): array {
		global $wpdb;

		// Read from the materialised user_totals table - same source of truth
		// as get_total(). Without this, after LogPruner runs the multi-currency
		// breakdown returns lower numbers than the single-type read, causing
		// inconsistent UI between the hub tile (uses materialised) and the
		// privacy export / REST points_by_type (was using live SUM).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single PK-prefix lookup; result is small.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT point_type, total
				   FROM {$wpdb->prefix}wb_gam_user_totals
				  WHERE user_id = %d",
				$user_id
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['point_type'] ] = (int) $row['total'];
		}
		return $out;
	}

	/**
	 * Whether a member holds this action's award for this object right now.
	 *
	 * Net of reversals: an award whose content was removed no longer counts, so a post that is
	 * trashed and published again earns again, while an edit or a re-approval of live content does not.
	 *
	 * @param int    $user_id   User ID.
	 * @param string $action_id Action ID.
	 * @param int    $object_id Object ID.
	 * @return bool
	 */
	private static function has_object_award( int $user_id, string $action_id, int $object_id ): bool {
		global $wpdb;
		// A non-zero net: an award stands as a positive sum, a penalty as a negative one, and either
		// is zero once it has been undone.
		return 0 !== (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(points), 0) FROM {$wpdb->prefix}wb_gam_points WHERE user_id = %d AND action_id IN (%s, %s, %s) AND object_id = %d",
				$user_id,
				$action_id,
				$action_id . self::REMOVED_SUFFIX,
				$action_id . self::RESTORED_SUFFIX,
				$object_id
			)
		);
	}

	/**
	 * Does the member still hold points from this action (awards net of reversals)?
	 *
	 * @param int    $user_id   Member.
	 * @param string $action_id Action id.
	 */
	private static function has_net_award( int $user_id, string $action_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live ledger read in the award gate.
		return 0 < (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(points), 0) FROM {$wpdb->prefix}wb_gam_points WHERE user_id = %d AND action_id IN (%s, %s, %s)",
				$user_id,
				$action_id,
				$action_id . self::REMOVED_SUFFIX,
				$action_id . self::RESTORED_SUFFIX
			)
		);
	}

	/**
	 * Option holding when per-object tracking started (UTC), set by the 1.6.8 upgrade on sites that
	 * already had points. Absent on fresh installs.
	 */
	public const OBJECT_AWARDS_SINCE_OPTION = 'wb_gam_object_awards_since';

	/**
	 * Was this object created before 1.6.8, when awards did not record their object?
	 *
	 * Content created before per-object tracking started counts as already paid, so unpublishing
	 * and publishing an old post, or unapproving and approving an old comment, never pays it again
	 * (owner decision, 17 Nov 2026: old content never pays again). Only actions that declare
	 * `object_date` (WordPress posts and comments, Listora listings and needs) are checked.
	 *
	 * ponytail: a comment written before the update but still pending then is not paid when it is
	 * approved after it. WordPress keeps no approval date to tell it apart.
	 *
	 * @since 1.6.8
	 *
	 * @param array<string, mixed> $action    Action definition.
	 * @param int                  $object_id Object id.
	 * @return bool
	 */
	private static function is_legacy_object( array $action, int $object_id ): bool {
		$since = (string) get_option( self::OBJECT_AWARDS_SINCE_OPTION, '' );
		if ( '' === $since || ! isset( $action['object_date'] ) || ! is_callable( $action['object_date'] ) ) {
			return false;
		}
		$created = (string) call_user_func( $action['object_date'], $object_id );
		return '' !== $created && ! str_starts_with( $created, '0000' ) && $created < $since;
	}

	/**
	 * Has this member been paid for this object before the award just made?
	 *
	 * True when a once-per-object action paid again after its points were taken back (a post
	 * trashed and published again). Counters that follow awards (challenge progress) use it so the
	 * same object counts once, the way {@see get_action_count()} counts it.
	 *
	 * @since 1.6.8
	 *
	 * @param int    $user_id   Member.
	 * @param string $action_id Action id.
	 * @param int    $object_id Object id.
	 * @return bool
	 */
	public static function is_repeat_object_award( int $user_id, string $action_id, int $object_id ): bool {
		global $wpdb;
		$action = Registry::get_action( $action_id );
		if ( $object_id <= 0 || null === $action || ! isset( $action['once_per_object'] ) ) {
			return false;
		}
		return 1 < (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_points WHERE user_id = %d AND action_id = %s AND object_id = %d AND points > 0",
				$user_id,
				$action_id,
				$object_id
			)
		);
	}

	/**
	 * Has this member ever been paid by this action for this object, also when it was taken back since?
	 *
	 * @since 1.7.4
	 *
	 * @param int    $user_id   Member.
	 * @param string $action_id Action id.
	 * @param int    $object_id Object id.
	 * @return bool
	 */
	public static function was_paid_for_object( int $user_id, string $action_id, int $object_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- decides an award, must read the live ledger.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->prefix}wb_gam_points WHERE user_id = %d AND action_id = %s AND object_id = %d AND points > 0 LIMIT 1",
				$user_id,
				$action_id,
				$object_id
			)
		);
	}

	/**
	 * Take back the points awarded for content that was removed (trashed, marked spam, deleted).
	 *
	 * For every member and point type still holding an award for one of these objects, one
	 * `{action}_removed` row takes back exactly what they hold, even when that leaves the balance
	 * below zero. Idempotent: what is already taken back nets to zero, so trash then permanent delete
	 * takes the points once. Badges and action counts stay; points, level and rank move. Awards made
	 * before 1.6.8 carry no object id and are left alone.
	 *
	 * @since 1.6.8
	 *
	 * @param array<string, int[]> $targets Action id => ids of the removed objects.
	 * @return int Rows written.
	 */
	public static function reverse_object_awards( array $targets ): int {
		return self::settle_object_awards( $targets, true );
	}

	/**
	 * Give back the points taken by {@see reverse_object_awards()} when the content returns
	 * (untrashed, marked not spam).
	 *
	 * Only where the award is currently taken back (net <= 0), and only up to the member's latest
	 * award for the object, so trash/restore cycles and a re-publish between them can never pay
	 * more than one award. Content whose award hook pays again on the way back in is skipped.
	 *
	 * @since 1.6.8
	 *
	 * @param array<string, int[]> $targets Action id => ids of the returned objects.
	 * @return int Awards given back.
	 */
	public static function restore_object_awards( array $targets ): int {
		return self::settle_object_awards( $targets, false );
	}

	/**
	 * Skip reversals for a member whose account is being deleted.
	 *
	 * Deleting a member deletes their content, which would write a reversal for every post they
	 * made just before their whole ledger is purged ({@see MemberData::on_user_deleted()}).
	 *
	 * @since 1.6.8
	 *
	 * @param int $user_id Member being deleted.
	 * @return void
	 */
	public static function skip_reversals_for( int $user_id ): void {
		self::$deleting_users[ $user_id ] = true;
	}

	/**
	 * Object ids of a member's awards for one action whose event recorded a metadata value.
	 *
	 * For a `reverse_on` whose partner hook names the parent, not the awarded objects: a deleted
	 * post takes back the reactions its author was paid for, though the reactors are gone with the
	 * reaction rows. Read from the member's own events (idx_user_action), then matched exactly.
	 *
	 * @since 1.7.0
	 *
	 * @param int    $user_id    Member who was paid.
	 * @param string $action_id  Action id.
	 * @param string $meta_key   Metadata key the action's metadata_callback writes.
	 * @param int    $meta_value Value to match.
	 * @return int[] Object ids to hand to {@see reverse_object_awards()}.
	 */
	public static function object_ids_by_meta( int $user_id, string $action_id, string $meta_key, int $meta_value ): array {
		global $wpdb;
		if ( $user_id <= 0 || $meta_value <= 0 ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write path (a reversal), must read the live ledger.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT object_id, metadata FROM {$wpdb->prefix}wb_gam_events WHERE user_id = %d AND action_id = %s AND object_id IS NOT NULL AND metadata LIKE %s",
				$user_id,
				$action_id,
				'%' . $wpdb->esc_like( '"' . $meta_key . '":' . $meta_value ) . '%'
			),
			ARRAY_A
		);
		$ids  = array();
		foreach ( $rows as $row ) {
			$meta = json_decode( (string) ( $row['metadata'] ?? '' ), true );
			// LIKE also matches 12 inside 123: keep exact matches only.
			if ( is_array( $meta ) && (int) ( $meta[ $meta_key ] ?? 0 ) === $meta_value ) {
				$ids[ (int) $row['object_id'] ] = true;
			}
		}
		return array_keys( $ids );
	}

	/**
	 * Reverse or restore: read the object's rows FOR UPDATE and write the difference, in one transaction.
	 *
	 * Reverse and restore share this one locked read-then-write, so two of them for the same object
	 * (two untrash requests, a hook firing twice, trash racing untrash) run one after the other and
	 * the second sees the first's row.
	 *
	 * @param array<string, int[]> $targets Action id => object ids.
	 * @param bool                 $reverse True to take back, false to give back.
	 * @return int Rows written.
	 */
	private static function settle_object_awards( array $targets, bool $reverse ): int {
		// One indexed read first, and nothing more when there is nothing to do (most deletes). Outside
		// a transaction its row locks end with the statement.
		if ( ! self::object_award_deltas( self::object_award_rows( $targets ), $reverse ) ) {
			return 0;
		}

		$users   = array();
		$written = (int) Transaction::run(
			static function () use ( $targets, $reverse, &$users ) {
				$written = 0;
				foreach ( self::object_award_deltas( self::object_award_rows( $targets ), $reverse ) as $row ) {
					$event = new Event(
						array(
							'action_id'  => $row['action_id'] . ( $reverse ? self::REMOVED_SUFFIX : self::RESTORED_SUFFIX ),
							'user_id'    => $row['user_id'],
							'object_id'  => $row['object_id'],
							'point_type' => $row['point_type'],
							'metadata'   => array( 'point_type' => $row['point_type'] ),
						)
					);
					// Written straight to the ledger, past award()'s earning gates (exclusion, caps,
					// cooldown): a restore must return exactly what the reversal took, or a member at a
					// daily cap would lose points for their own restored content. Safe only because the
					// delta was computed under this lock from the ledger itself; no caller supplies it.
					if ( ! Engine::persist_event( $event ) || ! self::insert_point_row( $event, $row['delta'], $row['point_type'] ) ) {
						return false; // Roll back every row: all or nothing.
					}
					$users[ $row['user_id'] ] = true;
					++$written;
				}
				return $written;
			}
		);

		if ( $written > 0 ) {
			// Same tail as debit(): the level follows the balance either way (a drop is silent), and
			// the rank cache is busted without firing the award hook (no "points awarded" toast, no
			// badge re-evaluation: badges stay as they were).
			foreach ( array_keys( $users ) as $user_id ) {
				LevelEngine::maybe_level_up( (int) $user_id );
			}
			LeaderboardEngine::invalidate_rows(); // Points changed, who is on the board did not (Basecamp 10570384111).
		}

		return $written;
	}

	/**
	 * The rows to write: what each member still holds (reverse), or what was taken back (restore).
	 *
	 * Restore aims at the member's latest award for the object, never at the sum of every award it
	 * ever had: published, trashed, published again, trashed and restored gives back one award.
	 *
	 * @param array $rows    From {@see object_award_rows()}.
	 * @param bool  $reverse True to take back, false to give back.
	 * @return array<int, array{action_id: string, object_id: int, user_id: int, point_type: string, delta: int}>
	 */
	private static function object_award_deltas( array $rows, bool $reverse ): array {
		$out = array();
		foreach ( $rows as $row ) {
			// A point type deleted since the award would fall back to the primary one: leave it.
			if ( self::resolve_type( $row['point_type'] ) !== $row['point_type'] ) {
				continue;
			}
			if ( $reverse ) {
				// An award is taken back (never below nothing); a penalty is given back.
				$standing = $row['last_award'] < 0 ? min( 0, $row['net'] ) : max( 0, $row['net'] );
				$delta    = isset( self::$deleting_users[ $row['user_id'] ] ) ? 0 : -$standing;
			} else {
				// Back to exactly one award (the latest), never the sum of every award the object had.
				$delta = $row['net'] <= 0 && $row['last_award'] > 0 ? $row['last_award'] - $row['net'] : 0;
			}
			if ( 0 !== $delta ) {
				$out[] = array_merge( $row, array( 'delta' => $delta ) );
			}
		}
		return $out;
	}

	/**
	 * Each member's standing for each target object, per point type: net held and latest award.
	 *
	 * Reads the individual rows (a handful per object) in id order, so the latest award is known.
	 * Always a locking read: inside settle_object_awards()' transaction the rows stay locked until
	 * the write commits; outside one (the cheap first check) the locks end with the statement. One
	 * literal query, no SQL assembled from a flag.
	 *
	 * @param array<string, int[]> $targets Action id => object ids.
	 * @return array<int, array{action_id: string, object_id: int, user_id: int, point_type: string, net: int, last_award: int}>
	 */
	private static function object_award_rows( array $targets ): array {
		global $wpdb;

		$base_of    = array();
		$object_ids = array();
		foreach ( $targets as $action_id => $ids ) {
			foreach ( array( '', self::REMOVED_SUFFIX, self::RESTORED_SUFFIX ) as $suffix ) {
				$base_of[ $action_id . $suffix ] = (string) $action_id;
			}
			foreach ( (array) $ids as $id ) {
				if ( (int) $id > 0 ) {
					$object_ids[ (int) $id ] = true;
				}
			}
		}
		if ( ! $base_of || ! $object_ids ) {
			return array();
		}

		$ids  = array_keys( $object_ids );
		$acts = array_keys( $base_of );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built from counts; idx_action_object serves the read.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id, point_type, action_id, object_id, points
				   FROM {$wpdb->prefix}wb_gam_points
				  WHERE action_id IN (" . implode( ',', array_fill( 0, count( $acts ), '%s' ) ) . ')
				    AND object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')
				  ORDER BY id FOR UPDATE',
				array_merge( $acts, $ids )
			),
			ARRAY_A
		);
		// phpcs:enable

		$out = array();
		foreach ( $rows as $row ) {
			$base_id = $base_of[ (string) $row['action_id'] ] ?? '';
			$object  = (int) $row['object_id'];
			// The read spans every target pair; keep only the pairs actually asked for.
			if ( '' === $base_id || ! in_array( $object, array_map( 'intval', (array) $targets[ $base_id ] ), true ) ) {
				continue;
			}
			$key                 = $base_id . '|' . $object . '|' . (int) $row['user_id'] . '|' . $row['point_type'];
			$out[ $key ]         = $out[ $key ] ?? array(
				'action_id'  => $base_id,
				'object_id'  => $object,
				'user_id'    => (int) $row['user_id'],
				'point_type' => (string) $row['point_type'],
				'net'        => 0,
				'last_award' => 0,
			);
			$out[ $key ]['net'] += (int) $row['points'];
			if ( $base_id === $row['action_id'] ) {
				$out[ $key ]['last_award'] = (int) $row['points'];
			}
		}

		return array_values( $out );
	}

	/**
	 * Get how many times a user has performed a specific action.
	 *
	 * Pass `$type = null` (default) for all-type count; pass a slug to scope
	 * to one currency. Per-type scoping is what makes the non-repeatable
	 * check work correctly under multi-currency.
	 *
	 * @param int         $user_id   User ID to check.
	 * @param string      $action_id Action ID to count.
	 * @param string|null $type      Optional point-type filter. Null = all types.
	 * @return int Number of times the action has been performed.
	 */
	public static function get_action_count( int $user_id, string $action_id, ?string $type = null ): int {
		global $wpdb;

		// An action earned once per object counts each object once: a post trashed and published
		// again earns again (its points were taken back) but is still one post toward "publish 10
		// posts". Rows from before 1.6.8 have no object id and each still counts.
		$action = Registry::get_action( $action_id );
		$count  = null !== $action && isset( $action['once_per_object'] )
			? 'COUNT(DISTINCT object_id) + COALESCE(SUM(object_id IS NULL), 0)'
			: 'COUNT(*)';

		// Actions that declare `counts_as` this one are the same thing by another path (a comment
		// approved from moderation is still a comment), so they count here too, each object once.
		$ids = Registry::actions_counting_as( $action_id );
		$in  = implode( ',', array_fill( 0, count( $ids ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $count is one of two literals above; $in is only %s placeholders.
		if ( null !== $type && '' !== $type ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT {$count} FROM {$wpdb->prefix}wb_gam_points
					 WHERE user_id = %d AND action_id IN ({$in}) AND point_type = %s",
					$user_id,
					...$ids,
					...array( $type )
				)
			);
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT {$count} FROM {$wpdb->prefix}wb_gam_points WHERE user_id = %d AND action_id IN ({$in})",
				$user_id,
				...$ids
			)
		);
		// phpcs:enable
	}

	/**
	 * Get recent point transactions for a user, newest first.
	 *
	 * Pass `$type = null` (default) to return entries across every point type.
	 * Pass a specific slug to scope to one currency.
	 *
	 * @param int         $user_id User ID to look up.
	 * @param int         $limit   Maximum rows to return (1–100).
	 * @param string|null $type    Optional point-type filter. Null = all types.
	 * @return array<int, array{action_id: string, points: int, point_type: string, created_at: string}>
	 */
	public static function get_history( int $user_id, int $limit = 20, ?string $type = null ): array {
		global $wpdb;

		$limit = max( 1, min( 100, $limit ) );

		if ( null !== $type && '' !== $type ) {
			$resolved = self::resolve_type( $type );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- HISTORY_NOTE_COLUMN is a fixed class constant, never user input.
					'SELECT p.action_id, p.points, p.point_type, p.created_at, ' . self::HISTORY_NOTE_COLUMN . "
					   FROM {$wpdb->prefix}wb_gam_points p
					   LEFT JOIN {$wpdb->prefix}wb_gam_events e ON e.id = p.event_id
					  WHERE p.user_id = %d AND p.point_type = %s
					  ORDER BY p.created_at DESC
					  LIMIT %d",
					$user_id,
					$resolved,
					$limit
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- HISTORY_NOTE_COLUMN is a fixed class constant, never user input.
					'SELECT p.action_id, p.points, p.point_type, p.created_at, ' . self::HISTORY_NOTE_COLUMN . "
					   FROM {$wpdb->prefix}wb_gam_points p
					   LEFT JOIN {$wpdb->prefix}wb_gam_events e ON e.id = p.event_id
					  WHERE p.user_id = %d
					  ORDER BY p.created_at DESC
					  LIMIT %d",
					$user_id,
					$limit
				),
				ARRAY_A
			);
		}

		return array_map( array( __CLASS__, 'with_history_message' ), $rows ?: array() );
	}

	/**
	 * The event column a history query selects so a hand award's note can be shown.
	 *
	 * Only hand awards and deductions carry a staff note; for every other row the metadata is not
	 * selected at all, so nothing else an event stores can reach a member's history.
	 */
	public const HISTORY_NOTE_COLUMN = "CASE WHEN p.action_id IN ( 'manual_award', 'manual_admin_deduct' ) THEN e.metadata END AS note_metadata";

	/**
	 * Longest note a history row carries.
	 */
	private const HISTORY_NOTE_MAX = 500;

	/**
	 * Turn the selected event metadata into the row's `message` and drop the raw column.
	 *
	 * The note is kept as text; the surface that prints it escapes it. Used by every surface that lists
	 * history (the block, the shortcode, the REST endpoint) so they read one rule.
	 *
	 * @param array<string, mixed> $row A history row selected with HISTORY_NOTE_COLUMN.
	 * @return array<string, mixed> The row with `message` and without `note_metadata`.
	 */
	public static function with_history_message( array $row ): array {
		$meta = $row['note_metadata'] ?? null;
		unset( $row['note_metadata'] );

		$row['message'] = '';
		$data           = is_string( $meta ) && '' !== $meta ? json_decode( $meta, true ) : null;
		if ( is_array( $data ) ) {
			$text = trim( (string) ( $data['note'] ?? '' ) );
			if ( '' === $text ) {
				$text = trim( (string) ( $data['reason'] ?? '' ) );
			}
			$row['message'] = mb_substr( $text, 0, self::HISTORY_NOTE_MAX );
		}

		return $row;
	}

	// ── Private rate-limit helpers ────────────────────────────────────────────

	/**
	 * Check whether a user is within the cooldown window for an action.
	 *
	 * Scoped by point_type so two currencies with the same action don't
	 * inherit each other's cooldown.
	 *
	 * @param int    $user_id          User to check.
	 * @param string $action_id        Action to check.
	 * @param int    $cooldown_seconds Cooldown duration in seconds.
	 * @param string $type             Resolved point-type slug.
	 * @return bool True if the user is still within the cooldown period.
	 */
	private static function is_on_cooldown( int $user_id, string $action_id, int $cooldown_seconds, string $type ): bool {
		global $wpdb;

		$last = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT created_at FROM {$wpdb->prefix}wb_gam_points
				WHERE user_id = %d AND action_id = %s AND point_type = %s
				ORDER BY created_at DESC LIMIT 1",
				$user_id,
				$action_id,
				$type
			)
		);

		if ( ! $last ) {
			return false;
		}

		// created_at is UTC.
		return ( time() - strtotime( $last . ' UTC' ) ) < $cooldown_seconds;
	}

	/**
	 * Count how many times a user has performed an action today (site timezone).
	 *
	 * Scoped by point_type - daily caps don't cross currencies.
	 *
	 * @param int    $user_id   User to check.
	 * @param string $action_id Action to count.
	 * @param string $type      Resolved point-type slug.
	 * @return int Number of times the action was performed today.
	 */
	private static function get_today_count( int $user_id, string $action_id, string $type ): int {
		global $wpdb;
		// Use range comparison so MySQL can use the idx_user_type_created index.
		// Bounds are the site's midnights as UTC instants (created_at is UTC).
		$day_start = Clock::site_day_start( 'today' );
		$day_end   = Clock::site_day_start( '+1 day' );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_points
				WHERE user_id = %d AND action_id = %s AND point_type = %s
				  AND created_at >= %s AND created_at < %s",
				$user_id,
				$action_id,
				$type,
				$day_start,
				$day_end
			)
		);
	}

	/**
	 * Count how many times a user has performed an action this ISO week.
	 *
	 * Scoped by point_type - weekly caps don't cross currencies.
	 *
	 * @param int    $user_id   User to check.
	 * @param string $action_id Action to count.
	 * @param string $type      Resolved point-type slug.
	 * @return int Number of times the action was performed this week.
	 */
	private static function get_week_count( int $user_id, string $action_id, string $type ): int {
		global $wpdb;
		// ISO week start: the site's Monday 00:00, as a UTC instant (created_at is UTC).
		$week_start = Clock::site_cutoff( 'monday this week' );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_points
				WHERE user_id = %d AND action_id = %s AND point_type = %s AND created_at >= %s",
				$user_id,
				$action_id,
				$type,
				$week_start
			)
		);
	}
}
