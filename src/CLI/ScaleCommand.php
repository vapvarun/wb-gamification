<?php
/**
 * WP-CLI: Scale-readiness commands for WB Gamification.
 *
 * Two commands:
 *   - `wp wb-gamification scale seed`      - populate a real-shape dataset
 *                                            so benchmarks measure against
 *                                            production-scale tables.
 *   - `wp wb-gamification scale benchmark` - run hot-path queries and
 *                                            report per-query timings + a
 *                                            pass/fail against the budget.
 *
 * @package WB_Gamification
 * @since   1.0.0
 */

namespace WBGam\CLI;

use WBGam\Engine\PointsEngine;
use WBGam\Engine\LeaderboardEngine;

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
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

/**
 * Seed-and-measure scale benchmark.
 *
 * Required to claim 100k-readiness - every other tuning is theory until
 * the hot-path queries are timed against a production-shape table.
 *
 * @package WB_Gamification
 */
final class ScaleCommand {

	/**
	 * First user ID the seeder claims for synthetic members.
	 *
	 * Seed() and teardown() used to write this number out twice, separately. Two copies of the one
	 * fact that decides which rows get DELETED is not a place to save a constant.
	 *
	 * The ID alone does not identify a seeded member -- see teardown(), which also requires the
	 * `@scale.test` address, because a real site can and does have members up here.
	 *
	 * @var int
	 */
	private const SEED_UID_BASE = 1000000;

	/**
	 * Most database queries one steady-state award may cost.
	 *
	 * Measured at 10 on the dev site after the 1.6.4 hot-path pass. The ceiling is deliberately not
	 * 10: a little headroom keeps the gate from failing on an unrelated one-query change, while still
	 * catching the failure that actually happens, which is never subtle. The badge N+1 this exists to
	 * catch took a steady-state award from 11 queries to 31 on a site with twenty tiered badges.
	 *
	 * Every OTHER budget in this benchmark is a latency ceiling, and not one of them could see that:
	 * twenty COUNT(*) queries at half a millisecond each pass every latency budget ever written.
	 * Count the round trips, not just the time they took.
	 *
	 * @var int
	 */
	private const AWARD_QUERY_CEILING = 15;

	/**
	 * Per-query timing budgets (milliseconds). A query exceeding its budget fails the benchmark gate.
	 *
	 * Numbers chosen for a typical Local-by-Flywheel MySQL 8 box; tighten for production hosts with
	 * dedicated MySQL.
	 *
	 * @var array<string,float>
	 */
	private const BUDGETS_MS = array(
		// ── Award hot path (measured since 2026-05-28) ───────────────────────
		'get_total_pk'               => 5.0,
		'get_totals_by_type_pk'      => 5.0,
		'leaderboard_snapshot'       => 20.0,
		'points_history_user'        => 30.0,
		'rate_limit_today_count'     => 15.0,
		'convert_balance_lookup'     => 5.0,

		// Added with leaderboard keyset paging: a page deep in the all-time board (the totals table read
		// by keyset, O(page) at any depth) and the pager's total (an O(members) count, cached in
		// production, so this is the cold cost).
		'leaderboard_page_deep'      => 20.0,
		'leaderboard_total_cold'     => 500.0,

		// ── Added 1.6.4 (S-03). The budgets above only ever covered the paths
		// we already knew were fast. Everything below is a path the scale
		// register flagged as unmeasured - which is precisely where a large
		// site breaks. A budget here is not a guess: it is the ceiling above
		// which the surface is unusable at 100k members.
		//
		// TWO OF THESE ARE EXPECTED TO FAIL ON A SEEDED DATASET TODAY. That is
		// the point - a gate that only measures what already passes proves
		// nothing. They turn green when S-01 and the idx_badge_id ALTER land.

		// S-01: badge rarity aggregation. COUNT(DISTINCT user_id) GROUP BY over
		// wb_gam_user_badges + COUNT(*) over wp_users, uncached, on EVERY
		// request that renders a badge. Big scan, small result: a LIMIT cannot
		// help it - only caching or materialisation can.
		'badge_rarity_map'           => 50.0,

		// max_earners guard. COUNT(*) ... WHERE badge_id = %s, on the AWARD hot
		// path, and wb_gam_user_badges has NO index leading with badge_id
		// (PK(id), UNIQUE(user_id,badge_id), idx_expires_at) -- a composite
		// UNIQUE cannot serve a badge_id-only predicate. Full table scan of an
		// EVENT-scaled table. Fixed by adding idx_badge_id.
		'badge_max_earners_count'    => 20.0,

		// 1.6.4 notifications queue: the single reader every surface goes
		// through (footer, heartbeat, REST, SSE). Regression here is a toast
		// flood, which is what #10086171887 was.
		'notifications_fetch_unseen' => 10.0,

		// Member's earned-badge list -- read on every profile/hub render.
		'earned_badges_user'         => 15.0,

		// Streak read: PK lookup on a MEMBER-scaled table. Should be trivially
		// fast; budgeted so a regression to a scan is caught.
		'streak_read_user'           => 5.0,
	);

