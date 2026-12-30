<?php
/**
 * Notification Bridge
 *
 * Collects gamification events that happened during this page request and
 * outputs:
 *   1. The Interactivity API–driven toast / overlay markup (once per page).
 *   2. A small inline <script> that seeds window.wbGamNotifications with any
 *      pending events stored in a transient for the current user.
 *
 * Events are written to the transient by hooking the gamification action hooks
 * (badge awarded, level changed, etc.).  They are flushed once - reading the
 * transient deletes it.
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
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

/**
 * Bridges gamification events to front-end notifications via transients and Interactivity API.
 *
 * @package WB_Gamification
 */
final class NotificationBridge {

	/**
	 * Maximum events retained per member in the queue. Oldest evict on write.
	 *
	 * Enforced by trim(), which IS the bound on the table - see its docblock.
	 * Until 1.6.4 this capped a parallel transient while the durable table (the
	 * primary read path) appended forever.
	 *
	 * @var int
	 */
	private const QUEUE_MAX_EVENTS = 50;

	/**
	 * Maximum toasts delivered to a member in one read.
	 *
	 * A toast is an ephemeral, realtime surface: it says "this just happened".
	 * Replaying a backlog through it is never the right answer - a member
	 * returning to 30,000 pending events wants the newest few, not 600 page loads
	 * of catch-up. fetch_unseen() returns at most this many NEWEST events and
	 * hands callers the head of the backlog to park their cursor on, so the
	 * remainder is dropped rather than replayed.
	 *
	 * Public because the SSE transport (WBGam\API\SSEController) drives the same
	 * reader with a request-supplied cursor: the cap is a property of the toast
	 * surface, not of one caller.
	 *
	 * @since 1.6.4
	 * @var int
	 */
	public const BURST_MAX_EVENTS = 5;

	/**
	 * Rows read per delivery, so a summary can total a whole burst. Past this the
	 * summary names no number (a member back after months).
	 *
	 * @since 1.6.6
	 * @var int
	 */
	private const SUMMARY_WINDOW = 50;

	/**
	 * Event types a celebration card shows (assets/js/toast.js MOMENT_TYPES), never
	 * a toast, so they are never folded into a summary.
	 *
	 * @var string[]
	 */
	private const MOMENT_TYPES = array( 'level_up', 'cohort_promotion', 'community_goal' ); // A streak day joins the summary toast (1.7.0).

	/**
	 * Rows deleted per statement by `prune_queue()`, and the number of such
	 * statements one cron tick may run (5,000 x 20 = 100,000 rows/run).
	 *
	 * Before 1.6.4 the prune was a single `LIMIT 5000` DELETE per day with no
	 * loop, so any site producing more than 5,000 prunable rows/day fell
	 * permanently behind and the table grew without limit. Batching in a loop
	 * lets a backlog actually drain; the per-run cap keeps one tick from
	 * locking the table (same shape as BuddyNext's LogRetentionService).
	 *
	 * @since 1.6.4
	 * @var int
	 */
	private const PRUNE_BATCH_SIZE  = 5000;
	private const PRUNE_MAX_BATCHES = 20;
	/**
	 * User-meta key prefix for per-consumer delivery cursors. Each reader
	 * tracks the largest `_id` it has already delivered to the client, so
	 * the next read returns only newer events. Replaces the previous
	 * destructive read-and-delete pattern that lost events whenever two
	 * consumers raced for the same transient.
	 *
	 * @var string
	 */
	private const CURSOR_META_PREFIX = 'wb_gam_notif_cursor_';

	/**
	 * Server-Timing metric name that tells the member's page a toast is waiting. Read by
	 * assets/js/heartbeat.js, which polls at once when a response carries it.
	 */
	public const TOAST_TIMING = 'wbgam-toast';

	/**
	 * The one delivery position every reader shares (cursor key suffix).
	 *
	 * Each reader (page seed, heartbeat, REST poll, SSE) used to keep its own
	 * position, so a toast showed once PER READER: the heartbeat painted it on one
	 * page and the page seed painted it again on the next. One position per member
	 * means whichever reader delivers it first marks it shown. Kept inside the
	 * CURSOR_META_PREFIX family so privacy export/erase and progress reset, which
	 * sweep that prefix, already cover it.
	 *
	 * @since 1.6.6
	 * @var string
	 */
	private const SHARED_CURSOR = 'member';

	/**
	 * Per-reader keys used before 1.6.6. Read once, to start the shared position
	 * where the furthest of them stood, so updating replays nothing.
	 *
	 * @var string[]
	 */
	private const LEGACY_CURSORS = array( 'footer', 'heartbeat', 'rest' );

	/**
	 * Option holding the admin-chosen toast stack position.
	 *
	 * @var string
	 */
	public const TOAST_POSITION_OPTION = 'wb_gam_toast_position';

	/**
	 * Allowed toast positions. The value maps 1:1 to a
	 * `.wb-gam-toasts--{position}` CSS modifier (see assets/css/frontend.css)
	 * and is validated again client-side in assets/js/toast.js.
	 *
	 * @var string[]
	 */
	public const TOAST_POSITIONS = array( 'bottom-center', 'bottom-right', 'bottom-left', 'top-right', 'top-center' );

	/**
	 * Default toast position. Bottom centre is BuddyNext's own toast position, so a
	 * Gamification toast and a BuddyNext toast share one place on the page, and it never
	 * overlaps a top nav / sticky header (the old top-center default collided with BuddyX's
	 * sticky header: Basecamp #9932190385). Owners who saved another position keep it.
	 *
	 * @var string
	 */
	public const TOAST_POSITION_DEFAULT = 'bottom-center';

	/**
	 * Resolve the configured toast position, validated against the allowed
	 * set. Falls back to the default for an unset or unrecognized value.
	 *
	 * @return string One of self::TOAST_POSITIONS.
	 */
	public static function get_toast_position(): string {
		$position = (string) get_option( self::TOAST_POSITION_OPTION, self::TOAST_POSITION_DEFAULT );

		if ( ! in_array( $position, self::TOAST_POSITIONS, true ) ) {
			$position = self::TOAST_POSITION_DEFAULT;
		}

		/**
		 * Filters the toast stack position before it is sent to the client.
		 *
		 * @since 1.5.2
		 *
		 * @param string $position One of 'bottom-center', 'bottom-right',
		 *                         'bottom-left', 'top-right', 'top-center'.
		 */
		$position = (string) apply_filters( 'wb_gam_toast_position', $position );

		return in_array( $position, self::TOAST_POSITIONS, true ) ? $position : self::TOAST_POSITION_DEFAULT;
	}

	// ── Boot ────────────────────────────────────────────────────────────────────

	/**
	 * Daily prune cron hook. Removes notifications older than the retention
	 * window from the durable queue table. Transients still expire via TTL
	 * and don't need an explicit prune.
	 */
	public const PRUNE_CRON = 'wb_gam_notifications_queue_prune';

	/**
	 * Retention window for the durable queue table (seconds). 24 hours is
	 * a balance between "user catches up on toasts after a day away"
	 * (covered) and "table doesn't grow indefinitely" (bounded).
	 */
	public const RETENTION_SECONDS = 86400;

