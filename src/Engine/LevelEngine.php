<?php
/**
 * WB Gamification Level Engine
 *
 * Level state is derived from the points ledger, not stored separately.
 * A level is set by the points a member EARNED (balance plus what they spent on
 * rewards, PointsEngine::get_earned()), so spending never costs a level; a removal
 * (deduction, decay, reversal) does. After every award and every non-spend debit,
 * maybe_level_up() compares earned points against the wb_gam_levels thresholds. If
 * the level changed, user_meta is updated and the level_changed hook fires; only a
 * climb is announced (is_climb()).
 *
 * Levels are admin-configurable via wb_gam_levels DB table.
 * Defaults seeded by Installer: Newcomer → Member → Contributor → Regular → Champion.
 *
 * @package WB_Gamification
 * @since   0.1.0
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
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

/**
 * Derives and updates member level state from the points ledger.
 *
 * @package WB_Gamification
 */
final class LevelEngine {

	/**
	 * Object-cache group + key for the full level list. The key carries a
	 * structure version (`_v2` added the `sort_order` field) so a post-deploy
	 * site never serves a stale older array from a persistent object cache.
	 * This is the ONLY place level rows are cached - kept as a constant so the
	 * read, write, and invalidation paths can never drift to different keys.
	 */
	private const CACHE_GROUP = 'wb_gamification';
	private const CACHE_KEY   = 'wb_gam_levels_all_v2';

	/**
	 * Static cache of all level rows for the current request.
	 * Avoids repeated object-cache lookups within a single page load. This is
	 * the per-request tier of the same single cache as {@see CACHE_KEY} - not a
	 * second cache; {@see invalidate_cache()} clears both tiers together.
	 *
	 * @var array<int, array{id: int, name: string, min_points: int, sort_order: int, icon_url: string|null}>|null
	 */
	private static ?array $levels_cache = null;

	/**
	 * Load all level rows, using a static cache (per-request) backed by object cache (cross-request).
	 *
	 * Levels are admin-only data that almost never changes, so a 1-hour TTL is safe.
	 *
	 * Rows are ordered by `sort_order ASC` - the admin-defined level hierarchy -
	 * not by `min_points`. The two usually agree, but an admin can edit thresholds
	 * such that a numerically lower level ends up with a higher `min_points` than
	 * a level above it. `sort_order` is the single source of truth for "which level
	 * comes next"; `min_points` only decides "which level the user has reached".
	 * Sorting by `min_points` here was the cause of the nudge widget naming the
	 * wrong next level (Basecamp 9995220498). `min_points ASC, id ASC` are kept as
	 * deterministic tie-breakers so the order is stable when sort_order collides.
	 *
	 * @return array<int, array{id: int, name: string, min_points: int, sort_order: int, icon_url: string|null}>
	 */
	private static function get_all_levels(): array {
		if ( null !== self::$levels_cache ) {
			return self::$levels_cache;
		}

		$cached = wp_cache_get( self::CACHE_KEY, self::CACHE_GROUP );
		if ( false !== $cached ) {
			self::$levels_cache = (array) $cached;
			return self::$levels_cache;
		}

		global $wpdb;
		$rows = $wpdb->get_results(
			"SELECT id, name, min_points, sort_order, icon_url FROM {$wpdb->prefix}wb_gam_levels ORDER BY sort_order ASC, min_points ASC, id ASC",
			ARRAY_A
		) ?: array();

		self::$levels_cache = array_map(
			static function ( array $row ): array {
				return array(
					'id'         => (int) $row['id'],
					'name'       => $row['name'],
					'min_points' => (int) $row['min_points'],
					'sort_order' => (int) ( $row['sort_order'] ?? 0 ),
					'icon_url'   => $row['icon_url'] ?: null,
				);
			},
			$rows
		);

		wp_cache_set( self::CACHE_KEY, self::$levels_cache, self::CACHE_GROUP, 3600 ); // 1 hr TTL.

		return self::$levels_cache;
	}

	/**
	 * Drop the cached level list after a write (create / update / delete / seed).
	 *
	 * Clears BOTH tiers of the single level cache: the per-request static array
	 * and the cross-request object-cache entry. Without this an admin editing a
	 * level threshold would not see it reflected - in members' level displays,
	 * nudges, or progress bars - until the 1-hour TTL expired (longer on sites
	 * with a persistent object cache). Call from every path that mutates the
	 * `wb_gam_levels` table; reads always go through {@see get_all_levels()}, so
	 * this is the only invalidation needed (no second cache exists).
	 */
	public static function invalidate_cache(): void {
		self::$levels_cache = null;
		wp_cache_delete( self::CACHE_KEY, self::CACHE_GROUP );
	}

