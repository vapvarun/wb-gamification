<?php
/**
 * WB Gamification Log Pruner
 *
 * Auto-prunes wb_gam_points rows older than the configured retention period.
 * Scheduled via WP-Cron - never unbounded.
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
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound

/**
 * Auto-prunes wb_gam_points rows older than the configured retention period.
 *
 * @package WB_Gamification
 */
final class LogPruner {

	const CRON_HOOK  = 'wb_gam_prune_logs';
	const CRON_RECUR = 'daily';

	/**
	 * Register the cron schedule and hook.
	 * Called on plugins_loaded.
	 */
	public static function init(): void {
		// Wrap in a void closure: prune() returns the deleted-row count for
		// direct/CLI callers, but an action callback must not return a value.
		add_action(
			self::CRON_HOOK,
			static function (): void {
				self::prune();
			}
		);

		// Arm the recurring event on init, never at plugins_loaded: wp_schedule_event
		// resolves schedules via wp_get_schedules(), which fires the
		// cron_schedules filter - that must not run before init on WP 6.7+.
		if ( did_action( 'init' ) ) {
			self::maybe_schedule();
		} else {
			add_action( 'init', array( __CLASS__, 'maybe_schedule' ) );
		}
	}

	/**
	 * Arm the recurring event if not already scheduled. Idempotent - safe to
	 * call on every init.
	 */
	public static function maybe_schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), self::CRON_RECUR, self::CRON_HOOK );
		}
	}

	/**
	 * Schedule the cron on plugin activation.
	 */
	public static function activate(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), self::CRON_RECUR, self::CRON_HOOK );
		}
	}

	/**
	 * Clear the cron on plugin deactivation.
	 */
	public static function deactivate(): void {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
	}

	/**
	 * Per-query batch size. Larger batches finish faster but each statement
	 * holds a longer row-lock; 1000 is the sweet spot on InnoDB for both
	 * shared-host and dedicated-MySQL deployments.
	 */
	private const BATCH_SIZE = 1000;

	/**
	 * Hard runtime budget per cron tick (seconds). Stops the loop before
	 * WP-Cron's 60s default expires so the next tick can pick up where
	 * we left off rather than colliding.
	 */
	private const MAX_RUNTIME_SECONDS = 50;

	/**
	 * Delete rows older than the retention period.
	 *
	 * Batched until empty (or runtime budget reached), so a 100k-user site
	 * that adds millions of rows between cron ticks doesn't fall behind.
	 * Each statement deletes BATCH_SIZE rows; the loop continues until
	 * either no more rows match or MAX_RUNTIME_SECONDS elapses.
	 *
	 * IMPORTANT - balance semantics under retention:
	 *   The pruner deliberately does NOT decrement `wb_gam_user_totals`.
	 *   The materialised user-total represents the lifetime accumulated
	 *   balance and is the source of truth for `PointsEngine::get_total()`.
	 *   Pruning the audit ledger does not "burn" earned points, it only
	 *   removes per-row history beyond the retention horizon.
	 *
	 *   This intentionally fixes a legacy bug where SUM-based get_total
	 *   silently shrunk users' displayed balance after every prune.
	 *
	 * @return int Total rows deleted from wb_gam_points (back-compat return).
	 */
	public static function prune(): int {
		$started = microtime( true );

		// Default 0 = keep the whole ledger. The ledger is what once-only rewards, badge counts, the
		// recap and the heatmap read, so an owner opts in to pruning; they are never pruned by default.
		$points_months  = (int) get_option( 'wb_gam_log_retention_months', 0 );
		$points_deleted = self::prune_table(
			'wb_gam_points',
			$points_months,
			$started,
			'wb_gam_log_pruned',
			'',
			$points_months > 0 ? self::protected_action_ids() : array() // Only worked out when pruning is on.
		);

		// Events that carry a source_key are IMPORTED history (organic events have a NULL one). They are
		// the idempotency anchor: a re-run skips a row only while its event still exists, so pruning
		// them would let the next run insert the same history again and bump every member's total a
		// second time (totals are deliberately not decremented by the pruner). They are also what an
		// import undo finds its rows by. Imported history is therefore kept until it is undone.
		self::prune_table(
			'wb_gam_events',
			(int) get_option( 'wb_gam_events_retention_months', 12 ),
			$started,
			'wb_gam_events_pruned',
			' AND source_key IS NULL'
		);

		return $points_deleted;
	}

	/**
	 * Action ids whose ledger rows the pruner never deletes.
	 *
	 * Three kinds of feature read old rows: the once-only guards (an action that is not repeatable, or
	 * is earned once per object, asks "has this member ever been paid for it"), badge counts (an
	 * `action_count` condition counts rows) and net-of-reversal checks (the award row and its removed /
	 * restored rows must stay together or the net is wrong). Deleting any of them lets a member be paid
	 * twice or loses their badge progress. The set is bounded: one row per member per once-only action
	 * or object, and only for the actions an active badge counts.
	 *
	 * @return string[] Action ids, each with its removed and restored variants.
	 */
	public static function protected_action_ids(): array {
		$ids = array();
		foreach ( Registry::get_actions() as $id => $action ) {
			if ( false === ( $action['repeatable'] ?? true ) || isset( $action['once_per_object'] ) ) {
				$ids[] = (string) $id;
			}
		}
		$ids = array_merge( $ids, BadgeEngine::counted_action_ids() );

		/**
		 * Extra action ids whose points-ledger rows the pruner must keep (an add-on that counts rows).
		 *
		 * @since 1.7.2
		 *
		 * @param string[] $ids Action ids already protected.
		 */
		$ids = (array) apply_filters( 'wb_gam_prune_protected_actions', $ids );

		$out = array();
		foreach ( array_unique( array_filter( array_map( 'strval', $ids ) ) ) as $id ) {
			$out[] = $id;
			$out[] = $id . PointsEngine::REMOVED_SUFFIX;
			$out[] = $id . PointsEngine::RESTORED_SUFFIX;
		}
		return $out;
	}

	/**
	 * Batched DELETE loop for one table.
	 *
	 * @param string   $table_suffix `wb_gam_points` or `wb_gam_events`.
	 * @param int      $months       Retention months; 0 disables.
	 * @param float    $started      Timestamp from microtime(true) at cron start.
	 * @param string   $hook         Action hook fired with (deleted, cutoff).
	 * @param string   $extra_where Literal SQL appended to the WHERE (e.g. ` AND source_key IS NULL`); never user input.
	 * @param string[] $protect   Action ids whose rows are never deleted.
	 * @return int Total rows deleted across all batches in this tick.
	 */
	private static function prune_table( string $table_suffix, int $months, float $started, string $hook, string $extra_where = '', array $protect = array() ): int {
		if ( $months <= 0 ) {
			return 0;
		}

		global $wpdb;
		$table  = $wpdb->prefix . $table_suffix;
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-{$months} months" ) );
		$total  = 0;

		$not_in = '';
		$binds  = array( $cutoff );
		if ( $protect ) {
			$not_in = ' AND action_id NOT IN (' . implode( ',', array_fill( 0, count( $protect ), '%s' ) ) . ')';
			$binds  = array_merge( $binds, $protect );
		}
		$binds[] = self::BATCH_SIZE;

		do {
			// created_at is UTC, like the gmdate() cutoff.
			$batch  = (int) $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM `{$table}` WHERE created_at < %s{$extra_where}{$not_in} LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from $wpdb->prefix; extra_where and not_in are literals / placeholders built by this class.
					$binds
				)
			);
			$total += $batch;

			// Stop when the table is drained OR runtime budget is spent.
			if ( $batch < self::BATCH_SIZE ) {
				break;
			}
			if ( ( microtime( true ) - $started ) >= self::MAX_RUNTIME_SECONDS ) {
				break;
			}
		} while ( true );

		/**
		 * Fires after a log table is pruned (one fire per cron tick, per table).
		 *
		 * @param int    $total  Number of rows deleted in this tick.
		 * @param string $cutoff ISO datetime cutoff used.
		 */
		do_action( $hook, $total, $cutoff );

		return $total;
	}
}
