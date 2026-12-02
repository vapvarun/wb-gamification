<?php
/**
 * WB Gamification - Weekly Leaderboard Nudge
 *
 * Every Monday morning, sends each active member a private nudge showing
 * their rank for the week and how many points separate them from the next
 * position. The message is intentionally private and positive - never
 * public shaming. Users in opt-out are skipped.
 *
 * Delivery (the run is skipped when none of these can reach anyone):
 *   1. BuddyPress notification (if BP active)
 *   2. wp_mail email (if wb_gam_nudge_email = 1, default 0)
 *   3. `wb_gam_weekly_nudge_sent` for custom integrations (Slack, push, SMS).
 *
 * Architecture:
 *   - Weekly cron schedules one AS job per active user to avoid request timeout.
 *   - Each AS job calls self::send_nudge($user_id) - isolated, retryable.
 *   - Only users who earned at least 1 point in the current week are processed.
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
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

/**
 * Sends weekly leaderboard rank nudges to active members via BuddyPress notification and optional email.
 *
 * @package WB_Gamification
 */
final class LeaderboardNudge {

	const CRON_HOOK      = 'wb_gam_weekly_nudge';
	const AS_SINGLE_HOOK = 'wb_gam_nudge_single_user';
	const AS_PAGE_HOOK   = 'wb_gam_nudge_page';
	const CRON_RECUR     = 'weekly';

	/**
	 * Members queued per page of the weekly run.
	 */
	private const PAGE_SIZE = 500;

	// ── Lifecycle ───────────────────────────────────────────────────────────────

