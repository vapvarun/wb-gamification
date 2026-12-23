<?php
/**
 * WB Gamification DB Upgrader
 *
 * Runs `ALTER TABLE` migrations when the stored db_version is behind
 * WB_GAM_VERSION. Safe to call on every request (version-gated + transient
 * lock prevents repeated work).
 *
 * Add a new migration:
 *   1. Bump WB_GAM_VERSION in the main plugin file.
 *   2. Add a method `upgrade_to_X_Y_Z(): void` below.
 *   3. Register it in `get_upgrades()`.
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
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Runs ALTER TABLE migrations when the stored db_version is behind WB_GAM_VERSION.
 *
 * @package WB_Gamification
 */
final class DbUpgrader {

	private const OPT_KEY  = 'wb_gam_db_version';
	private const LOCK_KEY = 'wb_gam_db_upgrade_lock';
	private const LOCK_TTL = 60;

	// ── Boot ────────────────────────────────────────────────────────────────────

	/**
	 * Run any pending migrations on plugins_loaded.
	 *
	 * Two passes:
	 *   1. Versioned migrations (0.1.0 → WB_GAM_VERSION) - the legacy upgrade pipeline.
	 *   2. Feature migrations - option-flag-gated, idempotent, run independently of
	 *      WB_GAM_VERSION so v1.0 critical-gap schemas land on dev boxes whose
	 *      `wb_gam_db_version` option is already higher than WB_GAM_VERSION.
	 */
	public static function init(): void {
		// Another request is creating the tables right now: altering them half-made is what
		// logged "Duplicate column" / "Duplicate key name" on bulk activation. Next request.
		if ( Installer::$installing ) {
			return;
		}

		$current = get_option( self::OPT_KEY, '0.0.0' );

		if ( version_compare( $current, WB_GAM_VERSION, '<' ) ) {
			// Prevent concurrent upgrade runs (e.g. two simultaneous requests on activation).
			// Was check-then-act, so two simultaneous requests on activation could both enter
			// and run every migration twice. dbDelta is idempotent, which is why this never
			// visibly broke -- but the ensure_* migrations that are NOT pure dbDelta had no such
			// protection. Atomic now.
			$claimed = Lock::run(
				self::LOCK_KEY,
				static function () {
					if ( get_transient( self::LOCK_KEY ) ) {
						return false;
					}
					set_transient( self::LOCK_KEY, 1, self::LOCK_TTL );
					return true;
				},
				false
			);

			if ( $claimed ) {

				self::run( $current );

				update_option( self::OPT_KEY, WB_GAM_VERSION );
				delete_transient( self::LOCK_KEY );
			}
		}

		// Feature migrations always run (gated by per-feature option flags).
		self::ensure_feature_migrations();
	}

	/**
	 * Every feature migration, in the order it runs, with the option that says it is done.
	 *
	 * @var array<string, string>
	 */
	private const FEATURE_STEPS = array(
		'ensure_point_types_schema'                    => 'wb_gam_feature_point_types_v1',
		'ensure_redemption_point_type_column'          => 'wb_gam_feature_redemption_point_type_v1',
		'ensure_point_type_conversions_table'          => 'wb_gam_feature_point_type_conversions_v1',
		'ensure_leaderboard_cache_point_type_column'   => 'wb_gam_feature_leaderboard_cache_point_type_v1',
		'ensure_leaderboard_cache_prev_rank_column'    => 'wb_gam_feature_leaderboard_cache_prev_rank_v1',
		'ensure_user_totals_table'                     => 'wb_gam_feature_user_totals_v1',
		'ensure_earned_points'                         => 'wb_gam_feature_earned_points_v1',
		'ensure_earned_floor'                          => 'wb_gam_feature_earned_floor_v1',
		'ensure_ledger_keep_default'                   => 'wb_gam_feature_ledger_keep_v1',
		'ensure_member_timezone_column'                => 'wb_gam_feature_member_timezone_v1',
		'ensure_point_type_singular'                   => 'wb_gam_feature_point_type_singular_v1',
		'ensure_leaderboard_cache_unique_key'          => 'wb_gam_feature_leaderboard_cache_unique_key_v1',
		'ensure_submissions_table'                     => 'wb_gam_feature_submissions_v1',
		'ensure_api_keys_table'                        => 'wb_gam_feature_api_keys_table_v1',
		'ensure_side_effect_failures_table'            => 'wb_gam_feature_side_effect_failures_v1',
		'ensure_notifications_queue_table'             => 'wb_gam_feature_notifications_queue_v1',
		'ensure_notifications_queue_kudos_id'          => 'wb_gam_feature_notifications_queue_kudos_id_v1',
		'ensure_notifications_skip_purge'              => 'wb_gam_feature_notifications_skip_purge_v1',
		'ensure_user_intelligence_table'               => 'wb_gam_feature_user_intelligence_v1',
		'ensure_superseded_badge_condition_action_ids' => 'wb_gam_feature_superseded_badge_action_ids_v1',
		'ensure_streak_sort_indexes'                   => 'wb_gam_feature_streak_sort_idx_v1',
		'ensure_kudos_moderation_schema'               => 'wb_gam_feature_kudos_moderation_v1',
		'ensure_events_source_key'                     => 'wb_gam_feature_events_source_key_v1',
		'ensure_scale_indexes'                         => 'wb_gam_feature_scale_indexes_v2',
		'ensure_redemption_stock_null_unlimited'       => 'wb_gam_migrated_stock_null_unlimited',
		'ensure_badge_rule_groups'                     => 'wb_gam_feature_badge_rule_groups_v1',
		'ensure_engine_badges_become_rules'            => 'wb_gam_feature_engine_badges_are_rules_v1',
	);

	/**
	 * Run idempotent feature-flag-gated schema migrations.
	 *
	 * Each migration uses its own option flag so it runs exactly once per site,
	 * decoupled from `wb_gam_db_version` / `WB_GAM_VERSION`. This lets v1.0 cycle
	 * features add schema without bumping the public version, and keeps internal
	 * dev boxes (db_version=1.2.0 from pre-launch iterations) in sync.
	 *
	 * @since 1.0.0
	 */
	private static function ensure_feature_migrations(): void {
		$pending = array_filter( self::FEATURE_STEPS, static fn( string $flag ): bool => ! get_option( $flag ) );

		// One request does the work: two at once both saw a missing index and both added it ("Duplicate key name").
		// A request that finds the lock taken leaves it to the one that holds it.
		if ( $pending ) {
			Lock::run(
				'feature_migrations',
				static function () use ( $pending ): void {
					foreach ( array_keys( $pending ) as $step ) {
						self::$step();
					}
				}
			);
		}

		UtcStorageMigration::boot();
	}

	/**
	 * Return an accidental "keep 6 months" retention to the keep-everything default (1.7.2).
	 *
	 * Until 1.7.2 the Points settings form re-saved the value it displayed (6) every time an owner saved
	 * the tab, so a stored 6 is almost never a choice the owner made. Left alone it keeps deleting the
	 * member-facing history (list, recap, heatmap) the owner never asked to lose. Exactly 6 is reset;
	 * every other number is a deliberate choice and stays. Runs once, so an owner who later picks 6 on
	 * purpose keeps it. The worst case of resetting is more storage, never lost data.
	 *
	 * @since 1.7.2
	 */
	private static function ensure_ledger_keep_default(): void {
		$flag_key = 'wb_gam_feature_ledger_keep_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		if ( 6 === (int) get_option( 'wb_gam_log_retention_months', 0 ) ) {
			delete_option( 'wb_gam_log_retention_months' );
		}