	/**
	 * Insert a level definition if one with the same name does not exist.
	 *
	 * Used by importers to recreate a source plugin's rank tiers as WB levels
	 * (our levels are point-threshold + derived on read, so once the tiers and
	 * the points are imported a member lands at the matching level). Deduped by
	 * name because levels use an auto-increment id, so a re-run never doubles a
	 * tier. Returns the level id (existing or new), or 0 on failure.
	 *
	 * @param string   $name       Level name.
	 * @param int      $min_points Points threshold.
	 * @param int|null $sort_order Optional explicit order (defaults to append).
	 * @param string   $icon_url   Optional icon URL.
	 * @return int
	 */
	public static function upsert_level( string $name, int $min_points, ?int $sort_order = null, string $icon_url = '', ?bool &$created = null ): int {
		// $created tells the caller which half of "upsert" actually happened, and it exists because a
		// caller could not tell.
		//
		// This returns an id > 0 whether it INSERTED a level or merely FOUND one with the same name.
		// The importers counted any id > 0 as "created", so re-running an import reported
		// `levels_created: 1` while the database gained nothing -- the owner was told their migration
		// had built something it had not. A number in an import report is a promise about the state of
		// their data; it has to be true on the second run as well as the first.
		$created = false;

		$name = trim( $name );
		if ( '' === $name ) {
			return 0;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wb_gam_levels';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE name = %s", $name ) );
		if ( $existing > 0 ) {
			return $existing;
		}

		$created = true;

		if ( null === $sort_order ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$sort_order = (int) $wpdb->get_var( "SELECT COALESCE(MAX(sort_order),0) FROM {$table}" ) + 1;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->insert(
			$table,
			array(
				'name'       => $name,
				'min_points' => max( 0, $min_points ),
				'icon_url'   => '' !== $icon_url ? $icon_url : null,
				'sort_order' => $sort_order,
			),
			array( '%s', '%d', '%s', '%d' )
		);

		self::invalidate_cache();
		return false !== $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Check whether a user's points put them in a new level, and promote if so.
	 *
	 * Called by Engine::process() after every successful point award.
	 *
	 * @param int $user_id User to check.
	 */
	public static function maybe_level_up( int $user_id ): void {
		// READ THE OLD LEVEL FIRST. The order of these two lines is the whole function.
		//
		// get_level_for_user() does not just compute a level -- it SELF-HEALS the user_meta cache as a
		// side effect, writing the freshly computed level into `wb_gam_level_id` whenever it finds a
		// mismatch (see the long comment there; it was added so a level read is always right even when
		// points arrived by a non-engine path).
		//
		// This function used to call it first and read the meta second. So the "old" level it compared
		// against had already been overwritten with the NEW one, the comparison below was always true,
		// and it always returned early.
		//
		// `wb_gam_level_changed` therefore could not fire. For anyone. Ever. And with it went every
		// listener downstream: the level-up toast, the level-up email, the level_changed webhook, the
		// `level_reached` badge condition, and the site-first badges that hung off it. A member could
		// climb from Newcomer to Expert and the plugin would say nothing, because the thing that
		// detects the climb had already quietly agreed they were always there.
		//
		// The self-heal is right and stays. It just cannot run before we have looked.
		$current_level_id = (int) get_user_meta( $user_id, 'wb_gam_level_id', true );

		$new_level = self::get_level_for_user( $user_id );
		if ( ! $new_level ) {
			return;
		}

		if ( $new_level['id'] === $current_level_id ) {
			return; // No change.
		}

		// Update user meta so profile/directory integrations can read it cheaply.
		update_user_meta( $user_id, 'wb_gam_level_id', $new_level['id'] );
		update_user_meta( $user_id, 'wb_gam_level_name', $new_level['name'] );

		// Resolve old level data once for either fire-path below.
		$old_level_data = null;
		if ( $current_level_id > 0 ) {
			foreach ( self::get_all_levels() as $lvl ) {
				if ( $lvl['id'] === $current_level_id ) {
					$old_level_data = $lvl;
					break;
				}
			}
		}

		if ( $current_level_id > 0 ) {
			/**
			 * Fires after a user's level changes.
			 *
			 * Pre-1.0.0 this hook also fired immediately above with an
			 * int-only signature `(user_id, old_level_id, new_level_id)`.
			 * That broke listeners typed for the array signature
			 * (WebhookDispatcher::on_level_changed, TransactionalEmailEngine,
			 * NotificationBridge) - every level-up triggered a
			 * `TypeError: Argument #2 must be of type ?array, int given`
			 * fatal that aborted the award request mid-pipeline. The
			 * legacy fire was removed in 1.0.0; all listeners now receive
			 * the typed array signature reliably.
			 *
			 * @since 1.0.0
			 *
			 * @param int        $user_id   User whose level changed.
			 * @param array|null $new_level New level data (id, name, min_points) or null.
			 * @param array|null $old_level Previous level data or null.
			 */
			// Same reasoning as the badge hook in BadgeEngine::award_badge(): wb_gam_level_changed is
			// public and third parties (BuddyNext) listen to it to notify the member. Replaying a
			// member's history must not congratulate them for reaching a level they reached in 2021,
			// so an import fires the imported-variant and nothing that announces hears it.
			if ( ImportMode::is_active() ) {
				/**
				 * Fires when a level change is written by an import, replaying history.
				 *
				 * For syncing an imported level outward. Never for announcing it to the member.
				 *
				 * @since 1.6.4
				 *
				 * @param int        $user_id   User whose level was imported.
				 * @param array|null $new_level New level data (id, name, min_points) or null.
				 * @param array|null $old_level Previous level data or null.
				 */
				do_action( 'wb_gam_level_imported', $user_id, $new_level, $old_level_data );
			} else {
				do_action( 'wb_gam_level_changed', $user_id, $new_level, $old_level_data );
			}
		} else {
			/**
			 * Fires when a member is assigned their very first level - usually
			 * Newcomer (or whatever level has min_points = 0). Pre-1.4.0
			 * `wb_gam_level_changed` deliberately skipped this case, which
			 * meant RankAutomation rules with a "trigger_level_id = Newcomer"
			 * never fired (Basecamp 9925298656 issue 3). Now a dedicated
			 * `wb_gam_level_assigned` hook always fires for the first
			 * assignment so listeners can act on it (rank automation,
			 * notification bridge, welcome email). Notification toasts and
			 * "you levelled up" overlays continue to listen only to the
			 * upgrade path via `wb_gam_level_changed` so a brand-new user
			 * isn't bombarded with congratulations for being a Newcomer.
			 *
			 * @since 1.4.0
			 *
			 * @param int   $user_id   User who was assigned a starter level.
			 * @param array $new_level Level data (id, name, min_points).
			 */
			do_action( 'wb_gam_level_assigned', $user_id, $new_level );
		}
	}

	/**
	 * Return the current level for a user based on their total points.
	 *
	 * @param int $user_id User to look up.
	 * @return array{ id: int, name: string, min_points: int, sort_order: int, icon_url: string|null }|null
	 *         Null only if no levels are configured (fresh install before seeding).
	 */
	public static function get_level_for_user( int $user_id, bool $heal = true ): ?array {
		$level = self::get_level_for_points( PointsEngine::get_earned( $user_id ) );

		// Self-heal stale user_meta. Pre-1.4.0 the level_id / level_name cache
		// in user_meta only updated when PointsEngine::award fired through the
		// engine (which calls maybe_level_up at the end of the pipeline). Any
		// points written via a non-engine code path - manual DB insert, an
		// older Privacy export round-trip, the QA seed CLI, a migration from
		// a sister product - left the cache pointing at whatever level the
		// user was at the last time the engine ran. Reading the level became
		// stable (always derived from the points ledger) but the directory
		// rank line + leaderboard rank meta + REST `members` response keep
		// reading user_meta because that's what listeners typed against.
		// Detecting the mismatch here and patching the meta inline keeps the
		// engine the single source of truth without forcing a points-replay
		// migration; every getter call self-corrects on the way out.
		// $heal = false skips the self-heal WRITE - used by read-heavy list surfaces
		// (the members roster) that must not fire an unbounded burst of
		// update_user_meta() on a GET. The returned level is authoritative either
		// way (derived from the points ledger); only the denormalised meta cache is
		// left for the member's next engine action (or a CLI) to correct.
		if ( $heal && $level && $user_id > 0 ) {
			$cached_id   = (int) get_user_meta( $user_id, 'wb_gam_level_id', true );
			$cached_name = (string) get_user_meta( $user_id, 'wb_gam_level_name', true );
			if ( ( $cached_id !== $level['id'] || $cached_name !== $level['name'] ) && get_userdata( $user_id ) ) {
				update_user_meta( $user_id, 'wb_gam_level_id', $level['id'] );
				update_user_meta( $user_id, 'wb_gam_level_name', $level['name'] );
			}
		}

		return $level;
	}

	/**
	 * Return the level that corresponds to a given points total.
	 *
	 * @param int $points Points total.
	 * @return array{ id: int, name: string, min_points: int, sort_order: int, icon_url: string|null }|null
	 */
	public static function get_level_for_points( int $points ): ?array {
		$levels = self::get_all_levels();
		$match  = null;

		// Levels are now ordered by sort_order (not min_points), so we cannot
		// break early - the highest reachable threshold may sit anywhere in the
		// list. Walk every level and keep the one with the greatest min_points
		// the user has actually reached. `>=` keeps the later (higher sort_order)
		// level when two share a threshold.
		foreach ( $levels as $level ) {
			if ( $level['min_points'] <= $points
				&& ( null === $match || $level['min_points'] >= $match['min_points'] ) ) {
				$match = $level;
			}
		}

		return $match;
	}

	/**
	 * Return the next level above a user's current level, or null if max level.
	 *
	 * The next level is the one immediately above the user's CURRENT level in the
	 * admin-defined hierarchy (`sort_order`), not the first level whose `min_points`
	 * exceeds the user's total. Those two only diverge when an admin edits
	 * thresholds so they no longer line up with the level order, but when they do
	 * the threshold-based answer is wrong: it would name a numerically-higher level
	 * that actually sits below the user in the ladder (Basecamp 9995220498 - a
	 * Contributor was told they were "15 points from Member").
	 *
	 * @param int $user_id User to look up.
	 * @return array{ id: int, name: string, min_points: int, sort_order: int, icon_url: string|null }|null
	 */
	public static function get_next_level( int $user_id ): ?array {
		return self::get_next_level_for_points( PointsEngine::get_earned( $user_id ) );
	}

	/**
	 * Return the next level above a given points total, or null if at the top.
	 *
	 * Pure counterpart to {@see get_next_level()} - takes a raw points total so
	 * it can be reasoned about (and tested) without resolving a user's ledger.
	 *
	 * @param int $points Points total.
	 * @return array{ id: int, name: string, min_points: int, sort_order: int, icon_url: string|null }|null
	 */
	public static function get_next_level_for_points( int $points ): ?array {
		$levels  = self::get_all_levels();
		$current = self::get_level_for_points( $points );

		// No level reached yet (no zero-threshold starter level): the next target
		// is the very first rung of the ladder. Otherwise it's the first rung
		// whose sort_order is strictly above the current level's. Rows are already
		// ordered by sort_order ASC, so the first qualifying row is the answer.
		$current_sort = ( null !== $current ) ? $current['sort_order'] : null;

		foreach ( $levels as $level ) {
			if ( null === $current_sort || $level['sort_order'] > $current_sort ) {
				return $level;
			}
		}

		return null; // Already at the top of the ladder.
	}

	/**
	 * Return all levels ordered by threshold, with the user's current one flagged.
	 *
	 * @param int $user_id User to look up.
	 * @return array<int, array{ id: int, name: string, min_points: int, is_current: bool }>
	 */
	public static function get_all_levels_for_user( int $user_id ): array {
		$levels = self::get_all_levels();

		if ( empty( $levels ) ) {
			return array();
		}

		$current = self::get_level_for_user( $user_id );

		return array_map(
			static function ( array $row ) use ( $current ): array {
				return array(
					'id'         => $row['id'],
					'name'       => $row['name'],
					'min_points' => $row['min_points'],
					'is_current' => $current && ( $row['id'] === $current['id'] ),
				);
			},
			$levels
		);
	}

	/**
	 * Calculate progress percentage toward the next level.
	 *
	 * @param int $user_id User to calculate for.
	 * @return int  0–100 (100 = max level reached).
	 */
	public static function get_progress_percent( int $user_id ): int {
		$points  = PointsEngine::get_earned( $user_id );
		$current = self::get_level_for_points( $points );
		$next    = self::get_next_level_for_points( $points );

		if ( ! $current ) {
			return 0;
		}

		if ( ! $next ) {
			return 100; // Max level.
		}

		$span = $next['min_points'] - $current['min_points'];
		if ( $span <= 0 ) {
			return 100;
		}

		return min( 100, (int) round( ( ( $points - $current['min_points'] ) / $span ) * 100 ) );
	}

	/**
	 * Whether a level change is a climb, the only change a member is told about.
	 *
	 * The wb_gam_level_changed hook fires for a drop too (a deduction, decay or reversed award), because rank
	 * automation and webhooks need to know. Anything that congratulates the member (toast, email,
	 * feed post, a partner's notification) checks this first; a drop is applied silently.
	 *
	 * @since 1.6.5
	 *
	 * @param array|null $new_level New level (needs min_points).
	 * @param array|null $old_level Previous level, or null for none.
	 * @return bool
	 */
	public static function is_climb( ?array $new_level, ?array $old_level ): bool {
		if ( empty( $new_level ) ) {
			return false;
		}
		return empty( $old_level ) || (int) ( $new_level['min_points'] ?? 0 ) > (int) ( $old_level['min_points'] ?? 0 );
	}
}