	public static function init(): void {
		// Collect events from action hooks.
		add_action( 'wb_gam_points_awarded', \WBGam\Engine\RecipientLocale::user( array( __CLASS__, 'on_points_awarded' ) ), 99, 3 );
		add_action( 'wb_gam_badge_awarded', \WBGam\Engine\RecipientLocale::user( array( __CLASS__, 'on_badge_awarded' ) ), 99, 3 );
		add_action( 'wb_gam_level_changed', \WBGam\Engine\RecipientLocale::user( array( __CLASS__, 'on_level_changed' ) ), 99, 3 );
		add_action( 'wb_gam_streak_milestone', \WBGam\Engine\RecipientLocale::user( array( __CLASS__, 'on_streak_milestone' ) ), 99, 2 );
		add_action( 'wb_gam_challenge_completed', \WBGam\Engine\RecipientLocale::user( array( __CLASS__, 'on_challenge_completed' ) ), 99, 2 );
		add_action( 'wb_gam_kudos_given', \WBGam\Engine\RecipientLocale::user( array( __CLASS__, 'on_kudos_given' ), 1 ), 99, 4 );

		// ...and take it back when a moderator revokes it. This action was fired and never listened to,
		// so a revoked kudos still congratulated the receiver.
		add_action( 'wb_gam_kudos_revoked', array( __CLASS__, 'on_kudos_revoked' ), 10, 3 );

		// v2.2 - daily prune of the durable queue table.
		add_action( self::PRUNE_CRON, array( __CLASS__, 'prune_queue' ) );

		// Arm the recurring event on init, never at plugins_loaded: wp_schedule_event
		// resolves schedules via wp_get_schedules(), which fires the
		// cron_schedules filter - that must not run before init on WP 6.7+.
		if ( did_action( 'init' ) ) {
			self::maybe_schedule();
		} else {
			add_action( 'init', array( __CLASS__, 'maybe_schedule' ) );
		}
		// Skip toasts: OFF for every member, on every site, unless the owner asks for them.
		//
		// A member is never told they earned nothing. Their action succeeded -- they posted, they
		// reacted, they commented; the only thing that did not happen is an invisible points
		// increment they never asked about. "You're on cooldown" and "you've hit your daily limit"
		// read as though the action FAILED when it did not, and fire again and again precisely
		// because a capped member keeps being active. So the default is silence, and it stays silence.
		//
		// 1.6.4 briefly went further and deleted the mechanism outright, on the argument that an
		// opt-in lever is not neutral. That was over-reach, and QA was right to bounce it: the
		// `wb_gam_award_skip_toast_reasons` filter was RELEASED in 1.6.3 and documented in its public
		// changelog. Deleting it one patch later does not remove the surface from a site that opted
		// in -- it silently stops their add_filter() from doing anything, with no error and no notice.
		// A published extension point that quietly becomes a no-op is worse than one we disagree with.
		//
		// The default is what protects members (nobody sees a skip toast unless an owner turns one
		// on). The filter is what keeps our word.
		add_action( 'wb_gam_award_skipped', \WBGam\Engine\RecipientLocale::user( array( __CLASS__, 'on_award_skipped' ) ), 99, 4 );

		// Moments and results that used to fire an event and show the member nothing.
		add_action( 'wb_gam_cohort_outcome', \WBGam\Engine\RecipientLocale::user( array( __CLASS__, 'on_cohort_outcome' ) ), 99, 4 );
		add_action( 'wb_gam_community_goal_reached', \WBGam\Engine\RecipientLocale::user( array( __CLASS__, 'on_community_goal' ) ), 99, 3 );
		add_action( 'wb_gam_submission_approved', \WBGam\Engine\RecipientLocale::user( array( __CLASS__, 'on_submission_approved' ), 1 ), 99, 3 );
		add_action( 'wb_gam_submission_rejected', \WBGam\Engine\RecipientLocale::user( array( __CLASS__, 'on_submission_rejected' ), 1 ), 99, 5 );

		// Output markup + seed script once, in the footer.
		add_action( 'wp_footer', array( __CLASS__, 'render' ), 5 );
	}

	/**
	 * Arm the daily queue-prune event if not already scheduled. Idempotent -
	 * safe to call on every init.
	 */
	public static function maybe_schedule(): void {
		if ( ! wp_next_scheduled( self::PRUNE_CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PRUNE_CRON );
		}
	}

	/**
	 * Surface an award-skip to the member as a toast - if, and only if, the owner asked for it.
	 *
	 * @since 1.4.1
	 * @since 1.6.3 Defaults to silence. No skip reason reaches a member unless an owner opts it in
	 *              through `wb_gam_award_skip_toast_reasons`.
	 *
	 * @param int    $user_id   User who would have been awarded.
	 * @param string $action_id Action that was skipped.
	 * @param string $reason    Closed-set reason from PointsEngine::passes_rate_limits().
	 * @param array  $context   Optional context (daily_cap_used, cooldown_seconds, etc.).
	 * @return void
	 */
	public static function on_award_skipped( int $user_id, string $action_id, string $reason, array $context = array() ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		// The ONLY reasons a member may ever be shown. An engine-internal veto (`sandboxed`,
		// `not_eligible`, `pre_change_veto`, `excluded`) describes a decision the SITE made about the
		// member -- it is not feedback, and it is not the member's business.
		//
		// 1.6.3 promised exactly this in its docblock ("never eligible regardless of this filter")
		// and did not enforce it: an owner who filtered in `sandboxed` got past the in_array() check,
		// fell through the switch with no message, and pushed a toast with an EMPTY body. The promise
		// is now enforced where it is made.
		$eligible = array( 'cooldown', 'daily_cap', 'weekly_cap' );
		if ( ! in_array( $reason, $eligible, true ) ) {
			return;
		}

		/**
		 * Filter which award-skip reasons are surfaced to the member as a toast.
		 *
		 * Defaults to EMPTY -- no skip reason is shown to a member. Gamification is positive
		 * reinforcement: members should only ever see reward toasts (points earned, badge, level up),
		 * never a "you got nothing" message. A cooldown ("try again in a bit"), a daily cap and a
		 * weekly cap all tell the member they earned nothing for normal activity; they are not
		 * actionable, they read as errors, and they demotivate at scale.
		 *
		 * A site owner whose community genuinely wants cap feedback can opt specific reasons back in:
		 *
		 *   add_filter( 'wb_gam_award_skip_toast_reasons', fn() => array( 'daily_cap', 'weekly_cap' ) );
		 *
		 * Engine-internal vetoes are never eligible, whatever this filter returns.
		 *
		 * @since 1.6.3
		 *
		 * @param string[] $reasons   Skip reasons that get a member toast. Default [].
		 * @param int      $user_id   Member who would see the toast.
		 * @param string   $action_id Action that was skipped.
		 */
		$user_facing_reasons = (array) apply_filters(
			'wb_gam_award_skip_toast_reasons',
			array(),
			$user_id,
			$action_id
		);

		if ( ! in_array( $reason, $user_facing_reasons, true ) ) {
			return;
		}

		switch ( $reason ) {
			case 'cooldown':
				$message = __( 'A little too soon', 'wb-gamification' );
				$detail  = __( 'Try this again in a moment.', 'wb-gamification' );
				break;
			case 'daily_cap':
				$message = __( 'Daily limit reached', 'wb-gamification' );
				$detail  = __( 'Resets tomorrow.', 'wb-gamification' );
				break;
			default:
				$message = __( 'Weekly limit reached', 'wb-gamification' );
				$detail  = __( 'Resets next week.', 'wb-gamification' );
				break;
		}

		self::push(
			$user_id,
			array(
				'type'    => 'skip',
				'reason'  => $reason,
				'action'  => $action_id,
				'message' => $message,
				'detail'  => $detail,
				'context' => $context,
			)
		);
	}

	// ── Event collectors ────────────────────────────────────────────────────────