	/**
	 * Seed a real-shape dataset.
	 *
	 * ## OPTIONS
	 *
	 * [--users=<n>]
	 * : Number of synthetic users to create. Default: 10000.
	 *
	 * [--events-per-user=<n>]
	 * : Awards per user spread across the last 12 months. Default: 10.
	 *
	 * [--batch=<n>]
	 * : Insert batch size. Default: 5000.
	 *
	 * [--yes]
	 * : Skip the confirmation. For test sites only: this adds test members to the site.
	 *
	 * ## EXAMPLES
	 *
	 *   wp wb-gamification scale seed --users=10000 --events-per-user=10
	 *   wp wb-gamification scale seed --users=100000 --events-per-user=20
	 *
	 * @param array $args       Positional args (unused).
	 * @param array $assoc_args Named args.
	 */
	public function seed( array $args, array $assoc_args ): void {
		$user_count   = max( 1, (int) ( $assoc_args['users'] ?? 10000 ) );
		$per_user     = max( 1, (int) ( $assoc_args['events-per-user'] ?? 10 ) );
		$batch_size   = max( 100, (int) ( $assoc_args['batch'] ?? 5000 ) );
		$total_events = $user_count * $per_user;

		\WP_CLI::confirm( "This adds {$user_count} test members to this site. Use it on a test site only. Continue?", $assoc_args );

		\WP_CLI::line( "Seeding {$user_count} users × {$per_user} events = {$total_events} ledger rows…" );

		global $wpdb;
		$now      = current_time( 'mysql', true ); // UTC: user_registered and created_at are UTC columns.
		$started  = microtime( true );
		$inserted = 0;

		// Synthetic user IDs start high so they are unlikely to collide with real members. "Unlikely"
		// is the operative word, which is why teardown() identifies what it deletes by the
		// `@scale.test` address below and not by this number.
		$base_uid = self::SEED_UID_BASE;

		// THE MEMBERS HAVE TO ACTUALLY EXIST, and until now they did not.
		//
		// This seeded 100,000 ledger rows for 10,000 members and never created a single one of them in
		// wp_users. Every query that JOINs the users table -- the leaderboard, the analytics dashboard,
		// the rank strip -- therefore threw all of them away and measured a result set of about 150
		// rows. The benchmark then reported "100k-ready" against a board that never had 100k people on
		// it. A benchmark that measures the wrong thing is worse than no benchmark, because it is
		// believed.
		//
		// Inserted directly, in batches: wp_insert_user() fires hooks (including OUR OWN award hooks)
		// and would take minutes and pollute the very ledger we are seeding.
		$user_rows = array();
		$user_ph   = array();
		$user_args = array();

		for ( $u = 0; $u < $user_count; $u++ ) {
			$uid         = $base_uid + $u;
			$user_ph[]   = '(%d, %s, %s, %s, %s, %s)';
			$user_args[] = $uid;
			$user_args[] = 'scaleuser' . $uid;
			$user_args[] = 'scaleuser' . $uid;
			$user_args[] = 'scaleuser' . $uid . '@scale.test';
			$user_args[] = $now;
			$user_args[] = 'Scale User ' . $uid;

			if ( count( $user_ph ) >= 500 || $u === $user_count - 1 ) {
				// The placeholders are literal '(%d, %s, ...)' groups built above; every value binds through
				// $user_args. disable/enable, not ignore -- the sniff reports on the interpolated line
				// INSIDE the call, which an ignore above it does not cover.
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->query(
					$wpdb->prepare(
						"INSERT IGNORE INTO {$wpdb->users} (ID, user_login, user_nicename, user_email, user_registered, display_name) VALUES "
						. implode( ',', $user_ph ),
						$user_args
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				$user_ph   = array();
				$user_args = array();
			}
		}

		\WP_CLI::log( sprintf( 'Created %s members in wp_users (the ledger rows need someone to belong to).', number_format_i18n( $user_count ) ) );

		for ( $u = 0; $u < $user_count; $u += $batch_size ) {
			$rows         = array();
			$placeholders = array();
			$args_flat    = array();

			$slice_users = min( $batch_size, $user_count - $u );
			for ( $i = 0; $i < $slice_users; $i++ ) {
				$uid = $base_uid + $u + $i;
				for ( $e = 0; $e < $per_user; $e++ ) {
					$placeholders[] = '(%d, %s, %d, %s, %s)';
					$args_flat[]    = $uid;
					$args_flat[]    = 'scale_seed';
					$args_flat[]    = wp_rand( 1, 50 );
					$args_flat[]    = ( $e % 5 === 0 ) ? 'coins' : 'points';
					// Spread across last 12 months so period filters get hit.
					$days_back   = wp_rand( 0, 365 );
					$args_flat[] = gmdate( 'Y-m-d H:i:s', time() - ( $days_back * 86400 ) );
				}
			}

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk INSERT seed (CLI scale benchmark only).
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->prefix}wb_gam_points (user_id, action_id, points, point_type, created_at) VALUES " . implode( ',', $placeholders ),
					...$args_flat
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$inserted += count( $placeholders );

			if ( ( $u + $slice_users ) % ( $batch_size * 4 ) === 0 ) {
				$elapsed = round( microtime( true ) - $started, 1 );
				\WP_CLI::line( sprintf( '  %d / %d users (%.1fs elapsed)', $u + $slice_users, $user_count, $elapsed ) );
			}
		}

		// Backfill the materialised user-totals from the seeded ledger so
		// get_total benchmarks measure the production read path.
		\WP_CLI::line( 'Backfilling wb_gam_user_totals…' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"INSERT INTO {$wpdb->prefix}wb_gam_user_totals (user_id, point_type, total, earned)
			 SELECT user_id, point_type, COALESCE(SUM(points), 0), COALESCE(SUM(points), 0)
			   FROM {$wpdb->prefix}wb_gam_points
			  WHERE user_id >= {$base_uid}
			  GROUP BY user_id, point_type
			 ON DUPLICATE KEY UPDATE total = VALUES(total), earned = VALUES(earned)"
		);

		// ── Seed the OTHER tables the budgets measure ────────────────────────
		//
		// Until 1.6.4 the seed populated wb_gam_points (and user_totals) and nothing
		// else. So every budget touching wb_gam_user_badges, wb_gam_streaks or
		// wb_gam_notifications_queue was timed against a table holding a few hundred
		// rows and passed in well under a millisecond - a green light that measured
		// nothing. A benchmark that only seeds the tables it already knows are fast
		// is not a gate, it is a formality.
		//
		// badge rows are what make badge_rarity_map and badge_max_earners_count real:
		// both aggregate over wb_gam_user_badges, and the idx_badge_id fix is
		// meaningless to measure on 370 rows.
		$badge_ids = (array) $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}wb_gam_badge_defs LIMIT 20" );
		if ( empty( $badge_ids ) ) {
			$badge_ids = array( 'scale_seed_badge' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$wpdb->prefix . 'wb_gam_badge_defs',
				array(
					'id'          => 'scale_seed_badge',
					'name'        => 'Scale Seed Badge',
					'description' => 'Synthetic badge for the scale benchmark.',
					'created_at'  => current_time( 'mysql', true ),
				),
				array( '%s', '%s', '%s', '%s' )
			);
		}

		$badge_rows = 0;
		for ( $u = 0; $u < $user_count; $u += $batch_size ) {
			$values = array();
			$args   = array();
			$slice  = min( $batch_size, $user_count - $u );
			for ( $i = 0; $i < $slice; $i++ ) {
				$uid = $base_uid + $u + $i;
				// A few badges each, so COUNT(DISTINCT user_id) GROUP BY badge_id has
				// real cardinality on both axes.
				foreach ( array_slice( $badge_ids, 0, 3 ) as $bid ) {
					$values[] = '(%d, %s, %s)';
					array_push( $args, $uid, (string) $bid, gmdate( 'Y-m-d H:i:s' ) );
				}
			}
			if ( ! empty( $values ) ) {
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query(
					$wpdb->prepare(
						"INSERT IGNORE INTO {$wpdb->prefix}wb_gam_user_badges (user_id, badge_id, earned_at) VALUES " . implode( ',', $values ),
						...$args
					)
				);
				// phpcs:enable
				$badge_rows += count( $values );
			}
		}

		// Streaks: one row per member (MEMBER-scaled), so streak_read_user is a PK
		// lookup against a real 10k-row table rather than a 298-row one.
		for ( $u = 0; $u < $user_count; $u += $batch_size ) {
			$values = array();
			$args   = array();
			$slice  = min( $batch_size, $user_count - $u );
			for ( $i = 0; $i < $slice; $i++ ) {
				$uid      = $base_uid + $u + $i;
				$values[] = '(%d, %d, %d, %s)';
				array_push( $args, $uid, wp_rand( 1, 40 ), wp_rand( 1, 90 ), \WBGam\Engine\Clock::site_date() );
			}
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->prefix}wb_gam_streaks (user_id, current_streak, longest_streak, last_active) VALUES " . implode( ',', $values ),
					...$args
				)
			);
			// phpcs:enable
		}

		// Notifications queue: EVENT-scaled. notifications_fetch_unseen must be timed
		// against a table with real depth, since a toast flood (Basecamp #10086171887)
		// is exactly what happens when this read path degrades.
		$notif_users = min( $user_count, 2000 );
		for ( $u = 0; $u < $notif_users; $u += $batch_size ) {
			$values = array();
			$args   = array();
			$slice  = min( $batch_size, $notif_users - $u );
			for ( $i = 0; $i < $slice; $i++ ) {
				$uid = $base_uid + $u + $i;
				for ( $e = 0; $e < 5; $e++ ) {
					$values[] = '(%d, %s, %s, %s)';
					array_push( $args, $uid, 'points', '{"type":"points","message":"seed"}', gmdate( 'Y-m-d H:i:s' ) );
				}
			}
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->prefix}wb_gam_notifications_queue (user_id, event_type, payload_json, created_at) VALUES " . implode( ',', $values ),
					...$args
				)
			);
			// phpcs:enable
		}

		// Build the leaderboard snapshot over the seeded data.
		//
		// The benchmark has a `leaderboard_snapshot` budget, and on production the
		// 5-minute cron keeps that snapshot fresh - so the read path being measured
		// is the snapshot read. Without this, the seeded members are absent from the
		// snapshot, read_from_snapshot() correctly declines to serve a stale board,
		// and the benchmark silently measures the LIVE-AGGREGATE FALLBACK instead:
		// 46ms against a 20ms budget, versus 2.27ms once the snapshot exists.
		//
		// A benchmark that measures a different code path depending on when cron last
		// ran is not a gate, it is a coin toss. Seeding must leave the site in the
		// state production is actually in.
		\WBGam\Engine\LeaderboardEngine::write_snapshot();

		$elapsed = round( microtime( true ) - $started, 1 );
		\WP_CLI::success( "Seeded {$inserted} ledger rows + {$badge_rows} badge rows + {$user_count} streaks in {$elapsed}s." );
		\WP_CLI::line( 'Leaderboard snapshot built (the benchmark measures the snapshot read path).' );
		\WP_CLI::line( 'Cleanup: wp wb-gamification scale teardown' );
	}

	/**
	 * Remove all seeded synthetic data.
	 *
	 * ## EXAMPLES
	 *
	 *   wp wb-gamification scale teardown
	 *
	 * @param array $args       Positional args (unused).
	 * @param array $assoc_args Named args (unused).
	 */
	public function teardown( array $args, array $assoc_args ): void {
		global $wpdb;

		// `WHERE ID >= 1000000` is an ASSUMPTION, not a guard, and this command DELETES USERS.
		//
		// It assumes no real member ever reaches user ID 1,000,000. That holds on a laptop and is
		// simply false on a large site, an imported site, or one that has churned through a lot of
		// registrations -- and the same floor was used to delete from wp_users, wp_usermeta AND every
		// gamification table, so on such a site `scale teardown` would take real people and their real
		// points with it. A dev-only command is still a command someone runs on staging with a copy of
		// production in it.
		//
		// So: identify the members this seeder CREATED, by the two marks only it leaves -- an ID at or
		// above the base AND the synthetic `@scale.test` address it registers them with -- and scope
		// every delete to exactly those IDs. Anything else at ID >= 1,000,000 is somebody real, and it
		// is now impossible for this command to touch them.
		$seed_ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- CLI teardown.
					"SELECT ID FROM {$wpdb->users} WHERE ID >= %d AND user_email LIKE %s",
					self::SEED_UID_BASE,
					'%@scale.test'
				)
			)
		);

		// Real accounts sitting in the range the old code would have deleted. Worth saying out loud:
		// on the site where this matters, the operator should know how close the previous behaviour
		// came to being a very bad afternoon.
		$bystanders = (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- CLI teardown.
				"SELECT COUNT(*) FROM {$wpdb->users} WHERE ID >= %d AND user_email NOT LIKE %s",
				self::SEED_UID_BASE,
				'%@scale.test'
			)
		);

		if ( $bystanders > 0 ) {
			\WP_CLI::warning(
				sprintf(
					'%s real account(s) sit at user ID >= %s. They are NOT seeded data and will not be touched.',
					number_format_i18n( $bystanders ),
					number_format_i18n( self::SEED_UID_BASE )
				)
			);
		}

		if ( empty( $seed_ids ) ) {
			\WP_CLI::success( 'No seeded members found. Nothing to remove.' );
			return;
		}

		$removed = array_fill_keys(
			array( 'points', 'events', 'user_totals', 'leaderboard_cache', 'user_badges', 'streaks', 'notifications_queue' ),
			0
		);

		// Chunked: a 100k-member seed makes an IN() list MySQL will not accept whole.
		foreach ( array_chunk( $seed_ids, 1000 ) as $chunk ) {
			$ph   = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$args = $chunk;

			foreach ( array_keys( $removed ) as $table ) {
				$removed[ $table ] += (int) $wpdb->query(
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix + a fixed key; IDs bound.
						"DELETE FROM {$wpdb->prefix}wb_gam_{$table} WHERE user_id IN ({$ph})",
						$args
					)
				);
			}

			$wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IDs bound.
					"DELETE FROM {$wpdb->usermeta} WHERE user_id IN ({$ph})",
					$args
				)
			);

			$wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IDs bound.
					"DELETE FROM {$wpdb->users} WHERE ID IN ({$ph})",
					$args
				)
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed key.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}wb_gam_badge_defs WHERE id = 'scale_seed_badge'" );

		\WP_CLI::log( sprintf( 'Removed %s seeded members.', number_format_i18n( count( $seed_ids ) ) ) );
		\WP_CLI::success(
			sprintf(
				'Removed: points=%d, events=%d, user_totals=%d, leaderboard_cache=%d, user_badges=%d, streaks=%d, notifications=%d',
				$removed['points'],
				$removed['events'],
				$removed['user_totals'],
				$removed['leaderboard_cache'],
				$removed['user_badges'],
				$removed['streaks'],
				$removed['notifications_queue']
			)
		);
	}

	/**
	 * Time the hot-path queries against the current dataset.
	 *
	 * Pass criteria: every query under its budget. Fails CI if any query
	 * exceeds the budget - that's the gate for shipping to a 100k site.
	 *
	 * ## EXAMPLES
	 *
	 *   wp wb-gamification scale benchmark
	 *
	 * @param array $args       Positional args (unused).
	 * @param array $assoc_args Named args (unused).
	 */
	public function benchmark( array $args, array $assoc_args ): void {
		global $wpdb;
		\WBGam\Engine\Engine::flush_plugin_cache();

		// Pick a representative seeded user (first uid with rows).
		$uid = (int) $wpdb->get_var( "SELECT user_id FROM {$wpdb->prefix}wb_gam_points WHERE user_id >= 1000000 ORDER BY user_id ASC LIMIT 1" );
		if ( $uid <= 0 ) {
			\WP_CLI::warning( 'No seeded data - running benchmark against real users (less reliable). Run `wp wb-gamification scale seed` first.' );
			$uid = (int) $wpdb->get_var( "SELECT user_id FROM {$wpdb->prefix}wb_gam_points ORDER BY id DESC LIMIT 1" );
		}

		$ledger_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_points" );
		$user_rows   = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->prefix}wb_gam_points" );
		\WP_CLI::line( sprintf( 'Dataset: %s ledger rows across %s users. Test uid=%d.', number_format( $ledger_rows ), number_format( $user_rows ), $uid ) );
		\WP_CLI::line( str_repeat( '─', 70 ) );

		$results = array();

		// 1. Materialised get_total - the most-called read in the plugin.
		$results['get_total_pk'] = self::time_op(
			function () use ( $uid ) {
				\WBGam\Engine\Engine::flush_plugin_cache();
				return PointsEngine::get_total( $uid, 'points' );
			}
		);

		// 2. Multi-currency breakdown for the hub.
		$results['get_totals_by_type_pk'] = self::time_op(
			function () use ( $uid ) {
				\WBGam\Engine\Engine::flush_plugin_cache();
				return PointsEngine::get_totals_by_type( $uid );
			}
		);

		// 3. Leaderboard from snapshot (top 10, this week).
		$results['leaderboard_snapshot'] = self::time_op(
			function () {
				\WBGam\Engine\Engine::flush_plugin_cache();
				return LeaderboardEngine::get_leaderboard( 'week', 10, '', 0, 'points' );
			}
		);

		// 4. Points history pagination - 20 rows, latest first.
		$results['points_history_user'] = self::time_op(
			function () use ( $uid ) {
				\WBGam\Engine\Engine::flush_plugin_cache();
				return PointsEngine::get_history( $uid, 20 );
			}
		);

		// 5. Rate-limit today count - hot on every action that fires.
		$results['rate_limit_today_count'] = self::time_op(
			function () use ( $uid, $wpdb ) {
				// The site's midnight as a UTC instant, the same bound the product's rate limiter uses.
				$today = \WBGam\Engine\Clock::site_day_start( 'today' );
				return (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_points
                      WHERE user_id = %d AND action_id = %s AND created_at >= %s",
						$uid,
						'scale_seed',
						$today
					)
				);
			}
		);

		// 6. Convert pre-flight balance lookup with FOR UPDATE locking.
		$results['convert_balance_lookup'] = self::time_op(
			function () use ( $uid, $wpdb ) {
				return (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT total FROM {$wpdb->prefix}wb_gam_user_totals
                      WHERE user_id = %d AND point_type = %s",
						$uid,
						'points'
					)
				);
			}
		);

		// 7. All-time leaderboard, one page from the MIDDLE of the board by keyset. The cursor is built
		// from the member at the midpoint, so this measures the cost of "page 3,000" without walking to it.
		// OFFSET here would grow with depth; the keyset must not.
		$totals_table = $wpdb->prefix . 'wb_gam_user_totals';
		$members      = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$totals_table} WHERE point_type = 'points' AND earned > 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $members > 50 ) {
			$mid = (int) floor( $members / 2 );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$mid_row = $wpdb->get_row( $wpdb->prepare( "SELECT earned, user_id FROM {$totals_table} WHERE point_type = 'points' AND earned > 0 ORDER BY earned DESC, user_id DESC LIMIT 1 OFFSET %d", $mid ), ARRAY_A );
			if ( $mid_row ) {
				$deep_cursor = LeaderboardEngine::encode_cursor(
					LeaderboardEngine::board_key( 'all', '', 0, 'points' ),
					(int) $mid_row['earned'],
					(int) $mid_row['user_id'],
					$mid,
					$mid
				);
				// The pager total is warmed first: in production it is cached, and its cold cost is measured below.
				LeaderboardEngine::get_total( 'all', '', 0, 'points' );
				$results['leaderboard_page_deep']  = self::time_op(
					function () use ( $deep_cursor ) {
						return LeaderboardEngine::get_leaderboard_page( 'all', 25, '', 0, 'points', $deep_cursor );
					}
				);
				$results['leaderboard_total_cold'] = self::time_op(
					function () {
						\WBGam\Engine\Engine::flush_plugin_cache();
						return LeaderboardEngine::get_total( 'all', '', 0, 'points' );
					}
				);
			}
		}

		// ── Added 1.6.4 (S-03): the surfaces the register flagged as unmeasured ──

		// S-01. Mirrors BadgesController::get_rarity_map() (private). Big scan,
		// small result: the cost is the GROUP BY over an EVENT-scaled table plus
		// a COUNT(*) over wp_users, on every request that renders a badge.
		$results['badge_rarity_map'] = self::time_op(
			function () use ( $wpdb ) {
				\WBGam\Engine\Engine::flush_plugin_cache();
				$wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
				return $wpdb->get_results(
					"SELECT badge_id, COUNT(DISTINCT user_id) AS earner_count
					   FROM {$wpdb->prefix}wb_gam_user_badges
					  GROUP BY badge_id",
					ARRAY_A
				);
			}
		);

		// max_earners guard on the AWARD hot path. wb_gam_user_badges has no
		// index leading with badge_id, so this is a full table scan today.
		$results['badge_max_earners_count'] = self::time_op(
			function () use ( $wpdb ) {
				\WBGam\Engine\Engine::flush_plugin_cache();
				$badge = (string) $wpdb->get_var( "SELECT badge_id FROM {$wpdb->prefix}wb_gam_user_badges LIMIT 1" );
				return (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_user_badges WHERE badge_id = %s",
						$badge
					)
				);
			}
		);

		// 1.6.4 notifications reader - every toast surface goes through this.
		$results['notifications_fetch_unseen'] = self::time_op(
			function () use ( $uid ) {
				\WBGam\Engine\Engine::flush_plugin_cache();
				return \WBGam\Engine\NotificationBridge::fetch_unseen( $uid, 0 );
			}
		);

		$results['earned_badges_user'] = self::time_op(
			function () use ( $uid ) {
				\WBGam\Engine\Engine::flush_plugin_cache();
				return \WBGam\Engine\BadgeEngine::get_user_earned_badge_ids( $uid );
			}
		);

		$results['streak_read_user'] = self::time_op(
			function () use ( $uid, $wpdb ) {
				\WBGam\Engine\Engine::flush_plugin_cache();
				return $wpdb->get_row(
					$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wb_gam_streaks WHERE user_id = %d", $uid ),
					ARRAY_A
				);
			}
		);

		// The award WRITE path, counted in QUERIES rather than milliseconds.
		//
		// Every budget above is a latency ceiling on a single read, and none of them can see the bug
		// this gate exists for. A badge N+1 is twenty COUNT(*) queries that are each half a
		// millisecond: every latency budget stays green while one award quietly costs twenty round
		// trips. It happened -- tiered badges (Bronze/Silver/Gold on one action) each ran their own
		// identical COUNT for the same member in the same pass, and a steady-state award went from 11
		// queries to 31 on a site with twenty of them. Nothing in this benchmark noticed, because it
		// only ever measured reads.
		//
		// So: count the queries in one award. The number is the thing that regresses.
		//
		// Counted with $wpdb->num_queries, which WordPress increments on every query no matter what.
		// The first version of this gate asked for SAVEQUERIES first -- and SAVEQUERIES only controls
		// the query LOG, not the counter, and WP-CLI has no flag to define it anyway. So the gate
		// skipped itself on every run and printed a tidy yellow SKIPPED that nobody would read twice.
		// A gate that cannot fail is not a gate; this one had that defect for about four minutes.
		//
		// And the award measured must be a real one. It used to be a second wp_leave_comment inside
		// that action's 60 s cooldown: the engine refused it after a few reads, and the gate counted
		// the queries of a refusal as "one award". wp_publish_post has no cooldown or cap; the award
		// must return true and add exactly one ledger row, or the measurement fails.
		// The cost of an award does not depend on whether this site's owner rewards blog posts. A site
		// with "Publish a blog post" switched off refused the award and failed the gate with nothing
		// measured, so the action is on for this measurement only; the stored setting is untouched.
		$force_on = static fn() => '1';
		add_filter( 'pre_option_wb_gam_enabled_wp_publish_post', $force_on );
		$rows_for = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_points WHERE user_id = %d", $uid ) );
		PointsEngine::award( $uid, 'wp_publish_post', 5, 0, null, true ); // Warm caches; the first award of a request pays for everyone.
		// Measure a steady-state award: the test member's total grows on every run, so an award can
		// cross a badge threshold and pay for writing that badge too (26-43 queries instead of 9,
		// seen 2026-11-26). An award that earned a badge is not the number this gate tracks; try
		// again, at most five times.
		$badges_for = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_user_badges WHERE user_id = %d", $uid ) );
		for ( $try = 0; $try < 5; $try++ ) {
			$rows_before   = $rows_for();
			$badges_before = $badges_for();
			$before        = $wpdb->num_queries;
			$awarded       = PointsEngine::award( $uid, 'wp_publish_post', 5, 0, null, true );
			$award_queries = $wpdb->num_queries - $before;
			$award_written = $awarded && $rows_for() === $rows_before + 1;
			if ( ! $award_written || $badges_for() === $badges_before ) {
				break;
			}
		}
		remove_filter( 'pre_option_wb_gam_enabled_wp_publish_post', $force_on );

		// Render.
		$failures = 0;
		$failed   = array();
		\WP_CLI::line( str_pad( 'Query', 30 ) . str_pad( 'Time', 12 ) . str_pad( 'Budget', 12 ) . 'Status' );
		\WP_CLI::line( str_repeat( '─', 72 ) );
		foreach ( $results as $key => $ms ) {
			$budget = self::BUDGETS_MS[ $key ];
			$pass   = $ms <= $budget;
			if ( ! $pass ) {
				++$failures;
				$failed[] = $key;
			}
			\WP_CLI::line(
				sprintf(
					'%s%s%s%s',
					str_pad( $key, 30 ),
					str_pad( number_format( $ms, 2 ) . 'ms', 12 ),
					str_pad( number_format( $budget, 1 ) . 'ms', 12 ),
					$pass ? "\033[32mPASS\033[0m" : "\033[31mFAIL (over by " . number_format( $ms - $budget, 2 ) . "ms)\033[0m"
				)
			);
		}

		$award_pass = $award_written && $award_queries <= self::AWARD_QUERY_CEILING;

		if ( ! $award_pass ) {
			++$failures;
			$failed[] = 'award_query_count';
		}

		\WP_CLI::line(
			sprintf(
				'%s%s%s%s',
				str_pad( 'award_query_count', 30 ),
				str_pad( $award_queries . ' q', 12 ),
				str_pad( self::AWARD_QUERY_CEILING . ' q', 12 ),
				$award_pass ? "\033[32mPASS\033[0m" : ( $award_written
					? "\033[31mFAIL (over by " . ( $award_queries - self::AWARD_QUERY_CEILING ) . " queries)\033[0m"
					: "\033[31mFAIL (the award was refused or wrote no row; nothing was measured)\033[0m" )
			)
		);

		\WP_CLI::line( str_repeat( '─', 72 ) );

		// S-02: write the machine-readable result the release gate reads. Without
		// this the benchmark only runs when a human remembers to type it, which
		// means the 100k claim is re-verified never.
		$report = array(
			'version'      => defined( 'WB_GAM_VERSION' ) ? WB_GAM_VERSION : 'unknown',
			'generated_at' => gmdate( 'c' ),
			'dataset'      => array(
				'ledger_rows' => $ledger_rows,
				'users'       => $user_rows,
				'seeded'      => $uid >= 1000000,
			),
			'results_ms'   => $results,
			'budgets_ms'   => self::BUDGETS_MS,
			'failed'       => $failed,
			'pass'         => 0 === $failures,
		);
		$path   = WB_GAM_PATH . 'audit/.last-scale-pass.json';
		$folder = dirname( $path );
		if ( wp_is_writable( $folder ) && false !== file_put_contents( $path, wp_json_encode( $report, JSON_PRETTY_PRINT ) . "\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			\WP_CLI::line( 'Wrote audit/.last-scale-pass.json (read by the release gate).' );
		} else {
			\WP_CLI::warning( "Could not write audit/.last-scale-pass.json ({$folder} is not writable), so the release gate will not see this run." );
		}

		if ( 0 === $failures ) {
			\WP_CLI::success( sprintf( 'All queries within budget against this dataset: %s ledger rows across %s members.', number_format( $ledger_rows ), number_format( $user_rows ) ) );
		} else {
			\WP_CLI::error( "{$failures} query(s) over budget (" . implode( ', ', $failed ) . ') - investigate before shipping to a large site.' );
		}
	}

	/**
	 * Time a closure and return the MEDIAN of several runs, in milliseconds.
	 *
	 * A single-shot timing is not a measurement, it is a sample of one - and it made
	 * this gate flaky. Benchmarking right after seeding 100k rows caught MySQL still
	 * busy and reported `get_total_pk` at 9.06ms against a 5ms budget; the median of
	 * seven runs of the same query was 0.08ms. A gate that fails on a cold outlier
	 * gets ignored, and an ignored gate is worse than no gate.
	 *
	 * The median (not the mean) so one slow outlier cannot drag the result, and not
	 * the minimum so we are not quoting a best case we would never see in production.
	 * Each run still flushes the object cache inside the closure, so every sample is
	 * a cold read.
	 *
	 * @since 1.6.4 Median of RUNS samples. Was a single shot.
	 *
	 * @param callable $op Closure to time.
	 * @return float Median milliseconds.
	 */
	private static function time_op( callable $op ): float {
		$runs    = 5;
		$samples = array();

		for ( $i = 0; $i < $runs; $i++ ) {
			$started = microtime( true );
			$op();
			$samples[] = ( microtime( true ) - $started ) * 1000;
		}

		sort( $samples );

		return round( $samples[ (int) floor( $runs / 2 ) ], 3 );
	}
}