		update_option( $flag_key, gmdate( 'Y-m-d H:i:s' ), false );
	}

	/**
	 * Add `wb_gam_member_prefs.timezone`: the zone a member chose to see times in (1.7.2).
	 *
	 * Empty follows the site. One column on the table that already holds the member's other
	 * choices, so there is no new table and no extra read on a profile page.
	 *
	 * @since 1.7.2
	 */
	private static function ensure_member_timezone_column(): void {
		global $wpdb;
		$flag_key = 'wb_gam_feature_member_timezone_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}
		$table = $wpdb->prefix . 'wb_gam_member_prefs';
		$cols  = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
		if ( ! $cols ) {
			return; // Table missing: Installer creates it with the column.
		}
		if ( ! in_array( 'timezone', $cols, true ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `timezone` VARCHAR(64) NOT NULL DEFAULT '' AFTER `notification_mode`" );
			$cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
		}
		// Remembered only once the column is really there, so a failed ALTER is retried, not forgotten.
		if ( in_array( 'timezone', $cols, true ) ) {
			update_option( $flag_key, gmdate( 'Y-m-d H:i:s' ), false );
		}
	}

	/**
	 * Lift `earned` to `total` where the 1.6.5 backfill left it lower (1.7.2).
	 *
	 * `ensure_earned_points()` built `earned` from the ledger, but the points pruner had already deleted
	 * the older rows on sites that kept the 6-month default, so those members held a balance and an
	 * `earned` of zero. Levels and the all-time board read `earned`, so they sat at the lowest level and
	 * off the board. `total = earned - spent`, so `earned >= total` always: lifting `earned` to `total`
	 * is a lower bound. It can never credit more than the member earned, and it never lowers anything.
	 *
	 * Bounded: it walks the primary key in ranges of at most 5000 rows, so each statement reads only its own
	 * slice and the whole pass is linear in the table. A lock option keeps concurrent requests from each
	 * running it, and the done flag makes it run once.
	 *
	 * @since 1.7.2
	 */
	private static function ensure_earned_floor(): void {
		$flag_key = 'wb_gam_feature_earned_floor_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		// One request does the work. add_option() is atomic; a lock older than 10 minutes belonged to a
		// request that died, so it is taken over.
		$lock_key = 'wb_gam_earned_floor_lock';
		if ( ! add_option( $lock_key, time(), '', false ) ) {
			if ( ( time() - (int) get_option( $lock_key ) ) < 10 * MINUTE_IN_SECONDS ) {
				return;
			}
			update_option( $lock_key, time(), false );
		}

		global $wpdb;
		$totals = $wpdb->prefix . 'wb_gam_user_totals';

		// Walk the primary key in ranges of at most 5000 rows. An unbounded `WHERE earned < total ... LIMIT`
		// has no index to use, so every chunk rescanned the table from the start (quadratic on a big site).
		$cursor = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$upper = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(user_id) FROM ( SELECT user_id FROM `{$totals}` WHERE user_id > %d ORDER BY user_id LIMIT %d ) r", $cursor, 5000 ) );
			if ( $upper <= $cursor ) {
				break;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "UPDATE `{$totals}` SET earned = total WHERE user_id > %d AND user_id <= %d AND earned < total", $cursor, $upper ) );
			$cursor = $upper;
		} while ( true );

		update_option( $flag_key, gmdate( 'Y-m-d H:i:s' ), false );
		delete_option( $lock_key );
	}

	/**
	 * Turn the seven engine-owned badges into ordinary, editable rules.
	 *
	 * THIS IS THE POINT OF THE WHOLE FEATURE, so it is worth being precise about what was wrong.
	 *
	 * Four tenure badges (TenureBadgeEngine, a hardcoded TIERS list) and three site-first badges
	 * (SiteFirstBadgeEngine, a hardcoded list) had NO RULE ROW AT ALL. The Badge Library derives its
	 * chip from the rule, found none, and printed "MANUAL" -- telling the owner *you must grant this
	 * by hand*. They were auto-awarded by a cron. The UI told the owner the opposite of the truth,
	 * showed no condition, and offered nothing to change. An owner who wanted "2-Year Member" to mean
	 * eighteen months had exactly one option: edit PHP.
	 *
	 * They become rules like everything else:
	 *
	 *     tenure_1yr           tenure_days 365          (2yr / 5yr / 10yr likewise)
	 *     first_champion       level_reached <Champion>  + max_earners 1
	 *     first_10k_points     point_milestone 10000     + max_earners 1
	 *     first_100_day_streak streak_days 100           + max_earners 1
	 *
	 * TWO THINGS THAT WOULD HAVE BEEN BUGS:
	 *
	 * 1. Level ids are SITE-SPECIFIC. "Champion" is id 5 here and could be anything anywhere, so the
	 *    level is resolved BY NAME at migration time, falling back to the highest level on the site.
	 *    Hardcoding 5 would have pointed the badge at whatever level happened to be fifth.
	 *
	 * 2. The `tenure_badges` and `site_first_badges` feature flags could be OFF, in which case those
	 *    badges do not currently award at all. Seeding active rules would have started awarding them
	 *    on a site whose owner had deliberately switched them off. The rule inherits `is_active` from
	 *    the flag, so behaviour is preserved exactly -- and now the owner can SEE the switch instead
	 *    of hunting for a flag.
	 *
	 * @return void
	 */
	private static function ensure_engine_badges_become_rules(): void {
		if ( get_option( 'wb_gam_feature_engine_badges_are_rules_v1' ) ) {
			return;
		}

		global $wpdb;

		// Champion by NAME, never by id. Falls back to the highest level the site has.
		$champion_id = Installer::champion_level_id();

		// These two flags are no longer FeatureFlags defaults, so only a saved "off" counts here.
		$flags         = FeatureFlags::get_all();
		$tenure_on     = ( $flags['tenure_badges'] ?? true ) ? 1 : 0;
		$site_first_on = ( $flags['site_first_badges'] ?? true ) ? 1 : 0;

		$seed = array(
			'tenure_1yr'           => array(
				$tenure_on,
				array(
					'type' => 'tenure_days',
					'days' => 365,
				),
				null,
			),
			'tenure_2yr'           => array(
				$tenure_on,
				array(
					'type' => 'tenure_days',
					'days' => 730,
				),
				null,
			),
			'tenure_5yr'           => array(
				$tenure_on,
				array(
					'type' => 'tenure_days',
					'days' => 1825,
				),
				null,
			),
			'tenure_10yr'          => array(
				$tenure_on,
				array(
					'type' => 'tenure_days',
					'days' => 3650,
				),
				null,
			),
			'first_champion'       => array(
				$site_first_on,
				array(
					'type'     => 'level_reached',
					'level_id' => $champion_id,
				),
				1,
			),
			'first_10k_points'     => array(
				$site_first_on,
				array(
					'type'   => 'point_milestone',
					'points' => 10000,
				),
				1,
			),
			'first_100_day_streak' => array(
				$site_first_on,
				array(
					'type' => 'streak_days',
					'days' => 100,
				),
				1,
			),
		);

		foreach ( $seed as $badge_id => $spec ) {
			list( $active, $condition, $max_earners ) = $spec;

			// The badge must exist. If an owner deleted it, do not resurrect it.
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}wb_gam_badge_defs WHERE id = %s", $badge_id ) );
			if ( ! $exists ) {
				continue;
			}

			// Never clobber a rule an owner already has. If one exists, this badge is already
			// theirs and we have no business rewriting it.
			$has_rule = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}wb_gam_rules WHERE rule_type = 'badge_condition' AND target_id = %s",
					$badge_id
				)
			);
			if ( $has_rule ) {
				continue;
			}

			$wpdb->insert(
				$wpdb->prefix . 'wb_gam_rules',
				array(
					'rule_type'   => 'badge_condition',
					'target_id'   => $badge_id,
					'is_active'   => $active,
					'rule_config' => (string) wp_json_encode(
						array(
							'match'      => BadgeRule::MATCH_ALL,
							'conditions' => array( $condition ),
						)
					),
				),
				array( '%s', '%s', '%d', '%s' )
			);

			// Site-first badges are scarce by definition: only one member can ever be first.
			if ( null !== $max_earners ) {
				$wpdb->update(
					$wpdb->prefix . 'wb_gam_badge_defs',
					array( 'max_earners' => (int) $max_earners ),
					array( 'id' => $badge_id ),
					array( '%d' ),
					array( '%s' )
				);
			}
		}

		wp_cache_delete( 'wb_gam_badge_rules', 'wb_gamification' );
		update_option( 'wb_gam_feature_engine_badges_are_rules_v1', 1, false );
	}

	/**
	 * Migrate every badge rule to the grouped shape, once.
	 *
	 * A rule used to be a single condition and could never be more:
	 *
	 *     { "condition_type": "action_count", "action_id": "wp_publish_post", "count": 10 }
	 *
	 * It becomes:
	 *
	 *     { "match": "all", "conditions": [ { "type": "action_count", "action_id": ..., "count": 10 } ] }
	 *
	 * ONE SHAPE, ONE READER. There is deliberately no read-time normalizer -- after this runs,
	 * exactly one shape exists in the database and exactly one reader parses it. A plugin that
	 * tolerates two shapes forever carries two code paths forever, and the second one rots.
	 *
	 * Idempotent twice over: the flag stops it re-running, and BadgeRule::from_legacy() returns an
	 * already-grouped config unchanged. So a site whose request timed out half way through simply
	 * finishes the job next time, and a site that somehow runs it twice is unharmed.
	 *
	 * A row we cannot parse is SKIPPED and logged, never guessed at. Rewriting an unrecognisable
	 * rule into something plausible-looking would produce a badge that silently awards, or
	 * silently refuses to, on a configuration nobody chose.
	 *
	 * @return void
	 */
	private static function ensure_badge_rule_groups(): void {
		if ( get_option( 'wb_gam_feature_badge_rule_groups_v1' ) ) {
			return;
		}

		global $wpdb;

		$table = $wpdb->prefix . 'wb_gam_rules';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT id, target_id, rule_config FROM {$table} WHERE rule_type = 'badge_condition'",
			ARRAY_A
		);

		$migrated = 0;
		$skipped  = 0;

		foreach ( (array) $rows as $row ) {
			$config = json_decode( (string) $row['rule_config'], true );

			if ( ! is_array( $config ) ) {
				Log::warning(
					'badge-rule-migration: rule_config is not valid JSON; left untouched',
					array(
						'rule_id'  => (int) $row['id'],
						'badge_id' => (string) $row['target_id'],
					)
				);
				++$skipped;
				continue;
			}

			$grouped = BadgeRule::from_legacy( $config );

			if ( null === $grouped ) {
				Log::warning(
					'badge-rule-migration: unrecognised rule shape; left untouched rather than guessed at',
					array(
						'rule_id'  => (int) $row['id'],
						'badge_id' => (string) $row['target_id'],
					)
				);
				++$skipped;
				continue;
			}

			// Already grouped: from_legacy() hands it back unchanged, so there is nothing to write.
			if ( $grouped === $config ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				array( 'rule_config' => (string) wp_json_encode( $grouped ) ),
				array( 'id' => (int) $row['id'] ),
				array( '%s' ),
				array( '%d' )
			);

			++$migrated;
		}

		// Log::debug, not Log::info -- there is no info(). Log has exactly error/warning/debug, and
		// calling a method that does not exist would fatal HERE, inside a migration, on activation,
		// on every site. That is the same class of bug as the setup wizard's Log::warning() call
		// that resolved to a non-existent WBGam\Admin\Log: the guard crashes at the moment it fires.
		// Only when it did something: a fresh install migrates nothing, and a line saying so on every
		// site's debug log is noise.
		if ( $migrated > 0 || $skipped > 0 ) {
			Log::debug(
				'badge-rule-migration: complete',
				array(
					'migrated' => $migrated,
					'skipped'  => $skipped,
					'total'    => count( (array) $rows ),
				)
			);
		}

		update_option( 'wb_gam_feature_badge_rule_groups_v1', 1, false );
	}

	/**
	 * Migrate "unlimited stock" from 0 to NULL on redemption items.
	 *
	 * Stock used to mean: NULL or 0 = unlimited, positive = finite. That collided with
	 * the atomic decrement, which walks finite stock down to exactly 0 -- so the moment
	 * a reward sold its last unit it became indistinguishable from "unlimited" and could
	 * be redeemed forever. A site owner offering one laptop gave away laptops without
	 * limit.
	 *
	 * 1.6.4 splits the two states: NULL = unlimited, 0 = SOLD OUT.
	 *
	 * That reinterprets every existing `stock = 0` row. Under the old rules those rows
	 * were unlimited and owners have been running them that way; under the new rules
	 * they would read as sold out and stop redeeming overnight. So they are migrated to
	 * NULL, which preserves exactly the behaviour the owner sees today. Only stock that
	 * reaches 0 by *decrement* from now on means sold out.
	 *
	 * Idempotent: once the flag is set this never runs again, so a reward that genuinely
	 * sells out later is not resurrected on the next upgrade.
	 *
	 * @return void
	 */
	private static function ensure_redemption_stock_null_unlimited(): void {
		if ( get_option( 'wb_gam_migrated_stock_null_unlimited' ) ) {
			return;
		}

		global $wpdb;

		$table = $wpdb->prefix . 'wb_gam_redemption_items';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "UPDATE {$table} SET stock = NULL WHERE stock = 0" );

		update_option( 'wb_gam_migrated_stock_null_unlimited', 1, false );
	}

	/**
	 * 1.6.2 - kudos moderation schema.
	 *   - wb_gam_kudos.revoked_at DATETIME NULL - soft-revoke marker (row kept
	 *     for the audit trail; NULL = active).
	 *   - KEY idx_receiver_date (receiver_id, created_at) - the moderation
	 *     roster filters/sorts by receiver + time; the table only had a
	 *     standalone receiver_id key, so receiver-scoped time queries filesort.
	 * Idempotent + option-gated.
	 *
	 * @since 1.6.2
	 */
	private static function ensure_kudos_moderation_schema(): void {
		$flag_key = 'wb_gam_feature_kudos_moderation_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wb_gam_kudos';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
		if ( ! in_array( 'revoked_at', $cols, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `revoked_at` DATETIME DEFAULT NULL AFTER `created_at`" );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$idx = (array) $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 );
		if ( ! in_array( 'idx_receiver_date', $idx, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table}` ADD KEY `idx_receiver_date` (receiver_id, created_at)" );
		}

		update_option( $flag_key, '1' );
	}

	/**
	 * 1.6.2 - add sort indexes to wb_gam_streaks for the admin roster.
	 *
	 * The Streaks moderation page (src/Admin/StreaksPage.php) lets owners sort
	 * a 100k-member table by current or longest streak. The table's only key
	 * was PRIMARY(user_id), so ORDER BY current_streak / longest_streak was a
	 * filesort at scale. Add a single-column KEY for each sortable column.
	 * Idempotent + option-gated so it runs exactly once per site.
	 *
	 * @since 1.6.2
	 */
	private static function ensure_streak_sort_indexes(): void {
		$flag_key = 'wb_gam_feature_streak_sort_idx_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wb_gam_streaks';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = (array) $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 );

		if ( ! in_array( 'idx_current_streak', $existing, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table}` ADD KEY `idx_current_streak` (current_streak)" );
		}
		if ( ! in_array( 'idx_longest_streak', $existing, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table}` ADD KEY `idx_longest_streak` (longest_streak)" );
		}

		update_option( $flag_key, '1' );
	}

	/**
	 * Scale indexes - every hot query below currently runs as a FULL TABLE SCAN
	 * of an EVENT-scaled table (millions of rows on a large site).
	 *
	 * These were missed because the tables *look* indexed: `wb_gam_user_badges`
	 * has a PK, a UNIQUE and a secondary key. But an index only helps a query
	 * whose predicate matches its LEADING column, and a composite
	 * `UNIQUE (user_id, badge_id)` cannot serve a `badge_id`-only predicate.
	 * Checking "does the table have indexes" says yes; checking "is this query's
	 * WHERE column indexed" says no. Only the second question matters.
	 *
	 * 1. wb_gam_user_badges (badge_id) - the expensive one.
	 *      COUNT(*) WHERE badge_id = %s   (BadgeEngine max_earners guard)
	 *        -> runs on the AWARD HOT PATH for any badge with a max_earners cap,
	 *           and is deliberately uncached (a stale count over-awards).
	 *      COUNT(DISTINCT user_id) GROUP BY badge_id   (badge rarity map)
	 *        -> runs on EVERY public request that renders a badge, uncached.
	 *      correlated COUNT(*) per badge   (Badges admin page)
	 *        -> 50 badges = 50 full scans in one page load.
	 *
	 * 2. wb_gam_kudos (revoked_at, created_at)
	 *      WHERE revoked_at IS NULL ORDER BY created_at DESC LIMIT n
	 *        -> the PUBLIC kudos feed + admin moderation list. No existing index
	 *           leads with created_at, so MySQL full-scans and filesorts to
	 *           return 20 rows.
	 *
	 * 3. wb_gam_submissions (created_at)
	 *      ORDER BY created_at DESC with no status filter -> idx_status_created
	 *      can't be used (wrong leading column).
	 *
	 * 4. wb_gam_redemptions (user_id, created_at)
	 *      per-member history: currently `user_id` then filesort.
	 *
	 * 5. wb_gam_user_intelligence (computed_at)
	 *      ORDER BY computed_at DESC LIMIT 1 on the Analytics dashboard = a
	 *      100k-row scan to fetch one row.
	 *
	 * Adding an index to a large table takes a metadata lock. These run once,
	 * flag-gated, on a normal admin request - acceptable for tables of this size
	 * (InnoDB builds secondary indexes online since 5.6). If a site is enormous
	 * enough for that to bite, the flag lets an admin pre-apply them by hand.
	 *
	 * @since 1.6.4
	 */
	private static function ensure_scale_indexes(): void {
		$flag_key = 'wb_gam_feature_scale_indexes_v2'; // v2 (1.6.5): redemptions by status.
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;

		$wanted = array(
			'wb_gam_user_badges'       => array( 'idx_badge_id' => '(badge_id)' ),
			'wb_gam_kudos'             => array( 'idx_revoked_created' => '(revoked_at, created_at)' ),
			'wb_gam_submissions'       => array( 'idx_created' => '(created_at)' ),
			'wb_gam_redemptions'       => array(
				'idx_user_created' => '(user_id, created_at)',
				'idx_status_id'    => '(status, id)',
			),
			'wb_gam_user_intelligence' => array( 'idx_computed_at' => '(computed_at)' ),
		);

		// Drop the orphaned leaderboard-invalidation option (1.6.4).
		//
		// `wb_gam_leaderboard_invalidated_at` was written on every points award and
		// gated read_from_snapshot(), which is why the materialised leaderboard was
		// never actually readable on a busy site. Nothing writes or reads it now;
		// remove the row rather than leave a dead option on every install to
		// confuse the next person who greps for it.
		delete_option( 'wb_gam_leaderboard_invalidated_at' );

		foreach ( $wanted as $suffix => $indexes ) {
			$table = $wpdb->prefix . $suffix;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$existing = (array) $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 );

			foreach ( $indexes as $name => $cols ) {
				if ( in_array( $name, $existing, true ) ) {
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "ALTER TABLE `{$table}` ADD KEY `{$name}` {$cols}" );
			}
		}

		update_option( $flag_key, '1' );
	}

	/**
	 * Add the `source_key` idempotency column + UNIQUE index to wb_gam_events.
	 *
	 * Import-mode ingestion (competitor migrations, backfills) stamps each
	 * imported event with a stable `source_key` - e.g. "gamipress:log:12345".
	 * The UNIQUE index makes re-running an import a no-op instead of doubling
	 * every user's points: `Engine::process()` skips any event whose
	 * source_key already exists. NULL source_keys (every organic event) are
	 * exempt - MySQL treats multiple NULLs as distinct in a UNIQUE index, so
	 * the constraint only binds imported rows.
	 *
	 * @since 1.6.2
	 */
	private static function ensure_events_source_key(): void {
		$flag_key = 'wb_gam_feature_events_source_key_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wb_gam_events';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
		if ( ! in_array( 'source_key', $columns, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `source_key` VARCHAR(191) DEFAULT NULL" );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$indexes = (array) $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 );
		if ( ! in_array( 'uniq_source_key', $indexes, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table}` ADD UNIQUE KEY `uniq_source_key` (source_key)" );
		}

		update_option( $flag_key, '1' );
	}

	/**
	 * Rewrite stale badge-condition `action_id`s that a canonical trigger has
	 * superseded, so existing installs match the post-1.5.4 registered action set.
	 *
	 * Background: 1.5.4 (commit 9e19966) made the core WP content triggers
	 * always-on and declared `wp_publish_post` `supersedes: [bp_publish_post]`
	 * in `integrations/wordpress.php`. ManifestLoader::flush_buffer() now drops
	 * every superseded id before registration, so `bp_publish_post` is never a
	 * registered action. `Installer::seed_default_badges()` was updated so NEW
	 * installs seed `blog_publisher` against the canonical `wp_publish_post`,
	 * but EXISTING installs keep the seeded row pointing at the superseded
	 * `bp_publish_post`. That strands `blog_publisher` un-earnable and makes
	 * `wp wb-gamification doctor` warn "Badge conditions reference unregistered
	 * actions". This migration walks every `badge_condition` rule and rewrites
	 * any superseded `action_id` to its canonical replacement, fixing the DATA
	 * (doctor then reports clean because the rows are valid, not because the
	 * warning was suppressed).
	 *
	 * The supersede map mirrors the `supersedes` directives shipped in
	 * `integrations/wordpress.php`; extend it here if a future trigger declares
	 * a new supersession that also needs a back-fill on existing rows.
	 *
	 * Idempotent - feature-flag gated; decodes/re-encodes the JSON the same way
	 * the rest of the codebase reads `rule_config` rather than string-replacing.
	 *
	 * @since 1.5.4
	 */
	private static function ensure_superseded_badge_condition_action_ids(): void {
		$flag_key = 'wb_gam_feature_superseded_badge_action_ids_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		// old (superseded) action_id => new (canonical) action_id.
		// Keep in sync with the `supersedes` directives in integrations/wordpress.php.
		$supersede_map = array(
			'bp_publish_post' => 'wp_publish_post',
		);

		global $wpdb;
		$table = $wpdb->prefix . 'wb_gam_rules';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- bootstrapped table name; selecting all badge conditions to rewrite stale JSON.
		$rules = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, rule_config FROM {$wpdb->prefix}wb_gam_rules WHERE rule_type = %s",
				'badge_condition'
			),
			ARRAY_A
		);

		if ( ! is_array( $rules ) || empty( $rules ) ) {
			update_option( $flag_key, '1' );
			return;
		}

		foreach ( $rules as $rule ) {
			$config = json_decode( (string) $rule['rule_config'], true );
			if ( ! is_array( $config ) || empty( $config['action_id'] ) ) {
				continue;
			}

			$current = (string) $config['action_id'];
			if ( ! isset( $supersede_map[ $current ] ) ) {
				continue;
			}

			$config['action_id'] = $supersede_map[ $current ];

			$wpdb->update(
				$table,
				array( 'rule_config' => wp_json_encode( $config ) ),
				array( 'id' => (int) $rule['id'] ),
				array( '%s' ),
				array( '%d' )
			);
		}

		update_option( $flag_key, '1' );
	}

	/**
	 * Create wb_gam_user_intelligence on existing installs.
	 *
	 * Read-side projection table for v2.5 + AI v1. Stores derived
	 * per-user signals (engagement score, action diversity, churn
	 * risk, last-activity timestamp) computed by IntelligenceProjector
	 * from wb_gam_events on a daily cron. NOT a source of truth - the
	 * row is recomputable from the event log at any time.
	 *
	 * Schema is denormalised on purpose: one row per user, all signals
	 * inline so the read path is a single PK lookup. Anti-gaming +
	 * cohort-membership signals can be added as columns later.
	 *
	 * Idempotent - feature-flag gated.
	 *
	 * @since 1.5.0
	 */
	private static function ensure_user_intelligence_table(): void {
		$flag_key = 'wb_gam_feature_user_intelligence_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_user_intelligence (
			user_id              BIGINT UNSIGNED NOT NULL,
			engagement_score     DECIMAL(8,4)    NOT NULL DEFAULT 0,
			action_diversity     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			recency_days         SMALLINT UNSIGNED NOT NULL DEFAULT 999,
			events_30d           INT UNSIGNED    NOT NULL DEFAULT 0,
			churn_risk           DECIMAL(4,3)    NOT NULL DEFAULT 0,
			anomaly_flag         TINYINT UNSIGNED NOT NULL DEFAULT 0,
			computed_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (user_id),
			KEY idx_churn_risk (churn_risk),
			KEY idx_anomaly    (anomaly_flag, computed_at)
			) {$charset};"
		);

		update_option( $flag_key, '1' );
	}

	/**
	 * Create wb_gam_notifications_queue on existing installs.
	 *
	 * V2.2 adds durability + SSE-readiness for the notification path. The
	 * previous transient-based queue was lost on `wp_cache_flush`, which
	 * stranded every per-consumer cursor in user_meta (cursor=>1000 but
	 * new events restarted at _id=1, so `read_pending` never returned
	 * anything). NotificationBridge had a defensive workaround that bumped
	 * new event ids past existing cursors; this table eliminates the
	 * root cause by giving every event a globally-monotonic auto-increment id.
	 *
	 * Schema is deliberately small - text payload, indexed by (user_id, id)
	 * for the per-consumer read query, and (created_at) for the daily prune.
	 *
	 * Idempotent - feature-flag gated.
	 *
	 * @since 1.5.0
	 */
	private static function ensure_notifications_queue_table(): void {
		$flag_key = 'wb_gam_feature_notifications_queue_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_notifications_queue (
			id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id      BIGINT UNSIGNED NOT NULL,
			event_type   VARCHAR(64)     NOT NULL,
			payload_json TEXT            NOT NULL,
			created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY idx_user_id (user_id, id),
			KEY idx_created_at (created_at)
			) {$charset};"
		);

		update_option( $flag_key, '1' );
	}

	/**
	 * Give the notification queue a real `kudos_id` column.
	 *
	 * Retracting a revoked kudos's toasts used to be a substring match:
	 * `payload_json LIKE '%"kudos_id":7%'`. That pattern has no right-hand boundary, so it also
	 * matched "kudos_id":77 and "kudos_id":7001 -- revoking one kudos DELETED the member's pending
	 * toasts for unrelated ones, unrecoverably. A delete key does not belong in a LIKE against JSON.
	 *
	 * Existing queued rows keep kudos_id NULL and are simply not retractable by id. That is
	 * acceptable and deliberate: the queue is transient (rows are consumed on the member's next page
	 * view and trimmed by QUEUE_MAX_EVENTS), so a backfill would be racing rows that are about to be
	 * read anyway -- and the alternative, backfilling by parsing the JSON, means running exactly the
	 * broken match this migration exists to delete.
	 */
	private static function ensure_notifications_queue_kudos_id(): void {
		$flag_key = 'wb_gam_feature_notifications_queue_kudos_id_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wb_gam_notifications_queue';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );

		if ( ! in_array( 'kudos_id', $columns, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN kudos_id BIGINT UNSIGNED NULL DEFAULT NULL" );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$indexes = (array) $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 );

		if ( ! in_array( 'idx_kudos_id', $indexes, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table}` ADD KEY idx_kudos_id (kudos_id)" );
		}

		update_option( $flag_key, '1' );
	}

	/**
	 * One-time purge of `skip` notifications left behind by <= 1.6.2.
	 *
	 * 1.6.2 surfaced award-skips ("You've hit your daily limit for this action")
	 * as member toasts and persisted every one to the durable queue. 1.6.3 fixed
	 * the default so no NEW skip rows are written - but nothing removed the rows
	 * already there, and the daily prune only ages them out IF WP-Cron fires,
	 * which it silently never does on DISABLE_WP_CRON installs with no real
	 * crontab. Those sites would keep nagging their members indefinitely after
	 * upgrading. A QA install had 30,197 such rows for a single member.
	 *
	 * A skip toast is worthless the moment it is stale, so these are deleted
	 * outright rather than aged out.
	 *
	 * Resumable by design: the done-flag is set ONLY when a short batch proves
	 * the backlog is drained. If a site has more skip rows than one request
	 * should delete, the remainder is picked up on the next request instead of
	 * this method either blocking the page or giving up and leaving rows behind.
	 *
	 * @since 1.6.4
	 */
	private static function ensure_notifications_skip_purge(): void {
		$flag_key = 'wb_gam_feature_notifications_skip_purge_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		// Nothing to purge until the queue table itself exists.
		if ( ! get_option( 'wb_gam_feature_notifications_queue_v1' ) ) {
			return;
		}

		// Deliberately gentler than the cron prune: this runs on a page request,
		// so it trades a couple of extra requests for never stalling one.
		$batch_size  = 1000;
		$max_batches = 5;

		global $wpdb;

		for ( $batch = 0; $batch < $max_batches; $batch++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$deleted = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->prefix}wb_gam_notifications_queue WHERE event_type = %s LIMIT %d",
					'skip',
					$batch_size
				)
			);

			if ( ! is_int( $deleted ) ) {
				return; // Query error - leave the flag unset and retry next request.
			}

			if ( $deleted < $batch_size ) {
				// Short batch: no skip rows remain. Done for good.
				update_option( $flag_key, '1' );
				return;
			}
		}

		// Hit the per-request cap with rows still to go - resume next request.
	}

	/**
	 * Create wb_gam_side_effect_failures on existing installs.
	 *
	 * Backing table for SideEffectDispatcher (v2.1 - decoupled side
	 * effects). Holds failed level-up / streak / webhook handlers for
	 * cron-driven reconciliation. See
	 * plan/STABILITY-AND-ARCHITECTURE-V2.md §4.v2.1.
	 *
	 * Idempotent - feature-flag gated.
	 *
	 * @since 1.5.0
	 */
	private static function ensure_side_effect_failures_table(): void {
		$flag_key = 'wb_gam_feature_side_effect_failures_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_side_effect_failures (
			id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_id        VARCHAR(64)     NOT NULL,
			user_id         BIGINT UNSIGNED NOT NULL,
			side_effect     VARCHAR(64)     NOT NULL,
			points          INT             NOT NULL DEFAULT 0,
			event_payload   TEXT            NOT NULL,
			error_message   VARCHAR(500)    NOT NULL DEFAULT '',
			retry_count     TINYINT UNSIGNED NOT NULL DEFAULT 0,
			status          VARCHAR(20)     NOT NULL DEFAULT 'pending',
			last_attempt_at DATETIME        NULL,
			created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY idx_status_attempt (status, last_attempt_at),
			KEY idx_event_id       (event_id)
			) {$charset};"
		);

		update_option( $flag_key, '1' );
	}

	/**
	 * Migrate API keys from the legacy plaintext wp_options blob to the new
	 * dedicated wb_gam_api_keys table with hashed storage.
	 *
	 * Why: pre-1.1 stored full keys verbatim in `wb_gam_api_keys` option.
	 * DB backups, `wp option get`, and any plugin with admin DB access could
	 * read live credentials. Schema/storage redesign hashes the key with
	 * SHA-256(wp_salt('auth') . $key) - the lookup is O(1) on the unique
	 * index, the secret never lives in the DB.
	 *
	 * Migration policy: there is NO automatic re-hash of legacy keys, because
	 * (a) hashing requires the plaintext we're trying to remove, and (b) we
	 * want admins to consciously rotate keys after the security upgrade.
	 * The legacy wp_options entry is deleted on first migration; admins
	 * regenerate keys for paired remote sites via the API Keys admin page.
	 * One-time admin notice surfaces the rotation requirement.
	 *
	 * Idempotent: feature-flag gated.
	 */
	private static function ensure_api_keys_table(): void {
		$flag_key = 'wb_gam_feature_api_keys_table_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_api_keys (
			id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			key_hash    VARCHAR(64)     NOT NULL,
			key_prefix  VARCHAR(16)     NOT NULL,
			key_suffix  VARCHAR(8)      NOT NULL,
			label       VARCHAR(255)    NOT NULL,
			user_id     BIGINT UNSIGNED NOT NULL,
			site_id     VARCHAR(64)     DEFAULT NULL,
			is_active   TINYINT(1)      NOT NULL DEFAULT 1,
			created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			last_used   DATETIME        DEFAULT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY idx_key_hash (key_hash),
			KEY idx_active (is_active),
			KEY idx_user_id (user_id)
		) $charset;"
		);

		// Drop the legacy plaintext option. Existing pairings break - by
		// design - admins regenerate keys via the API Keys admin page.
		$had_legacy = (bool) get_option( 'wb_gam_api_keys' );
		delete_option( 'wb_gam_api_keys' );

		if ( $had_legacy ) {
			set_transient( 'wb_gam_api_keys_legacy_purged', '1', WEEK_IN_SECONDS );
		}

		update_option( $flag_key, '1' );
	}

	private static function ensure_submissions_table(): void {
		$flag_key = 'wb_gam_feature_submissions_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_submissions (
			id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id      BIGINT UNSIGNED NOT NULL,
			action_id    VARCHAR(60)     NOT NULL,
			evidence     TEXT            NULL,
			evidence_url VARCHAR(2048)   NULL,
			status       VARCHAR(20)     NOT NULL DEFAULT 'pending',
			reviewer_id  BIGINT UNSIGNED NULL,
			notes        TEXT            NULL,
			reviewed_at  DATETIME        NULL,
			created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY idx_user_status (user_id, status),
			KEY idx_status_created (status, created_at)
		) $charset;"
		);

		update_option( $flag_key, '1' );
	}

	/**
	 * Add a UNIQUE KEY (user_id, period, point_type) to wb_gam_leaderboard_cache
	 * so write_snapshot can use INSERT ... ON DUPLICATE KEY UPDATE instead
	 * of TRUNCATE + INSERT. Removes the brief read-through window on every
	 * 5-minute cron tick where reads fell back to the live SUM.
	 *
	 * Idempotent: feature-flag gated. Drops the legacy
	 * idx_user_type_period non-unique key first since it would conflict
	 * with the new UNIQUE on the same columns.
	 *
	 * @since 1.0.0
	 */
	private static function ensure_leaderboard_cache_unique_key(): void {
		$flag_key = 'wb_gam_feature_leaderboard_cache_unique_key_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wb_gam_leaderboard_cache';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = (array) $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 );

		if ( in_array( 'idx_user_type_period', $existing, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX idx_user_type_period" );
		}
		if ( ! in_array( 'uniq_user_period_type', $existing, true ) ) {
			// Truncate first to avoid duplicate-key collisions on existing rows.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "TRUNCATE TABLE `{$table}`" );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE `{$table}` ADD UNIQUE KEY uniq_user_period_type (user_id, period, point_type)" );
		}

		update_option( $flag_key, '1' );
	}

	/**
	 * Create + backfill `wb_gam_user_totals` so PointsEngine::get_total() can
	 * read a single PK row instead of running SUM against the full ledger.
	 *
	 * Idempotent: feature-flag gated. Backfill is one-shot - uses
	 * `INSERT ... ON DUPLICATE KEY UPDATE` with a SUM subquery so subsequent
	 * runs are no-ops on already-populated rows.
	 *
	 * @since 1.0.0
	 */
	private static function ensure_user_totals_table(): void {
		$flag_key = 'wb_gam_feature_user_totals_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$charset = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_user_totals (
			user_id    BIGINT UNSIGNED NOT NULL,
			point_type VARCHAR(60)     NOT NULL DEFAULT 'points',
			total      BIGINT          NOT NULL DEFAULT 0,
			earned     BIGINT          NOT NULL DEFAULT 0,
			PRIMARY KEY (user_id, point_type),
			KEY idx_type_total (point_type, total),
			KEY idx_type_earned (point_type, earned)
		) $charset;"
		);

		// One-shot backfill from existing ledger.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"INSERT INTO {$wpdb->prefix}wb_gam_user_totals (user_id, point_type, total)
			 SELECT user_id, point_type, COALESCE(SUM(points), 0)
			   FROM {$wpdb->prefix}wb_gam_points
			  GROUP BY user_id, point_type
			 ON DUPLICATE KEY UPDATE total = VALUES(total)"
		);

		update_option( $flag_key, '1' );
	}

	/**
	 * A singular name per point type (1.6.5), so an amount of one reads "+1 Point", not "+1 Points".
	 *
	 * Optional: blank means the plural name is used for every amount (right for names like "Karma"
	 * or "XP"). The default type keeps its seeded pair, Points / Point.
	 *
	 * @since 1.6.5
	 */
	private static function ensure_point_type_singular(): void {
		$flag_key = 'wb_gam_feature_point_type_singular_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wb_gam_point_types';
		if ( ! $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'label_singular'" ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `label_singular` VARCHAR(100) NOT NULL DEFAULT '' AFTER `label`" );
		}
		$wpdb->query( "UPDATE `{$table}` SET label_singular = 'Point' WHERE label = 'Points' AND label_singular = ''" );
		wp_cache_delete( 'point_types_all', 'wb_gamification' );
		wp_cache_delete( 'point_types_default', 'wb_gamification' );

		update_option( $flag_key, '1' );
	}

	/**
	 * Earned points (1.6.5): a spend flag on the ledger and an indexed `earned` total per member.
	 *
	 * A level and a leaderboard place follow the points a member EARNED, so spending points on a reward
	 * or a currency exchange never costs either (owner decision 2026-09-27). The ledger marks spend
	 * rows (`is_spend`); `wb_gam_user_totals.earned` is the sum of every other row, indexed for the
	 * all-time board the way `total` is.
	 *
	 * Backfill: spend rows are the redemption, redemption-refund and currency-exchange debit rows, plus
	 * BuddyNext Pro's membership checkout (`bn_membership`), the only other spend that shipped before
	 * the flag existed. A third-party spend through wb_gam_spend_points() before 1.6.5 cannot be told
	 * from a deduction and stays counted as one.
	 *
	 * Also drops `wb_gam_user_totals.updated_at`: nothing read it, and MySQL stamped it with the
	 * database server's clock, which broke the UTC storage rule.
	 *
	 * @since 1.6.5
	 */
	private static function ensure_earned_points(): void {
		$flag_key = 'wb_gam_feature_earned_points_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$points = $wpdb->prefix . 'wb_gam_points';
		$totals = $wpdb->prefix . 'wb_gam_user_totals';

		if ( ! $wpdb->get_var( "SHOW COLUMNS FROM `{$points}` LIKE 'is_spend'" ) ) {
			$wpdb->query( "ALTER TABLE `{$points}` ADD COLUMN `is_spend` TINYINT(1) NOT NULL DEFAULT 0" );
		}
		$wpdb->query(
			"UPDATE `{$points}` SET is_spend = 1
			  WHERE action_id IN ( 'redemption', 'redemption_refund', 'bn_membership' )
			     OR ( action_id LIKE 'convert\\_%' AND points < 0 )"
		);

		if ( ! $wpdb->get_var( "SHOW COLUMNS FROM `{$totals}` LIKE 'earned'" ) ) {
			$wpdb->query( "ALTER TABLE `{$totals}` ADD COLUMN `earned` BIGINT NOT NULL DEFAULT 0 AFTER `total`, ADD KEY `idx_type_earned` (`point_type`, `earned`)" );
		}
		foreach ( array( 'spent', 'updated_at' ) as $gone ) {
			if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$totals}` LIKE %s", $gone ) ) ) {
				$wpdb->query( "ALTER TABLE `{$totals}` DROP COLUMN `{$gone}`" );
			}
		}
		$wpdb->query(
			"UPDATE `{$totals}` t
			   JOIN ( SELECT user_id, point_type, SUM( points ) AS earned
			            FROM `{$points}`
			           WHERE is_spend = 0
			           GROUP BY user_id, point_type ) e
			     ON e.user_id = t.user_id AND e.point_type = t.point_type
			    SET t.earned = e.earned"
		);

		delete_option( 'wb_gam_feature_user_totals_spent_v1' ); // Pre-release name of this step.
		update_option( $flag_key, '1' );
	}

	/**
	 * Add `point_type` column to `wb_gam_leaderboard_cache` so the snapshot
	 * cron can pre-aggregate per-currency rankings (otherwise a multi-currency
	 * site falls through to the live SUM query against `wb_gam_points` for
	 * every non-primary leaderboard read - fatal at 100k users).
	 *
	 * Idempotent: column existence guard + INSERT IGNORE-style flag.
	 *
	 * @since 1.0.0
	 */
	private static function ensure_leaderboard_cache_point_type_column(): void {
		$flag_key = 'wb_gam_feature_leaderboard_cache_point_type_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wb_gam_leaderboard_cache';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- bootstrapped table name.
		$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM $table LIKE %s", 'point_type' ) );

		if ( ! $exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- bootstrap-time DDL.
			$wpdb->query( "ALTER TABLE $table ADD COLUMN point_type VARCHAR(60) NOT NULL DEFAULT 'points' AFTER period" );
			// Drop legacy single-type indexes; replace with type-aware composites.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE $table DROP INDEX idx_period_rank, DROP INDEX idx_user_period, ADD KEY idx_type_period_rank (point_type, period, `rank`), ADD KEY idx_user_type_period (user_id, point_type, period)" );
			// Existing rows were filled with DEFAULT 'points' but on a multi-
			// currency site they were aggregated across all currencies - the
			// data is misleading. TRUNCATE so the next snapshot cron rebuilds
			// every (period × point_type) combination cleanly. Reads will
			// fall through to the live SUM until the next 5-minute cron tick.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "TRUNCATE TABLE $table" );
		}

		update_option( $flag_key, '1' );
	}

	/**
	 * Add the `prev_rank` column so the leaderboard can show real rank-change
	 * trend arrows. The snapshot writer captures the previous tick's rank here on
	 * every UPSERT; without the column every row would report a flat 0 delta.
	 * Idempotent - guarded by a SHOW COLUMNS check and a one-time flag.
	 *
	 * @since 1.0.0
	 */
	private static function ensure_leaderboard_cache_prev_rank_column(): void {
		$flag_key = 'wb_gam_feature_leaderboard_cache_prev_rank_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wb_gam_leaderboard_cache';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- bootstrapped table name.
		$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM $table LIKE %s", 'prev_rank' ) );

		if ( ! $exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- bootstrap-time DDL.
			$wpdb->query( "ALTER TABLE $table ADD COLUMN prev_rank INT UNSIGNED NOT NULL DEFAULT 0 AFTER `rank`" );
		}

		update_option( $flag_key, '1' );
	}

	/**
	 * Create the `wb_gam_point_type_conversions` table on existing sites.
	 * Idempotent - `dbDelta` is safe to re-run; flag stops the work after first
	 * successful pass.
	 *
	 * @since 1.0.0
	 */
	private static function ensure_point_type_conversions_table(): void {
		$flag_key = 'wb_gam_feature_point_type_conversions_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$charset = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_point_type_conversions (
			id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			from_type           VARCHAR(60)     NOT NULL,
			to_type             VARCHAR(60)     NOT NULL,
			from_amount         INT UNSIGNED    NOT NULL,
			to_amount           INT UNSIGNED    NOT NULL,
			min_convert         INT UNSIGNED    NOT NULL DEFAULT 1,
			cooldown_seconds    INT UNSIGNED    NOT NULL DEFAULT 0,
			max_per_day         INT UNSIGNED    NOT NULL DEFAULT 0,
			is_active           TINYINT(1)      NOT NULL DEFAULT 1,
			created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY pair (from_type, to_type),
			KEY idx_from_active (from_type, is_active),
			KEY idx_to_active (to_type, is_active)
		) $charset;"
		);

		update_option( $flag_key, '1' );
	}

	/**
	 * Add `point_type` column to `wb_gam_redemption_items` so each reward can
	 * be priced in a specific currency. Idempotent - guards on column existence.
	 *
	 * @since 1.0.0
	 */
	private static function ensure_redemption_point_type_column(): void {
		$flag_key = 'wb_gam_feature_redemption_point_type_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wb_gam_redemption_items';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- bootstrapped table name.
		$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM $table LIKE %s", 'point_type' ) );

		if ( ! $exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- bootstrap-time DDL.
			$wpdb->query( "ALTER TABLE $table ADD COLUMN point_type VARCHAR(60) NOT NULL DEFAULT 'points' AFTER points_cost" );
		}

		update_option( $flag_key, '1' );
	}

	/**
	 * Ensure `wb_gam_point_types` table exists and `point_type` columns are present
	 * on `wb_gam_points` and `wb_gam_events`.
	 *
	 * Idempotent - guards on column existence (information_schema lookup) and uses
	 * `INSERT IGNORE` for the default-type seed.
	 *
	 * @since 1.0.0
	 */
	private static function ensure_point_types_schema(): void {
		$flag_key = 'wb_gam_feature_point_types_v1';
		if ( get_option( $flag_key ) ) {
			return;
		}

		global $wpdb;
		$charset = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// 1. Create the point_types table if missing (dbDelta is idempotent).
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_point_types (
			slug        VARCHAR(60)     NOT NULL,
			label       VARCHAR(100)    NOT NULL,
			label_singular VARCHAR(100) NOT NULL DEFAULT '',
			description TEXT,
			icon        VARCHAR(100)    DEFAULT NULL,
			is_default  TINYINT(1)      NOT NULL DEFAULT 0,
			position    INT UNSIGNED    NOT NULL DEFAULT 0,
			created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (slug),
			KEY idx_default (is_default)
		) $charset;"
		);

		// 2. Add point_type column to wb_gam_points if missing.
		self::add_point_type_column( $wpdb->prefix . 'wb_gam_points', 'AFTER points' );

		// 3. Add point_type column to wb_gam_events if missing.
		self::add_point_type_column( $wpdb->prefix . 'wb_gam_events', 'AFTER metadata' );

		// 4. Seed the default 'points' type. INSERT IGNORE = no duplicate on re-run.
		//
		// This runs on plugins_loaded, before WordPress may load a translation (a call to __() here logs
		// "_load_textdomain_just_in_time was called incorrectly" on WP 6.7+). Only the activation
		// request, which runs after init, seeds translated names; this path seeds the English names.
		$after_init = (bool) did_action( 'init' );
		$label      = $after_init ? __( 'Points', 'wb-gamification' ) : 'Points';
		$singular   = $after_init ? __( 'Point', 'wb-gamification' ) : 'Point';
		$desc       = $after_init
			? __( 'Primary points currency. Renamable; the slug stays as `points` for back-compat.', 'wb-gamification' )
			: 'Primary points currency. Renamable; the slug stays as `points` for back-compat.';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- bootstrapped table name; INSERT IGNORE on PK.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->prefix}wb_gam_point_types (slug, label, label_singular, description, icon, is_default, position) VALUES (%s, %s, %s, %s, %s, %d, %d)",
				'points',
				$label,
				$singular,
				$desc,
				'star',
				1,
				0
			)
		);

		update_option( $flag_key, '1' );
	}

	/**
	 * Add a `point_type VARCHAR(60) NOT NULL DEFAULT 'points'` column to a table
	 * if it does not already exist.
	 *
	 * @param string $table       Fully-qualified table name (with prefix).
	 * @param string $position_sql `AFTER <col>` or empty string for end-of-row.
	 */
	private static function add_point_type_column( string $table, string $position_sql ): void {
		global $wpdb;

		// Check existing columns. SHOW COLUMNS is the idiomatic guard for ALTER idempotency.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name validated upstream.
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				"SHOW COLUMNS FROM $table LIKE %s",
				'point_type'
			)
		);

		if ( $exists ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- bootstrap-time DDL; column / table names validated upstream; default is a static string literal.
		$wpdb->query( "ALTER TABLE $table ADD COLUMN point_type VARCHAR(60) NOT NULL DEFAULT 'points' $position_sql" );

		// Add the user/type/created index for fast per-type balance queries.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- bootstrap-time index creation.
		$index_exists = $wpdb->get_var(
			$wpdb->prepare(
				"SHOW INDEX FROM $table WHERE Key_name = %s",
				'idx_user_type_created'
			)
		);
		if ( ! $index_exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- bootstrap-time DDL.
			$wpdb->query( "ALTER TABLE $table ADD KEY idx_user_type_created (user_id, point_type, created_at)" );
		}
	}

	// ── Dispatcher ───────────────────────────────────────────────────────────────

	/**
	 * Execute all migrations that are newer than the given version.
	 *
	 * @param string $from Current stored db_version (e.g. "0.1.0").
	 */
	private static function run( string $from ): void {
		foreach ( self::get_upgrades() as $version => $method ) {
			if ( version_compare( $from, $version, '<' ) ) {
				self::$method();
			}
		}
	}

	/**
	 * Map of "upgrade to this version" => method name.
	 * Must be in ascending version order.
	 *
	 * @return array<string, string>
	 */
	private static function get_upgrades(): array {
		return array(
			'0.1.0' => 'upgrade_to_0_1_0',
			'0.2.0' => 'upgrade_to_0_2_0',
			'0.3.0' => 'upgrade_to_0_3_0',
			'0.5.0' => 'upgrade_to_0_5_0',
			'1.0.0' => 'upgrade_to_1_0_0',
			'1.1.0' => 'upgrade_to_1_1_0',
			'1.2.0' => 'upgrade_to_1_2_0',
			'1.4.0' => 'upgrade_to_1_4_0',
			'1.5.4' => 'upgrade_to_1_5_4',
			'1.5.5' => 'upgrade_to_1_5_5',
			'1.6.4' => 'upgrade_to_1_6_4',
			'1.6.8' => 'upgrade_to_1_6_8',
			'1.7.1' => 'upgrade_to_1_7_1',
		);
	}

	/**
	 * 1.7.1 - streak rows an admin reset before 1.7.1 hold 0000-00-00.
	 *
	 * StreakEngine::admin_reset() wrote '' to the DATE column, stored as
	 * 0000-00-00 (and refused outright by a strict-mode server). Such a row
	 * means "no active day": set it to NULL, as reset now writes it (Basecamp
	 * 10560854068). Compared as < 1000-01-01 so a strict SQL mode does not trip
	 * over the zero-date literal. Idempotent: no row matches a second time.
	 *
	 * @since 1.7.1
	 */
	private static function upgrade_to_1_7_1(): void {
		global $wpdb;

		$streaks = $wpdb->prefix . 'wb_gam_streaks';
		if ( $streaks === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $streaks ) ) ) {
			$wpdb->query( "UPDATE `{$streaks}` SET last_active = NULL WHERE last_active < '1000-01-01'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; fixed value.
		}
	}

	/**
	 * 1.6.8 - index the content-removal lookup, and redraw the activity-stream cards.
	 *
	 * Removing a post, comment, upload or topic takes its award back
	 * ({@see PointsEngine::reverse_object_awards()}), which reads the ledger by (action_id, object_id)
	 * once per removed item. Without this index a bulk delete of 2,000 posts would scan the ledger
	 * 2,000 times. Fresh installs get it from the CREATE TABLE in Installer.
	 *
	 * Idempotent: SHOW INDEX first; adding an index touches no row.
	 *
	 * @since 1.6.8
	 */
	private static function upgrade_to_1_6_8(): void {
		global $wpdb;

		$points = $wpdb->prefix . 'wb_gam_points';

		if ( $points === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $points ) ) ) {
			$has_index = $wpdb->get_results(
				$wpdb->prepare( "SHOW INDEX FROM `{$points}` WHERE Key_name = %s", 'idx_action_object' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			);

			if ( empty( $has_index ) ) {
				$wpdb->query( "ALTER TABLE `{$points}` ADD KEY `idx_action_object` (`action_id`, `object_id`)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- DDL.
			}

			// Awards start recording their object from here. Content paid before this moment is
			// recognised by its date (PointsEngine::is_legacy_object()). Only on a site with history;
			// add_option keeps the first stamp if this step runs again.
			if ( $wpdb->get_var( "SELECT 1 FROM `{$points}` LIMIT 1" ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				add_option( PointsEngine::OBJECT_AWARDS_SINCE_OPTION, current_time( 'mysql', true ), '', false );
			}
		}

		// Activity-stream cards from earlier versions get the 1.6.8 card markup. Upgrades run on
		// plugins_loaded:1, before BuddyPress loads its activity functions, so test for the plugin's
		// class (defined when its main file loads); the batch itself checks the activity component.
		if ( self::buddypress_present() ) {
			\WBGam\BuddyPress\Stream\Backfiller::run();
		}
	}

	/**
	 * 1.6.4 - index the kudos abuse-detection GROUP BY.
	 *
	 * The moderation page groups live kudos by (giver_id, receiver_id) to surface pairs trading kudos
	 * back and forth. No index led on `revoked_at`, so MySQL had to build a temp table and scan every
	 * kudos row on the site to answer it -- EXPLAIN said `Using temporary`, every time a moderator
	 * opened the page. Invisible on a young site; a full scan of a table that only ever grows on an
	 * old one (nothing prunes kudos, and nothing should -- they are member-authored content).
	 *
	 * Fresh installs get this from the CREATE TABLE in Installer. This is the same index for sites
	 * that already exist.
	 *
	 * Idempotent: checks SHOW INDEX first, so re-running does nothing. Adding an index does not touch
	 * a single row of data.
	 *
	 * @since 1.6.4
	 */
	private static function upgrade_to_1_6_4(): void {
		global $wpdb;

		$kudos = $wpdb->prefix . 'wb_gam_kudos';

		if ( $kudos === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $kudos ) ) ) {
			$has_index = $wpdb->get_results(
				$wpdb->prepare( "SHOW INDEX FROM `{$kudos}` WHERE Key_name = %s", 'idx_abuse_pairs' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			);

			if ( empty( $has_index ) ) {
				$wpdb->query( "ALTER TABLE `{$kudos}` ADD KEY `idx_abuse_pairs` (`revoked_at`, `giver_id`, `receiver_id`)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- DDL.
			}
		}

		// Badge sharing becomes a member's decision instead of a guessable URL.
		//
		// The share card, the OpenBadges credential and the public share page all keyed on
		// (badge_id, user_id) and asked nobody's permission, so anyone could walk those two numbers and
		// read which badges a member holds -- including a member with a private profile. `shared_at`
		// records the member's own choice to publish, and all three surfaces now refuse to serve a
		// badge that has not been published.
		//
		// Existing badges start NULL: private. This WILL break a share link a member has already posted
		// somewhere, and that is the intended trade -- the alternative is to keep publishing, with no
		// consent, the achievements of every member who never asked for it. An owner who knowingly
		// relied on the old behaviour restores it with `wp wb-gamification share grandfather`.
		$badges = $wpdb->prefix . 'wb_gam_user_badges';

		if ( $badges !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $badges ) ) ) {
			return;
		}

		$has_column = $wpdb->get_results(
			$wpdb->prepare( "SHOW COLUMNS FROM `{$badges}` LIKE %s", 'shared_at' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		);

		if ( ! empty( $has_column ) ) {
			return;
		}

		$wpdb->query( "ALTER TABLE `{$badges}` ADD COLUMN `shared_at` DATETIME DEFAULT NULL AFTER `expires_at`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- DDL.
	}

	/**
	 * 1.5.5 - migrate legacy BuddyPress activity rows to the unified content
	 * card.
	 *
	 * The 1.4.0 activity redesign introduced {@see \WBGam\BuddyPress\Stream\ActivityCard}
	 * and a {@see \WBGam\BuddyPress\Stream\Backfiller} to convert pre-redesign
	 * rows (a bare `<img>` + plain `<strong>` text) to the card markup - but the
	 * Backfiller was never wired into any boot/upgrade path, so on every existing
	 * install the old rows stayed in the legacy format. The result was a mixed
	 * activity stream: new events rendered as cards, historical ones as plain
	 * run-together text. This migration runs the Backfiller once at the upgrade
	 * boundary so the whole stream is consistent.
	 *
	 * Idempotent: the Backfiller only rewrites rows still missing the card markup
	 * and skips any whose source record (badge def / level / kudos) no longer
	 * exists, so re-running is a no-op. Guarded on BuddyPress being available.
	 *
	 * @since 1.5.5
	 */
	private static function upgrade_to_1_5_5(): void {
		if ( ! self::buddypress_present() ) {
			return;
		}
		\WBGam\BuddyPress\Stream\Backfiller::run();
	}

	/**
	 * Is BuddyPress (or BuddyBoss) active? Usable on plugins_loaded:1, where its functions are not
	 * loaded yet: the BuddyPress class is defined as soon as its main plugin file is included.
	 */
	private static function buddypress_present(): bool {
		return class_exists( 'BuddyPress', false );
	}

	/**
	 * 1.5.4 - force a rewrite-rule flush so the WooCommerce My Account
	 * "Achievements" endpoint (/my-account/achievements/) resolves on existing
	 * installs.
	 *
	 * Why this is keyed to a version migration rather than only the runtime
	 * self-heal in {@see \WBGam\Integrations\WooCommerce\AccountIntegration}:
	 * finding #5 of AUDIT-VERDICT.md (2026-06-05) was a one-shot
	 * `flush_rewrite_rules` guarded by the `wb_gam_wc_account_endpoint_v1`
	 * option. On installs that set that option in a build *before* the endpoint
	 * existed (or before WooCommerce's account router knew the query var), the
	 * guard was already "spent," so the flush never re-ran and the endpoint
	 * 404'd forever. AccountIntegration now probes the stored `rewrite_rules`
	 * and self-heals on `init`, but that probe is a no-op on sites whose
	 * permalinks are plain and only fires once WooCommerce has assembled its
	 * account rules. This migration gives upgrading sites a single deterministic
	 * flush at the upgrade boundary so the endpoint starts resolving on the next
	 * request, independent of the runtime probe's preconditions.
	 *
	 * Idempotent: `flush_rewrite_rules` is safe to call repeatedly, and the
	 * version gate in {@see run()} means this fires once per upgrade to 1.5.4.
	 * Drops the spent legacy guard so AccountIntegration's probe re-asserts the
	 * option as the source of truth on the next boot.
	 *
	 * @since 1.5.4
	 */
	private static function upgrade_to_1_5_4(): void {
		// Drop the spent one-shot guard so AccountIntegration::add_endpoint()
		// (which runs on `init`, after WooCommerce registers its account query
		// vars) re-evaluates the stored rewrite rules and re-asserts the option.
		delete_option( 'wb_gam_wc_account_endpoint_v1' );

		// Deterministic upgrade-boundary flush. The achievements endpoint is
		// registered on `init`; when WordPress rebuilds the rules after this
		// flush the rewrite is present, so the next request resolves it. Soft
		// flush (no .htaccess rewrite) - the endpoint lives in the pretty-
		// permalink rewrite table, which a soft flush regenerates.
		if ( function_exists( 'flush_rewrite_rules' ) ) {
			flush_rewrite_rules( false );
		}

		// Repair zero-date expires_at rows written by 1.5.0–1.5.3 (Basecamp
		// 9985131435): award_badge() passed null through $wpdb->prepare() %s,
		// storing '' → 0000-00-00, which hides every earned badge from the
		// `expires_at IS NULL OR expires_at > now` visibility filter. Restores
		// NULL (or earned_at + validity_days) and busts earned-badge caches.
		\WBGam\Engine\BadgeEngine::repair_zero_date_expiry();
	}

	/**
	 * 1.4.0 - resync user-meta level cache against the points ledger.
	 *
	 * Reported in Basecamp card 9914892576 ("Member levels are not getting
	 * updated"). On every install we've seen with seeded test data or a
	 * migrated points ledger, `wb_gam_level_id` and `wb_gam_level_name` in
	 * user_meta drift from what {@see LevelEngine::get_level_for_points()}
	 * computes from the same ledger. The drift is invisible until a UI
	 * surface reads the cached meta directly (BP profile, BP directory,
	 * `members` REST response) instead of routing through LevelEngine.
	 *
	 * This one-shot migration recomputes the canonical level for every user
	 * with a points row, writes both meta keys back to the engine-derived
	 * pair, and clears the per-request level cache so the next read sees
	 * fresh values. Subsequent stale rows are caught by the self-heal added
	 * to LevelEngine::get_level_for_user(), but doing the bulk pass once at
	 * upgrade keeps users from waiting for someone to view their profile
	 * before the rank shown on the directory matches the ledger.
	 */
	private static function upgrade_to_1_4_0(): void {
		global $wpdb;

		$ids = $wpdb->get_col(
			"SELECT DISTINCT user_id FROM `{$wpdb->prefix}wb_gam_points`"
		);
		if ( empty( $ids ) ) {
			return;
		}

		foreach ( $ids as $uid ) {
			$user_id = (int) $uid;
			if ( $user_id <= 0 ) {
				continue;
			}
			$level = \WBGam\Engine\LevelEngine::get_level_for_user( $user_id );
			if ( ! $level ) {
				continue;
			}
			// `get_level_for_user()` already self-heals - the explicit
			// `update_user_meta` here is belt-and-braces so the migration
			// remains correct if the self-heal is ever removed.
			update_user_meta( $user_id, 'wb_gam_level_id', $level['id'] );
			update_user_meta( $user_id, 'wb_gam_level_name', $level['name'] );
		}
	}

	// ── Migrations ───────────────────────────────────────────────────────────────

	/**
	 * 0.3.0 - add credential expiry columns.
	 *   wb_gam_badge_defs.validity_days  - days a credential remains valid (NULL = forever)
	 *   wb_gam_user_badges.expires_at    - computed on award from validity_days
	 */
	private static function upgrade_to_0_3_0(): void {
		global $wpdb;

		$defs  = $wpdb->prefix . 'wb_gam_badge_defs';
		$ubadg = $wpdb->prefix . 'wb_gam_user_badges';

		$def_cols = $wpdb->get_col( "SHOW COLUMNS FROM `{$defs}`", 0 );
		if ( ! in_array( 'validity_days', $def_cols, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE `{$defs}` ADD COLUMN `validity_days` INT UNSIGNED DEFAULT NULL AFTER `is_credential`" );
		}

		$badge_cols = $wpdb->get_col( "SHOW COLUMNS FROM `{$ubadg}`", 0 );
		if ( ! in_array( 'expires_at', $badge_cols, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE `{$ubadg}` ADD COLUMN `expires_at` DATETIME DEFAULT NULL AFTER `earned_at`, ADD KEY `idx_expires_at` (`expires_at`)" );
		}
	}

	/**
	 * 0.2.0 - rename community_challenges columns to match CommunityChallengeEngine;
	 *          add composite and auxiliary indexes.
	 */
	private static function upgrade_to_0_2_0(): void {
		global $wpdb;

		$cc = $wpdb->prefix . 'wb_gam_community_challenges';

		// Rename columns only if the old names still exist.
		$cols = $wpdb->get_col( "SHOW COLUMNS FROM `{$cc}`", 0 );

		if ( in_array( 'action_id', $cols, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE `{$cc}` CHANGE `action_id` `target_action` VARCHAR(100) NOT NULL" );
		}
		if ( in_array( 'target', $cols, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE `{$cc}` CHANGE `target` `target_count` BIGINT UNSIGNED NOT NULL" );
		}
		if ( in_array( 'current_count', $cols, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE `{$cc}` CHANGE `current_count` `global_progress` BIGINT UNSIGNED DEFAULT 0" );
		}

		// Rename KEY action_id → target_action (MySQL 8+ syntax; safe to ignore failure on older versions).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( "ALTER TABLE `{$cc}` RENAME INDEX `action_id` TO `target_action`" );

		// Add composite index for cap-check queries on points ledger.
		$pts = $wpdb->prefix . 'wb_gam_points';
		$idx = $wpdb->get_var( "SHOW INDEX FROM `{$pts}` WHERE Key_name = 'idx_user_action_created'" );
		if ( ! $idx ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE `{$pts}` ADD KEY `idx_user_action_created` (user_id, action_id, created_at)" );
		}

		// Index for leaderboard opt-out queries.
		$prefs = $wpdb->prefix . 'wb_gam_member_prefs';
		$idx   = $wpdb->get_var( "SHOW INDEX FROM `{$prefs}` WHERE Key_name = 'idx_opt_out'" );
		if ( ! $idx ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE `{$prefs}` ADD KEY `idx_opt_out` (leaderboard_opt_out)" );
		}

		// Composite index for challenge status+action queries.
		$chal = $wpdb->prefix . 'wb_gam_challenges';
		$idx  = $wpdb->get_var( "SHOW INDEX FROM `{$chal}` WHERE Key_name = 'idx_status_action'" );
		if ( ! $idx ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE `{$chal}` ADD KEY `idx_status_action` (status, action_id)" );
		}
	}

	/**
	 * 0.5.0 - add badge eligibility limits.
	 *   wb_gam_badge_defs.closes_at   - stop awarding after this datetime (NULL = no cutoff)
	 *   wb_gam_badge_defs.max_earners - stop awarding after N members earn it (NULL = unlimited)
	 */
	private static function upgrade_to_0_5_0(): void {
		global $wpdb;

		$defs     = $wpdb->prefix . 'wb_gam_badge_defs';
		$def_cols = $wpdb->get_col( "SHOW COLUMNS FROM `{$defs}`", 0 );

		if ( ! in_array( 'closes_at', $def_cols, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE `{$defs}` ADD COLUMN `closes_at` DATETIME DEFAULT NULL AFTER `validity_days`" );
		}

		if ( ! in_array( 'max_earners', $def_cols, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE `{$defs}` ADD COLUMN `max_earners` INT UNSIGNED DEFAULT NULL AFTER `closes_at`" );
		}
	}

	/**
	 * 0.1.0 → add `created_at` to wb_gam_challenge_log (missed in initial schema).
	 */
	private static function upgrade_to_0_1_0(): void {
		global $wpdb;

		$table  = $wpdb->prefix . 'wb_gam_challenge_log';
		$column = 'created_at';

		// Check if column already exists before altering.
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.COLUMNS
				  WHERE TABLE_SCHEMA = %s
				    AND TABLE_NAME   = %s
				    AND COLUMN_NAME  = %s',
				DB_NAME,
				$table,
				$column
			)
		);

		if ( ! $exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query(
				"ALTER TABLE `{$table}`
				 ADD COLUMN `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				 ADD KEY `created_at` (`created_at`)"
			);
		}
	}

	/**
	 * 1.0.0 → create wb_gam_leaderboard_cache table, add site_id to events, drop unused wb_gam_partners.
	 */
	private static function upgrade_to_1_0_0(): void {
		global $wpdb;

		$charset     = $wpdb->get_charset_collate();
		$cache_table = $wpdb->prefix . 'wb_gam_leaderboard_cache';

		// Create the leaderboard snapshot cache table if it does not exist.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
		// Note: `rank` is a MySQL 8.0 reserved word - must be backtick-escaped.
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS `{$cache_table}` (
				id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id      BIGINT UNSIGNED NOT NULL,
				period       VARCHAR(20)     NOT NULL DEFAULT 'all',
				total_points BIGINT          NOT NULL DEFAULT 0,
				`rank`       INT UNSIGNED    NOT NULL DEFAULT 0,
				updated_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY (id),
				KEY idx_period_rank (period, `rank`),
				KEY idx_user_period (user_id, period)
			) {$charset};"
		);

		// Add site_id column to events table for cross-site attribution.
		$events = $wpdb->prefix . 'wb_gam_events';
		$cols   = $wpdb->get_col( "SHOW COLUMNS FROM `{$events}`", 0 );
		if ( ! in_array( 'site_id', $cols, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE `{$events}` ADD COLUMN `site_id` VARCHAR(100) NOT NULL DEFAULT '' AFTER `metadata`, ADD KEY `idx_site_id` (`site_id`)" );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wb_gam_partners" );
	}

	/**
	 * 1.1.0 → drop the cosmetics tables.
	 *
	 * Per plans/ARCHITECTURE-DRIVEN-PLAN.md, the CosmeticEngine had no
	 * user-facing surface (no admin, no REST, no block) - a Tier-violation
	 * from the engine surface contract. The class is removed in v1.1.0;
	 * this migration drops the two tables it used.
	 *
	 * Safe to re-run: DROP TABLE IF EXISTS is idempotent. Clean v1.1.0
	 * installs that never had the tables are a no-op.
	 *
	 * NOTE: PersonalRecordEngine is preserved as an Internal-only tier
	 * engine - it computes derived state (wb_gam_pr_best_week/day/month
	 * user_meta) consumed by WeeklyEmailEngine's "Personal best!" badge.
	 * Its lack of standalone surface is by-design, not a violation.
	 */
	private static function upgrade_to_1_1_0(): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wb_gam_user_cosmetics" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wb_gam_cosmetics" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	/**
	 * 1.2.0 - Backfill `image_url` on the seeded badge defs.
	 *
	 * The plugin has shipped 37 ready-made badge SVGs in `assets/badges/`
	 * since 0.4.0, but `Installer::seed_default_badges()` was inserting
	 * rows with `image_url = NULL`, so `badge-showcase` blocks rendered
	 * the 🏅 placeholder for every default badge. This migration walks
	 * the badge_defs table on existing installs and links each row to
	 * its bundled SVG via `Installer::default_badge_image_url()`,
	 * touching only rows whose `image_url` is currently NULL or empty
	 * so admin-customised artwork is preserved.
	 */
	private static function upgrade_to_1_2_0(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'wb_gam_badge_defs';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		$ids = $wpdb->get_col( "SELECT id FROM `{$table}` WHERE image_url IS NULL OR image_url = ''" );
		if ( ! is_array( $ids ) || empty( $ids ) ) {
			return;
		}

		foreach ( $ids as $id ) {
			$url = Installer::default_badge_image_url( (string) $id );
			if ( '' === $url ) {
				continue;
			}
			$wpdb->update(
				$table,
				array( 'image_url' => $url ),
				array( 'id' => $id ),
				array( '%s' ),
				array( '%s' )
			);
		}
	}
}