	/**
	 * Queue a points notification for the user.
	 *
	 * @param int   $user_id User who earned points.
	 * @param Event $event   Source event.
	 * @param int   $points  Points awarded.
	 */
	public static function on_points_awarded( int $user_id, Event $event, int $points ): void {
		// A refund gives a member's own points back; "+60 Points" would announce them as earned.
		if ( 'redemption_refund' === $event->action_id ) {
			return;
		}

		// Challenge and streak bonuses are queued like any award: the member's summary toast adds
		// them to the total (toast.js names the challenge or streak once, not the bonus line), so
		// the toast agrees with the ledger.

		// First-earn explainer - push a one-time welcome toast so the member
		// understands what just happened and where to see their progress.
		// Gated by user_meta so it fires exactly once per user, the first time
		// they earn any points. Hub URL is included in the detail line so they
		// know where to look.
		if ( ! get_user_meta( $user_id, 'wb_gam_seen_first_earn_toast', true ) ) {
			update_user_meta( $user_id, 'wb_gam_seen_first_earn_toast', 1 );

			$hub_url = self::progress_url( $user_id );

			// Short enough for the two lines beside the "See progress" button (a site name did not fit).
			$detail = __( 'Your first points.', 'wb-gamification' );

			self::push(
				$user_id,
				array(
					'type'      => 'welcome',
					'message'   => __( 'Welcome aboard!', 'wb-gamification' ),
					// A real link (toast.js renders it); a URL inside the sentence was not clickable.
					'url'       => $hub_url ? wp_make_link_relative( $hub_url ) : '',
					'url_label' => __( 'See progress', 'wb-gamification' ),
					'detail'    => $detail,
					'icon'      => 'icon-sparkles',
				)
			);
		}

		// Resolve the currency label for this award so the toast string is
		// in sync with the admin-configured point type instead of always
		// reading "+5 points" on an XP / Coins / custom-currency site
		// (Basecamp 9925427545). PointTypeService::resolve() falls back to
		// the primary currency for unknown slugs, so the lookup never
		// throws even when the event predates the multi-currency tables.
		$wb_gam_point_type = '';
		if ( property_exists( $event, 'point_type' ) ) {
			$wb_gam_point_type = (string) $event->point_type;
		}
		if ( '' === $wb_gam_point_type ) {
			$action_def = \WBGam\Engine\Registry::get_action( $event->action_id );
			if ( is_array( $action_def ) ) {
				$wb_gam_point_type = \WBGam\Engine\Registry::resolve_action_point_type( $action_def );
			}
		}
		$pt_service = new \WBGam\Services\PointTypeService();

		$payload = array(
			'type'      => 'points',
			'points'    => $points,
			// action_id travels to the client so toast.js only merges
			// repeats of the SAME action (e.g. "Leave a comment x2") and
			// keeps distinct actions as separate, individually-labeled
			// toasts instead of a meaningless "+N points (M actions)".
			'action'    => $event->action_id,
			// "+1 Point", "+5 Points": the site's names, singular for exactly one.
			'message'   => $pt_service->format( $points, $wb_gam_point_type, true ),
			// The site names for one and for many, for toast.js when it merges repeats into one total and counts up (a frame reading 1 says "Point").
			'unit_one'  => $pt_service->name_for( 1, $wb_gam_point_type ),
			'unit_many' => $pt_service->name_for( 2, $wb_gam_point_type ),
			// The recipient's locale (BCP 47), so toast.js groups the count-up number the way this member reads it.
			'locale'    => str_replace( '_', '-', get_locale() ),
			'detail'    => self::resolve_award_detail( $event ),
		);

		// A kudos exchange queues THREE toasts for one kudos: this points toast (for
		// both the giver and the receiver -- KudosEngine::record_kudos() fires
		// wb_gam_points_awarded twice, once per side) plus the "Someone gave you
		// kudos!" toast from on_kudos_given() below. KudosEngine stamps the kudos row
		// id onto object_id for both award events, so stamp it onto the payload too --
		// otherwise a moderator's revoke can only find and retract the kudos toast
		// (matched by its own kudos_id) and these two points toasts are stranded,
		// telling the giver/receiver they still have points that were just clawed
		// back. See on_kudos_revoked().
		if ( in_array( $event->action_id, array( 'give_kudos', 'receive_kudos' ), true ) && $event->object_id > 0 ) {
			$payload['kudos_id'] = $event->object_id;
		}

		self::push( $user_id, $payload );
	}

	/**
	 * Show a member the points toast without awarding anything: the Setup
	 * wizard's "Send me a test toast". It used to award the admin 10 real
	 * points (Basecamp 10556523122, owner 2026-12-02: a preview). Same
	 * payload shape as a real award, so it looks exactly like one; nothing is
	 * written to the ledger.
	 *
	 * @since 1.7.1
	 *
	 * @param int $user_id Who sees it.
	 * @param int $points  The amount the preview shows.
	 */
	public static function preview_points_toast( int $user_id, int $points = 10 ): void {
		$pt_service = new \WBGam\Services\PointTypeService();
		self::push(
			$user_id,
			array(
				'type'      => 'points',
				'points'    => $points,
				'action'    => 'wizard_preview',
				'message'   => $pt_service->format( $points, null, true ),
				'unit_one'  => $pt_service->name_for( 1 ),
				'unit_many' => $pt_service->name_for( 2 ),
				'locale'    => str_replace( '_', '-', get_locale() ),
				'detail'    => __( 'Preview: no points were added.', 'wb-gamification' ),
			)
		);
	}

	/**
	 * Queue a badge notification for the user.
	 *
	 * BadgeEngine fires: do_action( 'wb_gam_badge_awarded', $user_id, $def, $badge_id )
	 *
	 * @param int    $user_id  User who earned the badge.
	 * @param array  $badge    Badge definition array (name, description, image_url, …).
	 * @param string $badge_id Badge slug (matches $badge['id']).
	 */
	public static function on_badge_awarded( int $user_id, array $badge, string $badge_id = '' ): void {
		self::push(
			$user_id,
			array(
				'type'    => 'badge',
				// Titles are short fixed phrases (one line at 360px); names go in the detail line.
				'message' => __( 'New badge', 'wb-gamification' ),
				'detail'  => (string) ( $badge['name'] ?? '' ),
				'icon'    => 'icon-medal',
				// The badge's own picture fills the toast's icon disc; the name lists it in a summary.
				'name'    => $badge['name'] ?? '',
				'image'   => ! empty( $badge['image_url'] ) ? esc_url_raw( (string) $badge['image_url'] ) : '',
			)
		);
	}

	/**
	 * Queue a level-up notification for the user.
	 *
	 * LevelEngine fires: do_action( 'wb_gam_level_changed', $user_id, $new_level, $old_level )
	 *
	 * Pre-1.0.0 LevelEngine also fired a second time with int IDs; that
	 * legacy fire was removed. This listener was migrated to the array
	 * signature at the same time.
	 *
	 * @param int        $user_id   User who levelled up.
	 * @param array|null $new_level New level data (id, name, min_points, icon_url) or null.
	 * @param array|null $old_level Previous level data or null.
	 */
	public static function on_level_changed( int $user_id, ?array $new_level = null, ?array $old_level = null ): void {
		// A drop (deduction, decay, reversal) is applied silently; only a climb is announced.
		if ( is_array( $new_level ) && ! LevelEngine::is_climb( $new_level, is_array( $old_level ) ? $old_level : null ) ) {
			return;
		}
		// Resilient to listeners receiving null - fall back to a fresh read.
		if ( null === $new_level || empty( $new_level['id'] ) ) {
			global $wpdb;
			$current_id = (int) get_user_meta( $user_id, 'wb_gam_level_id', true );
			if ( $current_id <= 0 ) {
				return;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$new_level = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT name, icon_url FROM {$wpdb->prefix}wb_gam_levels WHERE id = %d",
					$current_id
				),
				ARRAY_A
			) ?: array();
		}

		$level_name = (string) ( $new_level['name'] ?? '' );
		$message    = '' !== $level_name
			/* translators: %s: new level name. */
			? sprintf( __( 'You reached a new level: %s', 'wb-gamification' ), $level_name )
			: __( 'You leveled up!', 'wb-gamification' );

		// The ring on the card shows the level's image when it has one, otherwise its place on the
		// ladder. The fallback read above selects no id, so resolve the current level for it.
		$level_id = (int) ( $new_level['id'] ?? 0 );
		if ( $level_id <= 0 ) {
			$level_id = (int) ( LevelEngine::get_level_for_user( $user_id, false )['id'] ?? 0 );
		}
		$number = 1;
		foreach ( array_values( LevelEngine::get_all_levels_for_user( $user_id ) ) as $i => $row ) {
			if ( (int) $row['id'] === $level_id ) {
				$number = $i + 1;
				break;
			}
		}