	/**
	 * Register cron and Action Scheduler callbacks, and schedule the weekly cron if needed.
	 */
	public static function init(): void {
		add_action( self::CRON_HOOK, array( __CLASS__, 'dispatch_batch' ) );
		add_action( self::AS_SINGLE_HOOK, array( __CLASS__, 'send_nudge' ) );
		add_action( self::AS_PAGE_HOOK, array( __CLASS__, 'dispatch_page' ), 10, 2 );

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
	 * Arm the weekly nudge cron if not already scheduled. Idempotent - safe
	 * to call on every init.
	 */
	public static function maybe_schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			// Schedule for next Monday at 08:00 UTC.
			$next_monday = strtotime( 'next monday 08:00 UTC' );
			wp_schedule_event( $next_monday, self::CRON_RECUR, self::CRON_HOOK );
		}
	}

	/**
	 * Schedule the weekly nudge cron on plugin activation.
	 */
	public static function activate(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( strtotime( 'next monday 08:00 UTC' ), self::CRON_RECUR, self::CRON_HOOK );
		}
	}

	/**
	 * Clear the weekly nudge cron on plugin deactivation.
	 */
	public static function deactivate(): void {
		$ts = wp_next_scheduled( self::CRON_HOOK );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::CRON_HOOK );
		}
	}

	// ── Batch dispatch ──────────────────────────────────────────────────────────

	/**
	 * Transient key that prevents dispatch_batch from running more than once
	 * per hour. Defence-in-depth so a misbehaving listener can't trigger a
	 * runaway re-enqueue cascade even if some future change re-introduces
	 * a hook collision. See PERF-001 (audit/PERF-DIAG-2026-05-27.yaml).
	 */
	private const DISPATCH_LOCK_KEY = 'wb_gam_nudge_dispatch_lock';
	private const DISPATCH_LOCK_TTL = HOUR_IN_SECONDS;

	/**
	 * Queue one AS job per active user (users with points this week).
	 * Called by cron hook - runs quickly; actual nudges processed async.
	 */
	public static function dispatch_batch(): void {
		global $wpdb;

		// Nothing would receive the nudge, so do not read the week's points or queue thousands of jobs.
		if ( ! self::has_delivery_channel() ) {
			return;
		}

		// Single-fire-per-hour gate. Two callers in the same hour are
		// almost certainly a bug - the weekly nudge cron should fire once
		// per week; anything more is a sign of hook collision or duplicate
		// scheduling. A short transient is cheaper than re-running the
		// (possibly large) SELECT below and enqueueing redundant AS jobs.
		// Two different jobs here, and the old code did neither properly.
		//
		// 1. ATOMICITY  -- two crons firing at the same instant must not both dispatch.
		// 2. A WINDOW   -- an overdue cron re-firing an hour later must not dispatch again.
		//
		// It used get_transient() then set_transient(), which is check-then-act: both racers see
		// nothing and both proceed, so it did not provide (1) at all. The transient DID provide
		// (2), so it cannot simply be swapped for a lock -- Lock::run() releases as soon as the
		// callback returns, and the window would vanish with it.
		//
		// So: the database lock makes the check-and-set atomic, and the transient still carries
		// the TTL window inside it.
		$started = Lock::run(
			self::DISPATCH_LOCK_KEY,
			static function () {
				if ( get_transient( self::DISPATCH_LOCK_KEY ) ) {
					return false;
				}
				set_transient( self::DISPATCH_LOCK_KEY, 1, self::DISPATCH_LOCK_TTL );
				return true;
			},
			false
		);

		if ( ! $started ) {
			return;
		}

		// The site's Monday, as a UTC instant for the UTC created_at column. Fixed here and carried
		// through the pages, so a run that crosses Monday midnight does not change who it covers.
		self::dispatch_page( 0, Clock::site_cutoff( 'monday this week' ) );
	}

	/**
	 * Queue ONE page of the weekly run, then schedule the next.
	 *
	 * Same keyset walk as WeeklyEmailEngine::dispatch_page(). This used to be one query with
	 * LIMIT 5000 and no ORDER BY, so past 5,000 active members the rest silently got nothing, and
	 * which ones was up to MySQL.
	 *
	 * @since 1.6.8
	 *
	 * @param int    $cursor     Highest user_id already queued. 0 starts the run.
	 * @param string $week_start UTC start of the week this run covers.
	 * @return void
	 */
	public static function dispatch_page( int $cursor, string $week_start ): void {
		global $wpdb;

		// Users who earned at least 1 point this week, not off the boards or off email.
		$user_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.user_id
				   FROM {$wpdb->prefix}wb_gam_points p
				  WHERE p.created_at >= %s
				    AND p.user_id > %d
				    AND p.user_id NOT IN (
				        SELECT user_id FROM {$wpdb->prefix}wb_gam_member_prefs
				         WHERE leaderboard_opt_out = 1 OR notification_mode = 'none'
				    )
				  ORDER BY p.user_id ASC
				  LIMIT %d",
				$week_start,
				$cursor,
				self::PAGE_SIZE
			)
		);

		if ( empty( $user_ids ) ) {
			return;
		}

		foreach ( $user_ids as $user_id ) {
			$uid = (int) $user_id;

			if ( ! function_exists( 'as_enqueue_async_action' ) ) {
				// Fallback: run inline (fine for small sites without AS).
				self::send_nudge( $uid );
				continue;
			}

			// Skip if a nudge is already pending for this user. Without this
			// guard, repeated cron runs (or the cron firing while a previous
			// batch is still queued) compound into a runaway pending queue -
			// observed at 48k+ jobs/day on long-lived sites.
			if (
				function_exists( 'as_has_scheduled_action' )
				&& as_has_scheduled_action( self::AS_SINGLE_HOOK, array( $uid ), 'wb-gamification-nudge' )
			) {
				continue;
			}

			as_enqueue_async_action(
				self::AS_SINGLE_HOOK,
				array( $uid ),
				'wb-gamification-nudge'
			);
		}

		// A short page means the keyset is exhausted: the run is done.
		if ( count( $user_ids ) < self::PAGE_SIZE ) {
			return;
		}

		$last = (int) end( $user_ids );

		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			self::dispatch_page( $last, $week_start );
			return;
		}

		as_schedule_single_action(
			time() + 60,
			self::AS_PAGE_HOOK,
			array(
				'cursor'     => $last,
				'week_start' => $week_start,
			),
			'wb-gamification-nudge'
		);

		// Keep the dispatch window open for as long as the chain is running.
		set_transient( self::DISPATCH_LOCK_KEY, 1, self::DISPATCH_LOCK_TTL );
	}

	/**
	 * Whether a nudge would reach anyone: a BuddyPress notification, the email option, or a
	 * listener on `wb_gam_weekly_nudge_sent` (Slack, push, SMS). Without one the weekly run is a
	 * fan-out of rank queries that ends in nothing.
	 *
	 * @since 1.6.5
	 *
	 * @return bool
	 */
	public static function has_delivery_channel(): bool {
		return function_exists( 'bp_notifications_add_notification' )
			|| (bool) get_option( 'wb_gam_nudge_email', 0 )
			|| has_action( 'wb_gam_weekly_nudge_sent' );
	}

	// ── Single-user nudge ───────────────────────────────────────────────────────

	/**
	 * Send a weekly rank nudge to one user.
	 * Action Scheduler callback - isolated so one failure doesn't block others.
	 *
	 * @param int $user_id User to nudge.
	 */
	public static function send_nudge( int $user_id ): void {
		// Re-entrancy guard. The cron hook (CRON_HOOK = wb_gam_weekly_nudge)
		// and the post-send extension hook used to share a name, so every
		// completed nudge re-ran the batch dispatcher and spawned a fresh
		// cascade of Action Scheduler jobs. The collision is gone (the
		// extension hook is now wb_gam_weekly_nudge_sent, line below), but
		// keeping this static guard means any future engineer who wires
		// another listener that touches this method can't reintroduce the
		// recursion class of bug. See audit/PERF-DIAG-2026-05-27.yaml
		// PERF-001 for the original incident.
		static $in_progress = array();
		if ( isset( $in_progress[ $user_id ] ) ) {
			return;
		}
		$in_progress[ $user_id ] = true;

		try {
			// The email is the member's: build it in their language, not the cron's or an admin's.
			RecipientLocale::run_as_user( $user_id, static fn() => self::do_send_nudge( $user_id ) );
		} finally {
			unset( $in_progress[ $user_id ] );
		}
	}

	/**
	 * Perform the actual nudge work. Wrapped by send_nudge() so the
	 * re-entrancy guard always cleans up its slot via the try/finally,
	 * even on uncaught exceptions thrown by listener code.
	 *
	 * @param int $user_id User to nudge.
	 */
	private static function do_send_nudge( int $user_id ): void {
		// Re-check at send time: the member may have opted out after the job was queued.
		$prefs = MemberPrefs::get( $user_id );
		if ( $prefs['leaderboard_opt_out'] || 'none' === $prefs['notification_mode'] ) {
			return;
		}

		$rank_data = LeaderboardEngine::get_user_rank( $user_id, 'week' );

		$rank           = $rank_data['rank'];
		$points         = $rank_data['points'];
		$points_to_next = $rank_data['points_to_next'];

		// Skip users with no weekly points (already filtered in dispatch, but guard here too).
		if ( $points <= 0 ) {
			return;
		}

		// The setting promises a nudge when a member is CLOSE to overtaking a rival, once a week
		// (Basecamp 10566179924). The leader has nobody to overtake; a member far behind is not
		// close. Close = the gap to the next rank is at most a quarter of what they earned this
		// week (at least 10 points), so it scales with how active the board is.
		if ( null === $points_to_next || $points_to_next <= 0 ) {
			return;
		}
		/**
		 * Filter the largest gap to the next rank that still counts as "close to overtaking".
		 *
		 * @since 1.7.1
		 * @param int $gap     Default max( 10, 25% of the member's points this week ).
		 * @param int $user_id Member.
		 * @param int $points  Member's points this week.
		 */
		$close = (int) apply_filters( 'wb_gam_nudge_close_gap', max( 10, (int) ceil( $points * 0.25 ) ), $user_id, $points );
		if ( $points_to_next > $close ) {
			return;
		}

		// Once a week per member, whatever re-runs the dispatch: the run lock only covers an hour.
		$week = Clock::site_week();
		if ( get_user_meta( $user_id, 'wb_gam_nudge_week', true ) === $week ) {
			return;
		}

		/**
		 * Fires before a weekly leaderboard nudge is sent.
		 * Return false to skip sending for this user.
		 *
		 * @param bool  $should_send Whether to send. Default true.
		 * @param int   $user_id     User being nudged.
		 * @param array $rank_data   { rank, points, points_to_next }
		 */
		if ( ! (bool) apply_filters( 'wb_gam_should_send_weekly_nudge', true, $user_id, $rank_data ) ) {
			return;
		}

		$message = self::build_message( $user_id, $rank, $points, $points_to_next );

		/**
		 * Filter the leaderboard-nudge message body before send.
		 *
		 * Use to localise / re-tone / append custom CTAs without
		 * subclassing the engine. Receives the rendered string plus
		 * full context.
		 *
		 * @param string   $message        Default message body.
		 * @param int      $user_id        User being nudged.
		 * @param int      $rank           Current weekly rank.
		 * @param int      $points         Points earned this week.
		 * @param int|null $points_to_next Points needed for next rank (null = #1).
		 */
		$message = (string) apply_filters(
			'wb_gam_nudge_message',
			$message,
			$user_id,
			$rank,
			$points,
			$points_to_next
		);

		update_user_meta( $user_id, 'wb_gam_nudge_week', $week );

		// BuddyPress notification.
		if ( function_exists( 'bp_notifications_add_notification' ) ) {
			bp_notifications_add_notification(
				array(
					'user_id'           => $user_id,
					'item_id'           => $rank,
					'secondary_item_id' => (int) $points_to_next,
					'component_name'    => 'wb_gamification',
					'component_action'  => 'weekly_rank_nudge',
					'date_notified'     => bp_core_current_time(),
					'is_new'            => 1,
				)
			);
		}

		// Optional email.
		if ( (bool) get_option( 'wb_gam_nudge_email', 0 ) ) {
			self::send_email( $user_id, $message );
		}

		/**
		 * Fires after a weekly nudge is sent.
		 *
		 * Custom integrations (Slack, push, SMS) hook in here.
		 *
		 * Renamed from `wb_gam_weekly_nudge` in 1.4.1 - the old name
		 * collided with self::CRON_HOOK, which caused every completed
		 * nudge to re-enter dispatch_batch and enqueue a fresh round of
		 * Action Scheduler jobs (see audit/PERF-DIAG-2026-05-27.yaml
		 * PERF-001). Listeners on the old name must move to this hook;
		 * the old name is no longer fired.
		 *
		 * @since 1.4.1 Renamed from wb_gam_weekly_nudge to avoid cron-hook collision.
		 *
		 * @param int    $user_id        User who was nudged.
		 * @param int    $rank           User's current weekly rank.
		 * @param int    $points         Points earned this week.
		 * @param int|null $points_to_next Points to overtake the next rank. Null = #1.
		 * @param string $message        Human-readable nudge message.
		 */
		do_action( 'wb_gam_weekly_nudge_sent', $user_id, $rank, $points, $points_to_next, $message );
	}

	// ── Helpers ─────────────────────────────────────────────────────────────────

	/**
	 * Build the nudge message string for a user.
	 *
	 * @param int      $user_id        User being nudged (reserved for future personalisation).
	 * @param int      $rank           User's current weekly rank.
	 * @param int      $points         Points earned this week.
	 * @param int|null $points_to_next Points needed to overtake the next rank, or null if already #1.
	 * @return string Human-readable nudge message.
	 */
	private static function build_message( int $user_id, int $rank, int $points, ?int $points_to_next ): string {
		if ( 1 === $rank ) {
			return sprintf(
				/* translators: %s: points earned this week, e.g. "40 Points". */
				__( "You're #1 on the leaderboard this week with %s. Keep it up!", 'wb-gamification' ),
				wb_gam_format_points( $points )
			);
		}

		if ( null !== $points_to_next ) {
			return sprintf(
				/* translators: 1: rank, 2: points this week, e.g. "40 Points", 3: points needed for the next rank. */
				__( "You're #%1\$d this week with %2\$s. Just %3\$s more to move up!", 'wb-gamification' ),
				$rank,
				wb_gam_format_points( $points ),
				wb_gam_format_points( $points_to_next )
			);
		}

		return sprintf(
			/* translators: 1: rank, 2: points this week, e.g. "40 Points". */
			__( "You're #%1\$d this week with %2\$s.", 'wb-gamification' ),
			$rank,
			wb_gam_format_points( $points )
		);
	}

	/**
	 * Send an email nudge to a user (only when explicitly opted in by admin).
	 *
	 * @param int    $user_id User to email.
	 * @param string $message Nudge message body.
	 */
	private static function send_email( int $user_id, string $message ): void {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$site_name = (string) get_bloginfo( 'name' );
		$subject   = sprintf(
			/* translators: %s: site name */
			__( 'Your weekly community ranking at %s', 'wb-gamification' ),
			$site_name
		);

		// Render the themed template - themes can drop a custom file at
		// {theme}/wb-gamification/emails/leaderboard-nudge.php to override.
		$rank_data = LeaderboardEngine::get_user_rank( $user_id, 'week' );
		$body      = Email::render(
			'leaderboard-nudge',
			array(
				'user'      => $user,
				'name'      => esc_html( (string) $user->display_name ),
				'site_name' => $site_name,
				'site_url'  => home_url( '/' ),
				'hub_url'   => MemberUrl::hub_url( 'leaderboard' ),
				'message'   => $message,
				'rank'      => isset( $rank_data['rank'] ) ? (int) $rank_data['rank'] : null,
				'points'    => isset( $rank_data['points'] ) ? (int) $rank_data['points'] : 0,
			)
		);
		// Fallback to plain text if the template wasn't found (e.g. devs
		// deleted the file or filtered the path to '').
		if ( '' === $body ) {
			$body = $message;
		}

		$headers = array( 'Content-Type: text/html; charset=UTF-8', 'From: ' . Email::from_header() );
		$sent    = wp_mail( $user->user_email, $subject, $body, $headers );
		if ( ! $sent ) {
			Log::error(
				'LeaderboardNudge: wp_mail returned false.',
				array(
					'user_id'   => $user_id,
					'recipient' => $user->user_email,
				)
			);
		}
	}
}