		self::push(
			$user_id,
			array(
				'type'      => 'level_up',
				'message'   => $message,
				'levelName' => $level_name,
				'icon_url'  => $new_level['icon_url'] ?? '',
				'eyebrow'   => __( 'Level up', 'wb-gamification' ),
				'title'     => '' !== $level_name ? $level_name : __( 'You leveled up!', 'wb-gamification' ),
				'sub'       => '',
				'ring'      => (string) $number,
				'cta'       => __( 'Awesome!', 'wb-gamification' ),
			)
		);
	}

	/**
	 * Queue a streak milestone notification for the user.
	 *
	 * @param int $user_id     User who hit the milestone.
	 * @param int $streak_days Number of consecutive days.
	 */
	public static function on_streak_milestone( int $user_id, int $streak_days ): void {
		/* translators: %d: streak day count. */
		$title = sprintf( _n( '%d-day streak!', '%d-day streak!', $streak_days, 'wb-gamification' ), $streak_days );

		self::push(
			$user_id,
			array(
				'type'    => 'streak_milestone',
				'message' => $title,
				'days'    => $streak_days,
				'eyebrow' => __( 'Streak milestone', 'wb-gamification' ),
				'title'   => $title,
				'sub'     => __( 'Keep showing up - you\'re on fire!', 'wb-gamification' ),
				'ring'    => (string) $streak_days,
				'cta'     => __( 'Keep it up!', 'wb-gamification' ),
			)
		);
	}

	/**
	 * Queue a Moment card when a member is promoted a league. Demotion stays silent, like a level
	 * drop: only good news is announced.
	 *
	 * @param int    $user_id  Member.
	 * @param int    $old_tier Tier before the weekly processing.
	 * @param int    $new_tier Tier after.
	 * @param string $outcome  promoted | demoted | stayed.
	 */
	public static function on_cohort_outcome( int $user_id, int $old_tier, int $new_tier, string $outcome ): void {
		if ( 'promoted' !== $outcome || $user_id <= 0 ) {
			return;
		}

		$league = CohortEngine::get_tier_name( $new_tier );

		self::push(
			$user_id,
			array(
				'type'    => 'cohort_promotion',
				/* translators: %s: league name. */
				'message' => sprintf( __( 'You moved up to %s League', 'wb-gamification' ), $league ),
				'eyebrow' => __( 'League up', 'wb-gamification' ),
				/* translators: %s: league name. */
				'title'   => sprintf( __( '%s League', 'wb-gamification' ), $league ),
				'sub'     => __( 'You moved up this week.', 'wb-gamification' ),
				'ring'    => (string) ( $new_tier + 1 ),
				'cta'     => __( 'Awesome!', 'wb-gamification' ),
			)
		);
	}

	/**
	 * Queue a Moment card for one contributor when their community reaches its goal.
	 *
	 * @param int $user_id      Contributor.
	 * @param int $challenge_id Community challenge.
	 * @param int $points       Bonus points the contributor received.
	 */
	public static function on_community_goal( int $user_id, int $challenge_id, int $points ): void {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$title = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT title FROM {$wpdb->prefix}wb_gam_community_challenges WHERE id = %d",
				$challenge_id
			)
		);

		self::push(
			$user_id,
			array(
				'type'    => 'community_goal',
				/* translators: %s: community challenge title. */
				'message' => sprintf( __( 'Goal reached: %s', 'wb-gamification' ), $title ),
				'eyebrow' => __( 'Goal reached', 'wb-gamification' ),
				'title'   => '' !== $title ? $title : __( 'Your community did it', 'wb-gamification' ),
				'sub'     => $points > 0
					/* translators: %s: formatted points, e.g. "50 Points". */
					? sprintf( __( 'You helped, and earned %s.', 'wb-gamification' ), wb_gam_format_points( $points ) )
					: __( 'Thank you for helping.', 'wb-gamification' ),
				'ring'    => '100%',
				'cta'     => __( 'Awesome!', 'wb-gamification' ),
			)
		);
	}

	/**
	 * Tell a member their achievement submission was approved. The points arrive as their own
	 * "+N Points" toast from the award, so this one only states the outcome.
	 *
	 * @param int    $id        Submission ID.
	 * @param int    $user_id   Submitter.
	 * @param string $action_id Action slug.
	 */
	public static function on_submission_approved( int $id, int $user_id, string $action_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		self::push(
			$user_id,
			array(
				'type'    => 'submission',
				'outcome' => 'approved',
				'message' => __( 'Submission approved', 'wb-gamification' ),
				'detail'  => wb_gam_get_action_label( $action_id, true ),
				'icon'    => 'icon-check',
			)
		);
	}

	/**
	 * Tell a member their submission was not approved, with the reviewer's note when there is one.
	 *
	 * @param int    $id          Submission ID.
	 * @param int    $user_id     Submitter.
	 * @param string $action_id   Action slug.
	 * @param int    $reviewer_id Reviewer.
	 * @param string $notes       Reviewer's note shown to the member.
	 */
	public static function on_submission_rejected( int $id, int $user_id, string $action_id, int $reviewer_id, string $notes ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		self::push(
			$user_id,
			array(
				'type'    => 'submission',
				'outcome' => 'rejected',
				'message' => __( 'Submission not approved', 'wb-gamification' ),
				'detail'  => '' !== trim( $notes )
					/* translators: 1: a label (an action, or a short date), 2: its detail (a moderator's reason, or an amount with the site's name for points). */
					? sprintf( __( '%1$s: %2$s', 'wb-gamification' ), wb_gam_get_action_label( $action_id, true ), wp_strip_all_tags( $notes ) )
					: wb_gam_get_action_label( $action_id, true ),
				'icon'    => 'icon-info',
			)
		);
	}

	/**
	 * Queue a challenge-completed notification for the user.
	 *
	 * @param int   $user_id   User who completed the challenge.
	 * @param array $challenge Challenge data array.
	 */
	public static function on_challenge_completed( int $user_id, array $challenge ): void {
		self::push(
			$user_id,
			array(
				'type'    => 'challenge',
				'message' => __( 'Challenge complete', 'wb-gamification' ),
				'detail'  => (string) ( $challenge['title'] ?? '' ),
				'icon'    => 'icon-target',
				'name'    => $challenge['title'] ?? '',
			)
		);
	}

	/**
	 * Queue a kudos notification for the receiver.
	 *
	 * @param int    $giver_id    User who gave kudos.
	 * @param int    $receiver_id User who received kudos.
	 * @param string $message     Kudos message text.
	 * @param int    $kudos_id    Kudos record ID.
	 */
	public static function on_kudos_given( int $giver_id, int $receiver_id, string $message, int $kudos_id ): void {
		// Notify the receiver, by the giver's name: the kudos feed and the profile already show
		// who gave it, and "Someone gave you kudos!" left the member guessing.
		$giver = get_userdata( $giver_id );
		$from  = '';
		if ( $giver ) {
			$from = '' !== $message
				/* translators: 1: display name of the member who gave the kudos, 2: their message. */
				? sprintf( __( 'From %1$s: %2$s', 'wb-gamification' ), $giver->display_name, $message )
				/* translators: %s: display name of the member who gave the kudos. */
				: sprintf( __( 'From %s', 'wb-gamification' ), $giver->display_name );
		}
		self::push(
			$receiver_id,
			array(
				'type'     => 'kudos',
				// The kudos this toast is FOR. It was not recorded, which meant a moderator revoking
				// abusive kudos had no way to find the toast it had already queued -- so the receiver
				// was still congratulated for kudos that had been taken away as abuse.
				'kudos_id' => $kudos_id,
				'message'  => __( 'Kudos received', 'wb-gamification' ),
				'detail'   => '' !== $from ? $from : ( $message ?: null ),
				'icon'     => 'icon-heart-handshake',
				'name'     => $giver ? $giver->display_name : '',
			)
		);
	}

	/**
	 * A moderator revoked a kudos. Take back the toast as well as the points.
	 *
	 * `wb_gam_kudos_revoked` fired and NOTHING listened to it. So a moderator could revoke a kudos as
	 * abuse -- reversing both members' points, correctly -- and the receiver would still be told
	 * "Someone gave you kudos!" on their next page load, for a kudos that no longer exists.
	 *
	 * Half a reversal is arguably worse than none: the points quietly vanish while the congratulation
	 * still arrives, and the member has no way to connect the two.
	 *
	 * `send()` (via `record_kudos()`) queues THREE rows for one kudos: the receiver's
	 * points toast, the giver's points toast, and this method's own "Someone gave you
	 * kudos!" toast -- all three now carry `kudos_id` in their payload (the points
	 * toasts get it from on_points_awarded() above; this toast already had it). A
	 * revoke must retract all three, for both users, or the points quietly reverse
	 * while the toasts that announced them keep lying.
	 *
	 * @since 1.6.4
	 *
	 * @param int $kudos_id    Revoked kudos.
	 * @param int $giver_id    Giver.
	 * @param int $receiver_id Receiver.
	 * @return void
	 */
	public static function on_kudos_revoked( int $kudos_id, int $giver_id, int $receiver_id ): void {
		global $wpdb;

		if ( $kudos_id <= 0 || $receiver_id <= 0 || ! self::queue_ready() ) {
			return;
		}

		// Both users can have a queued row for this kudos_id (receiver: points + kudos
		// toast; giver: points toast only) -- giver_id is filtered out below if unset
		// so this still degrades gracefully to receiver-only deletion.
		$user_ids = array_values( array_unique( array_filter( array( $receiver_id, $giver_id ) ) ) );
		if ( empty( $user_ids ) ) {
			return;
		}
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );

		// Match the kudos by its COLUMN, exactly.
		//
		// This was `payload_json LIKE '%"kudos_id":<id>%'`, and that pattern has no right-hand
		// boundary: revoking kudos #7 matched "kudos_id":77 and "kudos_id":7001 as well, and deleted
		// those members' pending toasts along with the one being retracted. The blast radius was the
		// giver and receiver of the revoked kudos -- precisely the two people most likely to be holding
		// other queued kudos toasts -- and DELETE does not give them back. Invisible below kudos id 10,
		// which is why it survived the happy-path test.
		//
		// An exact integer comparison on an indexed column cannot prefix-match anything.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}wb_gam_notifications_queue
				  WHERE user_id IN ({$placeholders})
				    AND kudos_id = %d",
				array_merge( $user_ids, array( $kudos_id ) )
			)
		);
	}

	// ── Output ──────────────────────────────────────────────────────────────────

	/**
	 * Render the Interactivity API markup and seed script in the footer.
	 * Only outputs for logged-in users who have pending events, and not on a
	 * screen the host holds toasts on (wb_gam_hold_toasts).
	 */
	public static function render(): void {
		$user_id = get_current_user_id();
		if ( ! $user_id || ! Launch::can_see() ) {
			return;
		}

		/**
		 * Hold toasts on this screen.
		 *
		 * A host returns true on screens where a celebration would get in the way:
		 * sign-up, email verification, onboarding, checkout. Nothing is read, so
		 * no consumer's cursor moves and the queue is untouched; the held toasts
		 * (the welcome points included) show on the next screen that does not
		 * hold them. The live channels are held too, because their scripts are
		 * only enqueued below.
		 *
		 * @since 1.6.6
		 *
		 * @param bool $hold    Whether to hold toasts here. Default false.
		 * @param int  $user_id Current member.
		 */
		if ( self::toasts_held() ) {
			return;
		}

		$events = self::read_pending( $user_id );

		wp_enqueue_style( 'wb-gamification' );
		// Mount the IA store BEFORE the markup renders so the
		// data-wp-bind attributes resolve on first paint and the
		// streak / level-up overlays start hidden, not stuck-visible.
		wp_enqueue_script_module( 'wb-gamification-notifications' );

		// Interactivity script modules cannot use wp_set_script_translations, so
		// deliver the store's translatable fallback strings through injected
		// state. The store reads state.i18n.* only when a live event arrives
		// without a server-resolved label.
		wp_interactivity_state(
			'wb-gamification',
			array(
				'i18n' => array(
					'levelUp' => __( 'Level up!', 'wb-gamification' ),
				),
			)
		);

		// Enqueue the toast STACK renderer here, not only in enqueue_assets(): a host
		// that isolates foreign assets on its own front-end routes (e.g. BuddyNext's
		// AssetIsolation, which dequeues non-core/non-theme handles at
		// wp_enqueue_scripts priority 9999) strips toast.js there, leaving the seeded
		// earn with nothing to render it. render() runs on wp_footer - AFTER any such
		// late dequeue - so re-enqueueing the registered handles here makes the on-earn
		// toast appear wherever the notification surface does, on every host/theme.
		// (No-ops when the handles were never registered, e.g. logged-out.)
		if ( wp_script_is( 'wb-gamification-toast', 'registered' ) ) {
			wp_enqueue_script( 'wb-gamification-realtime' );
			wp_enqueue_script( 'wb-gamification-toast' );
			wp_enqueue_script( 'wb-gam-celebrate' );
			if ( wp_script_is( 'wb-gamification-sse', 'registered' ) ) {
				wp_enqueue_script( 'wb-gamification-sse' ); // Same late isolation strips the SSE reader.
			}
		}

		// Always output the markup shell (JS needs the DOM nodes).
		// Seed script only if there are events.
		?>
		<div
			id="wb-gam-notifications"
			data-wp-interactive="wb-gamification"
			data-wp-init="callbacks.init"
		>
			<!--
				Toast STACK is owned by assets/js/toast.js (single container,
				lives in document.body). This element only carries the
				Moment card, which is the IA store's surface.
			-->

			<!--
				One data-driven Moment card for every full-screen celebration (level up, streak,
				cohort promotion, community goal). The copy arrives fully translated in the
				event payload, so this template holds no per-type strings.

				An ANNOUNCEMENT, not a dialog. role="status" with a polite live region: a
				celebration is something that HAPPENED, so it waits its turn, is never focused, and
				does not claim the page is inert. (An earlier version claimed role="alertdialog"
				aria-modal="true" and trapped nothing.) Vestibular safety is in popups.css.
			-->
			<div
				class="wb-gam-moment"
				data-wp-bind--hidden="!state.moment.active"
				data-wp-on--click="actions.dismissMoment"
				hidden
				role="status"
				aria-live="polite"
				data-wp-bind--aria-label="state.moment.eyebrow"
			>
				<div class="wb-gam-confetti" aria-hidden="true"></div>
				<div class="wb-gam-moment__card">
					<div class="wb-gam-moment__ring">
						<img alt="" data-wp-bind--src="state.moment.iconUrl" data-wp-bind--hidden="!state.moment.iconUrl" />
						<span class="wb-gam-moment__numeral" data-wp-text="state.moment.ring" data-wp-bind--hidden="state.moment.iconUrl"></span>
					</div>
					<p class="wb-gam-moment__eyebrow" data-wp-text="state.moment.eyebrow"></p>
					<p class="wb-gam-moment__title" data-wp-text="state.moment.title"></p>
					<p class="wb-gam-moment__sub" data-wp-text="state.moment.sub"></p>
					<button
						type="button"
						class="wb-gam-btn wb-gam-btn--primary"
						data-wp-on--click="actions.dismissMoment"
						data-wp-text="state.moment.cta"
					></button>
				</div>
			</div>
		</div>

		<?php if ( ! empty( $events ) ) : ?>
			<?php wp_print_inline_script_tag( 'window.wbGamNotifications = ' . wp_json_encode( $events ) . ';', array( 'id' => 'wb-gam-notifications-data' ) ); ?>
		<?php endif; ?>
		<?php
	}

	// ── Queue: one store, one writer, one reader ─────────────────────────────────
	//
	// The durable `wb_gam_notifications_queue` table is the ONLY store. Until
	// 1.6.4 every push also wrote a parallel transient, and the two disagreed on
	// everything that mattered: the transient was capped at 50 by array_slice
	// while the table appended forever; the transient's ids restarted at 1 on
	// every cache flush while the table's auto-increment never resets. The read
	// path had already moved to the table, so the transient was written on every
	// award and read essentially never - and a block in push() existed purely to
	// walk the cursor metas and drag new transient ids past a stale high-water
	// mark, a hack whose only reason to exist was the transient's resetting ids.
	//
	// One store deletes all of it: the second bound, the second id scheme, the
	// reconciliation hack, and two cache round-trips per award.

	/**
	 * Is the durable queue available? Created by DbUpgrader's feature migration,
	 * which runs at `plugins_loaded` (BootOrder::SCHEMA) - i.e. before any award
	 * can fire on a normal request.
	 *
	 * The only window where this is false is a boot so early the migration has
	 * not run. Events pushed there are dropped, deliberately: a toast is an
	 * ephemeral "this just happened" surface, and one that missed its moment has
	 * no value later. That is the same reasoning behind the read burst-cap.
	 *
	 * @since 1.6.4
	 */
	private static function queue_ready(): bool {
		return (bool) get_option( 'wb_gam_feature_notifications_queue_v1' );
	}

	/**
	 * Queue one notification event for a member.
	 *
	 * The table's AUTO_INCREMENT is the event id - nothing here computes one.
	 * Readers stamp the authoritative row id onto the payload as `_id` (the key
	 * the client dedupes on), so an id assigned at write time would only be
	 * overwritten at read time. `_ts` is kept for toast.js's legacy fallback key.
	 *
	 * @param int   $user_id User to notify.
	 * @param array $event   Notification event data.
	 */
	private static function push( int $user_id, array $event ): void {
		if ( $user_id <= 0 || ! self::queue_ready() ) {
			return;
		}

		/**
		 * Filter toast notification data before it is queued.
		 *
		 * Modify the message, icon, or type. Return an empty array to suppress
		 * this notification entirely.
		 *
		 * @since 1.0.0
		 * @param array $event   Notification data (type, message, detail, icon).
		 * @param int   $user_id User who will see the toast.
		 */
		$event = (array) apply_filters( 'wb_gam_toast_data', $event, $user_id );
		if ( empty( $event ) ) {
			return;
		}

		$event['_ts'] = time();

		global $wpdb;

		// kudos_id is a REAL COLUMN, not a substring of the payload. Retraction used to find a revoked
		// kudos's toasts with `payload_json LIKE '%"kudos_id":7%'`, and that pattern is unterminated:
		// it matches "kudos_id":77 and "kudos_id":7001 just as happily. Revoking kudos #7 deleted the
		// member's queued toasts for #77 and #7001 too, and a DELETE does not give them back. It only
		// bites once a site passes kudos id 10, which is why the happy-path test never saw it.
		//
		// Terminating the pattern with a comma would work TODAY, because _ts is appended after the
		// wb_gam_toast_data filter runs and so lands last in the JSON. But that is an invariant held by
		// somebody else's code: let a site filter set _ts itself and it keeps its original position,
		// kudos_id becomes the final key, the comma never appears, and the retraction silently stops
		// retracting. A delete key does not belong in a LIKE against JSON. It belongs in a column.
		$kudos_id = isset( $event['kudos_id'] ) ? (int) $event['kudos_id'] : null;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'wb_gam_notifications_queue',
			array(
				'user_id'      => $user_id,
				'event_type'   => (string) ( $event['type'] ?? 'unknown' ),
				'payload_json' => (string) wp_json_encode( $event ),
				'kudos_id'     => $kudos_id,
				'created_at'   => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%s', '%s', '%d', '%s' )
		);

		self::trim( $user_id );

		// The member's own action just queued this toast (a BuddyNext post or comment, any plugin's
		// form): mark this response so their page fetches it now instead of on its next slow poll.
		// Server-Timing is readable by the page for any same-origin request (assets/js/heartbeat.js).
		if ( get_current_user_id() === $user_id && ! headers_sent() ) {
			header( 'Server-Timing: ' . self::TOAST_TIMING, false );
		}
	}

	/**
	 * Evict a member's queue rows beyond QUEUE_MAX_EVENTS, oldest first.
	 *
	 * THE bound on the table. Not a safety net over the prune cron - the bound
	 * itself. A queue that is capped on write cannot grow without limit on any
	 * install, including the ones that need it most: `DISABLE_WP_CRON` hosts with
	 * no real crontab, where the daily prune silently never runs. Before 1.6.4
	 * only the transient was bounded and the table appended forever, so a load
	 * test left one member holding 30,197 rows (Basecamp #10086171887).
	 *
	 * Dropping oldest-first costs nothing: a read renders at most the newest
	 * BURST_MAX_EVENTS, so rows evicted here were never going to be shown.
	 *
	 * The subquery is wrapped in a derived table because MySQL will not read from
	 * the table it is deleting from. It resolves against `idx_user_id (user_id,
	 * id)` - a ~51-row index scan that matches nothing on the common path where
	 * the member is under cap.
	 *
	 * @since 1.6.4
	 *
	 * @param int $user_id Member whose queue to trim.
	 */
	private static function trim( int $user_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}wb_gam_notifications_queue
				  WHERE user_id = %d
				    AND id < (
				        SELECT keep_from FROM (
				            SELECT id AS keep_from
				              FROM {$wpdb->prefix}wb_gam_notifications_queue
				             WHERE user_id = %d
				          ORDER BY id DESC
				             LIMIT 1 OFFSET %d
				        ) AS cutoff
				    )",
				$user_id,
				$user_id,
				self::QUEUE_MAX_EVENTS - 1
			)
		);
	}

	/**
	 * Daily cron: delete rows past the retention window.
	 *
	 * Retention, NOT the bound - trim() is the bound. That distinction matters:
	 * before 1.6.4 this cron WAS the table's only limit, it ran a single un-looped
	 * `LIMIT 5000` DELETE per day, and so any site producing more than 5,000
	 * prunable rows/day fell permanently behind and grew without limit. Worse, on
	 * `DISABLE_WP_CRON` installs with no real crontab it never ran at all.
	 *
	 * Now it batches in a loop with a per-run cap, so a backlog actually drains -
	 * and because the table is bounded on write, a site where this never fires is
	 * still safe. Whatever the per-run cap leaves behind, the next tick collects.
	 *
	 * @since 1.6.4 Batched loop with a per-run cap. Was a single un-looped DELETE.
	 *
	 * @as-fire-once Daily cron tick. Bounded delete loop; cannot recurse.
	 */
	public static function prune_queue(): void {
		if ( ! self::queue_ready() ) {
			return;
		}

		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_SECONDS );

		for ( $batch = 0; $batch < self::PRUNE_MAX_BATCHES; $batch++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// @clock-ok: the queue's created_at is written with gmdate() in push() -- UTC -- and this
			// retention cutoff is gmdate() too.
			$deleted = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->prefix}wb_gam_notifications_queue WHERE created_at < %s LIMIT %d",
					$cutoff,
					self::PRUNE_BATCH_SIZE
				)
			);

			// A short batch (or an error) means the backlog is drained - stop.
			if ( ! is_int( $deleted ) || $deleted < self::PRUNE_BATCH_SIZE ) {
				break;
			}
		}
	}

	/**
	 * THE queue reader. Every surface goes through this - the footer seed, the
	 * heartbeat tick, the REST poll (all via read_pending, cursor in user_meta)
	 * and the SSE stream (WBGam\API\SSEController, cursor from the request).
	 *
	 * Returns the NEWEST unseen events, capped at $limit, ordered oldest-first
	 * for display. The last element's id is therefore the head of the entire
	 * backlog, not merely of the slice returned - so a caller that advances its
	 * cursor to it skips everything older instead of queueing it for next time.
	 * That single property is what makes a backlog impossible to replay, and it
	 * needs no special case for small queues: the newest-5-of-3 is all 3, and the
	 * cursor lands exactly where it would have anyway.
	 *
	 * A toast is an ephemeral, realtime surface. A member returning to 30,000
	 * pending events wants the newest few, not 600 page loads of catch-up.
	 *
	 * Rows whose payload will not decode are still returned (with an empty
	 * payload) so their id can advance the caller's cursor - otherwise one corrupt
	 * row would wedge the queue forever. Callers skip empty payloads for display.
	 *
	 * @since 1.6.4
	 *
	 * @param int $user_id  Member id.
	 * @param int $after_id Highest id already delivered to this caller.
	 * @param int $limit    Max events to return. Defaults to the toast burst cap.
	 * @return array<int, array{id: int, event_type: string, payload: array}> Oldest-first.
	 */
	public static function fetch_unseen( int $user_id, int $after_id, int $limit = self::BURST_MAX_EVENTS ): array {
		if ( $user_id <= 0 || ! self::queue_ready() ) {
			return array();
		}

		$limit = max( 1, $limit );

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, event_type, payload_json
				   FROM {$wpdb->prefix}wb_gam_notifications_queue
				  WHERE user_id = %d AND id > %d
				  ORDER BY id DESC
				  LIMIT %d",
				$user_id,
				$after_id,
				$limit
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return array();
		}

		$events = array();
		foreach ( array_reverse( $rows ) as $row ) {
			$payload = json_decode( (string) $row['payload_json'], true );

			$events[] = array(
				'id'         => (int) $row['id'],
				'event_type' => (string) $row['event_type'],
				'payload'    => is_array( $payload ) ? $payload : array(),
			);
		}

		return $events;
	}

	/**
	 * Read the member's undelivered events WITHOUT moving the delivery position.
	 *
	 * Reading is not delivering. A page can be torn down (BuddyNext reloads after a post, a
	 * member navigates) between the read and the toast being painted, and a cursor that
	 * moved on read would lose the award for good. So this only reads: the position moves
	 * when the page that DISPLAYED the toasts acknowledges them ({@see self::acknowledge()},
	 * POST members/me/toasts/ack; toast.js acks only the contiguous run of rows it has painted).
	 * Until then every read returns the same rows, so the next page delivers what a vanished
	 * page never showed. Two tabs open at once both show the
	 * same rows once each; the position still only moves forward.
	 *
	 * Each payload carries `_id` (its queue row, the key toast.js dedupes on) and `_ack`
	 * (the last row id of the window read: acknowledging it also drops a backlog older
	 * than the window, which is never shown).
	 *
	 * @param int    $user_id  Member id.
	 * @param string $consumer Unused; every reader shares one position.
	 * @return array[] Unseen event payloads, oldest-first, each stamped with `_id` and `_ack`.
	 */
	public static function read_pending( int $user_id, string $consumer = '' ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- kept so existing callers stay valid; every reader now shares one position.
		if ( $user_id <= 0 ) {
			return array();
		}

		$rows = self::fetch_unseen( $user_id, self::cursor( $user_id ), self::SUMMARY_WINDOW );
		if ( empty( $rows ) ) {
			return array();
		}

		$head   = (int) $rows[ array_key_last( $rows ) ]['id'];
		$events = array();
		foreach ( $rows as $row ) {
			if ( empty( $row['payload'] ) ) {
				continue; // Undecodable row: nothing to display.
			}
			// The table id is authoritative - it is the key toast.js dedupes on.
			$payload        = $row['payload'];
			$payload['_id'] = $row['id'];
			$events[]       = $payload;
		}

		if ( empty( $events ) ) {
			// Only undecodable rows: nothing will be shown, so nothing can be lost. Move past
			// them here, or they would be re-read on every page.
			self::advance_cursor( $user_id, $head );
			return array();
		}

		$out = self::summarize( $user_id, $events, count( $rows ) >= self::SUMMARY_WINDOW );
		foreach ( $out as $i => $event ) {
			$out[ $i ]['_ack'] = $head;
		}
		return \WBGam\API\PlainText::decode( $out );
	}

	/**
	 * A page has DISPLAYED the toasts up to $id: move the position.
	 *
	 * Forward only, and only to a row of this member's own queue: queue ids are global, so an
	 * id that is merely below the caller's newest row can belong to someone else, and moving the
	 * position to it would skip the caller's unseen rows. One primary-key lookup with the user id
	 * answers both "exists" and "is mine"; an id past the newest row, a trimmed row and another
	 * member's row all fail it.
	 *
	 * @since 1.7.0
	 *
	 * @param int $user_id Member id.
	 * @param int $id      A queue row id of this member the page has displayed (`_id` / `_ack`).
	 * @return bool True when $id is this member's row (the position is at or past it).
	 */
	public static function acknowledge( int $user_id, int $id ): bool {
		if ( $user_id <= 0 || $id <= 0 || ! self::queue_ready() ) {
			return false;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$owned = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}wb_gam_notifications_queue WHERE id = %d AND user_id = %d",
				$id,
				$user_id
			)
		);
		if ( $owned !== $id ) {
			return false;
		}

		self::advance_cursor( $user_id, $id );
		return true;
	}

	/**
	 * Fold a burst of waiting toasts into one summary toast.
	 *
	 * Every toast passes through (the page folds them into one summary toast); only a
	 * backlog longer than the read window becomes one "since your last visit" toast with
	 * no partial total. Celebration cards pass through either way.
	 *
	 * @since 1.6.6
	 *
	 * @param int   $user_id   Member.
	 * @param array $events    Payloads, oldest first, each with `_id`.
	 * @param bool  $truncated True when more were waiting than were read.
	 * @return array Payloads to deliver.
	 */
	private static function summarize( int $user_id, array $events, bool $truncated ): array {
		$events  = self::latest_moments( $events );
		$moments = array();
		$toasts  = array();
		foreach ( $events as $event ) {
			if ( in_array( (string) ( $event['type'] ?? '' ), self::MOMENT_TYPES, true ) ) {
				$moments[] = $event;
			} else {
				$toasts[] = $event;
			}
		}

		// Since 1.7.0 the page folds every award that lands together into ONE summary toast
		// (assets/js/toast.js), so the events pass through whole: folding here as well made a
		// second summary, and keeping only the newest few dropped points the page should count.
		// Only a backlog longer than the read window becomes one toast here, with no partial
		// total (a member back after months).
		if ( ! $truncated ) {
			return $events;
		}

		$last_id = 0;
		foreach ( $toasts as $toast ) {
			$last_id = max( $last_id, (int) ( $toast['_id'] ?? 0 ) );
		}
		$message = __( 'Since your last visit', 'wb-gamification' );

		$url     = self::progress_url( $user_id );
		$summary = array(
			'type'      => 'summary',
			'message'   => $message,
			'detail'    => __( 'You earned points and rewards.', 'wb-gamification' ),
			'url'       => '' !== $url ? wp_make_link_relative( $url ) : '',
			'url_label' => __( 'See progress', 'wb-gamification' ),
			'icon'      => 'icon-sparkles',
			'_id'       => $last_id,
		);

		return array_merge( $moments, array( $summary ) );
	}

	/**
	 * Keep only the moment that still matters where a newer one supersedes the older.
	 *
	 * A member who climbed Member then Contributor while away was shown "Level up / Member" and
	 * then "Level up / Contributor", six seconds each; four levels meant 24 seconds of stale
	 * cards. Only climbs are queued, so the newest level_up is the highest level reached; the
	 * streak card worth showing is the longest streak. Other moment types (league promotion,
	 * community goal) and every toast pass through unchanged. Applied in read_pending(), the one
	 * reader behind the page load, the heartbeat and the REST poll, so all three agree.
	 *
	 * @since 1.6.8
	 *
	 * @param array $events Payloads, oldest first.
	 * @return array Payloads, oldest first, older superseded moments removed.
	 */
	public static function latest_moments( array $events ): array {
		$keep = array(); // Moment type => index of the event that stays.
		foreach ( $events as $i => $event ) {
			$type = (string) ( $event['type'] ?? '' );
			if ( 'level_up' === $type ) {
				$keep[ $type ] = $i;
			} elseif ( 'streak_milestone' === $type ) {
				$best = $keep[ $type ] ?? null;
				if ( null === $best || (int) ( $event['days'] ?? 0 ) >= (int) ( $events[ $best ]['days'] ?? 0 ) ) {
					$keep[ $type ] = $i;
				}
			}
		}

		$out = array();
		foreach ( $events as $i => $event ) {
			$type = (string) ( $event['type'] ?? '' );
			if ( isset( $keep[ $type ] ) && $keep[ $type ] !== $i ) {
				continue;
			}
			$out[] = $event;
		}
		return $out;
	}

	/**
	 * The strings toast.js builds a title from, in the reader's language.
	 *
	 * The summary title ("+6.000 Punkte and a new badge") is joined in the browser from the point name the
	 * server already sent in the recipient's language and these phrases. They are built here, in the
	 * logged-in member's locale (a front-end request otherwise runs in the site language), so no word of the
	 * sentence is in another language than the number and the point name before it. Phrases with a count are
	 * a list indexed by the count (0 unused), each made with _n(), so languages with more than two plural
	 * forms are right; toast.js uses the last entry for larger counts.
	 *
	 * @since 1.7.0
	 *
	 * @param int $user_id Reader; 0 for the current member.
	 * @return array<string, string|array<int, string>>
	 */
	public static function toast_i18n( int $user_id = 0 ): array {
		return RecipientLocale::run_as_user(
			$user_id > 0 ? $user_id : get_current_user_id(),
			static function (): array {
				// ponytail: 21 forms per phrase; a 22nd award in one burst reuses the 21st form. Raise if that reads wrong.
				$counted = static function ( callable $phrase ): array {
					$list = array( '' );
					for ( $n = 1; $n <= 21; $n++ ) {
						$list[] = $phrase( $n );
					}
					return $list;
				};
				return array(
					'region'        => __( 'Notifications', 'wb-gamification' ),
					'dismiss'       => __( 'Dismiss', 'wb-gamification' ),
					'points'        => __( 'points', 'wb-gamification' ),
					'welcome'       => __( 'Welcome aboard!', 'wb-gamification' ),
					'andBadges'     => $counted(
						// Exactly one reads "a new badge"; every other count goes through _n with the
						// number, so languages whose singular form also covers 21, 31... stay correct.
						static fn( int $n ): string => 1 === $n
							? __( 'and a new badge', 'wb-gamification' )
							: sprintf(
								/* translators: %d: number of badges earned together with the points. */
								_n( 'and %d new badge', 'and %d new badges', $n, 'wb-gamification' ),
								$n
							)
					),
					'andChallenges' => $counted(
						static fn( int $n ): string => 1 === $n
							? __( 'and a challenge done', 'wb-gamification' )
							: sprintf(
								/* translators: %d: number of challenges finished together with the points. */
								_n( 'and %d challenge done', 'and %d challenges done', $n, 'wb-gamification' ),
								$n
							)
					),
					'andKudos'      => __( 'and kudos', 'wb-gamification' ),
					'andRewards'    => $counted(
						static fn( int $n ): string => sprintf(
							/* translators: %d: number of rewards (2 or more) earned together with the points. */
							_n( 'and %d reward', 'and %d rewards', $n, 'wb-gamification' ),
							$n
						)
					),
					'rewards'       => $counted(
						static fn( int $n ): string => sprintf(
							/* translators: %d: number of rewards earned together, with no points among them. */
							_n( '%d new reward', '%d new rewards', $n, 'wb-gamification' ),
							$n
						)
					),
					/* translators: %s: name of the member who gave kudos. */
					'kudosFrom'     => __( 'Kudos from %s', 'wb-gamification' ),
				);
			}
		);
	}

	/**
	 * Where this member sees their progress: the host community's profile when one
	 * owns profiles (BuddyNext hooks this filter), else the plugin's own hub page.
	 *
	 * @param int $user_id Member.
	 * @return string URL, or '' when the site has neither.
	 */
	private static function progress_url( int $user_id ): string {
		/** This filter is documented in src/Engine/ProfilePage.php */
		$url = (string) apply_filters( 'wb_gam_profile_redirect_url', '', $user_id, get_userdata( $user_id ) );
		if ( '' === $url ) {
			$page_id = (int) get_option( 'wb_gam_hub_page_id', 0 );
			$url     = $page_id ? (string) get_permalink( $page_id ) : '';
		}
		return $url;
	}

	/**
	 * The member's delivery position: the highest queue id any reader has delivered.
	 *
	 * @since 1.6.6
	 *
	 * @param int $user_id Member id.
	 * @return int
	 */
	public static function cursor( int $user_id ): int {
		$stored = get_user_meta( $user_id, self::CURSOR_META_PREFIX . self::SHARED_CURSOR, true );
		if ( '' !== $stored ) {
			return (int) $stored;
		}
		$start = 0;
		foreach ( self::LEGACY_CURSORS as $legacy ) {
			$start = max( $start, (int) get_user_meta( $user_id, self::CURSOR_META_PREFIX . $legacy, true ) );
		}
		return $start;
	}

	/**
	 * Move the member's delivery position forward (never back).
	 *
	 * Two readers can finish in either order (a heartbeat and a page load); the
	 * one that saw less must not pull the position back and replay.
	 * ponytail: read-then-write, not atomic; two readers racing can both deliver
	 * the same burst once, which the page dedupes by _id. Fine for a toast.
	 *
	 * @since 1.6.6
	 *
	 * @param int $user_id Member id.
	 * @param int $id      Highest queue id just delivered.
	 * @return void
	 */
	public static function advance_cursor( int $user_id, int $id ): void {
		if ( $id > self::cursor( $user_id ) ) {
			update_user_meta( $user_id, self::CURSOR_META_PREFIX . self::SHARED_CURSOR, $id );
		}
	}

	/**
	 * Whether this page holds the member's toasts (wb_gam_hold_toasts).
	 *
	 * Decided on the page request, because the heartbeat and REST requests that
	 * would otherwise deliver them cannot tell which screen the member is on. A
	 * held page loads none of the toast readers, so the queue stays put and the
	 * toasts show once on the first page that does not hold them.
	 *
	 * @since 1.6.6
	 *
	 * @return bool
	 */
	public static function toasts_held(): bool {
		$user_id = get_current_user_id();

		/**
		 * Hold gamification toasts on this page (sign-up, onboarding, checkout...).
		 *
		 * Held toasts are not dropped: they show once on the next page that does
		 * not hold them. Read on the page request (asset enqueue and footer).
		 *
		 * @since 1.6.6
		 *
		 * @param bool $hold    Default false.
		 * @param int  $user_id Member.
		 */
		return $user_id > 0 && (bool) apply_filters( 'wb_gam_hold_toasts', false, $user_id );
	}

	// ── Helpers ──────────────────────────────────────────────────────────────────

	/**
	 * Resolve the toast's "what you did" line for a points award.
	 *
	 * A points toast must ALWAYS say what the points were for - never a
	 * bare number or count. Resolution order:
	 *   1. An explicit human reason in the event metadata. Admin/manual
	 *      awards carry the reason the admin typed (PointsController sets
	 *      `metadata['reason']`), so the member sees e.g. "Community hero
	 *      this month" instead of a generic label.
	 *   2. The action's human label (self::action_label), which itself
	 *      never returns empty.
	 *
	 * @param Event $event The award event.
	 * @return string Non-empty, human-readable reason for the award.
	 */
	private static function resolve_award_detail( Event $event ): string {
		$reason = isset( $event->metadata['reason'] ) ? trim( (string) $event->metadata['reason'] ) : '';
		if ( '' !== $reason ) {
			return $reason;
		}

		return self::action_label( $event->action_id );
	}

	/**
	 * Human-readable label for an action_id - the toast's "what you did" line.
	 *
	 * Resolution order:
	 *   1. The registered action's own manifest label (e.g. "Publish a blog
	 *      post", "Leave a comment"). This is the canonical source - every
	 *      manifest trigger declares a `label`, so this covers WordPress core,
	 *      BuddyPress, WooCommerce, and every contrib integration without a
	 *      per-id map to maintain.
	 *   2. Everything else Registry::label_for() knows: engine-emitted ids (kudos, manual
	 *      awards) and ids an integration names through `wb_gam_action_label` - the same
	 *      label the points history shows, so a toast and its history row always agree.
	 *   3. A generic "Points awarded" - NEVER empty, so the toast always
	 *      states a reason rather than showing a contextless "+N points"
	 *      or a bare "xN" count.
	 *
	 * Before 1.5.2 this returned a hardcoded map keyed on ids like
	 * `post_publish` / `comment_publish` that never matched the real
	 * manifest ids (`wp_publish_post` / `wp_leave_comment`), so the detail
	 * line was null on every real award and toasts showed a bare "+N points"
	 * with no context.
	 *
	 * @param string $action_id The action ID to look up.
	 * @return string Translated, human-readable, non-empty label.
	 */
	private static function action_label( string $action_id ): string {
		// The one resolver every surface uses; a toast must never be empty, so fall back to a
		// generic line that still says points were awarded.
		$label = \WBGam\Engine\Registry::label_for( $action_id, true );
		return '' !== $label ? $label : __( 'Points awarded', 'wb-gamification' );
	}
}
