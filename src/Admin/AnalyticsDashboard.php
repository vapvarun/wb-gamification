<?php
/**
 * Admin Analytics Dashboard
 *
 * Adds a "Gamification → Analytics" admin page showing:
 *   - Points awarded over time (7d / 30d / 90d)
 *   - Top actions by volume
 *   - Active member count vs total
 *   - Badge earn rate
 *   - Challenge completion rate
 *   - Streak health (% of members with streak > 0)
 *
 * All queries are read-only aggregations with object-cache backing.
 * Dashboard renders server-side HTML - no JS build required.
 *
 * @package WB_Gamification
 * @since   0.1.0
 */

namespace WBGam\Admin;

use WBGam\Engine\Clock;
use WBGam\Engine\StreakEngine;

defined( 'ABSPATH' ) || exit;
// Silencing convention-driven false positives so Plugin Check signal stays clean:
// - WordPress.DB.DirectDatabaseQuery.DirectQuery + .NoCaching + .SchemaChange:
// this file performs custom-table work. .phpcs.xml already excludes these
// for the local WPCS gate; this annotation extends the same intent to
// Plugin Check's internal phpcs invocation.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery

/**
 * Renders the Gamification Analytics admin dashboard page.
 *
 * @package WB_Gamification
 */
final class AnalyticsDashboard {

	private const CACHE_GROUP = 'wb_gamification';
	private const CACHE_TTL   = 600; // 10 minutes

	/** Windows (days) the dashboard and Overview ask for; each has its own cache entry. */
	private const PERIODS = array( 7, 30, 90 );

	// ── Boot ────────────────────────────────────────────────────────────────────

	/**
	 * Register admin_menu and admin_enqueue_scripts hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Drop the cached stats so the next read sees the points that just moved.
	 *
	 * A delete, never a rebuild; the next dashboard view recomputes once.
	 *
	 * @return void
	 */
	public static function flush_stats(): void {
		foreach ( self::PERIODS as $period ) {
			wp_cache_delete( "wb_gam_analytics_{$period}", self::CACHE_GROUP );
			delete_transient( "wb_gam_analytics_{$period}" );
		}
	}

	/**
	 * Flush after a ledger change made by someone who reads these numbers.
	 *
	 * Hooked to `wb_gam_leaderboard_cache_invalidated`, which every award, debit, revoke, import undo
	 * and progress reset fires. A member's own award is the hot path (thousands a minute on a busy
	 * site) and must not pay for six cache deletes, so only a change made by a user who can open the
	 * Overview flushes: a hand award, a deduction, a revoke, a reset. Everything else shows within the
	 * cache window. The capability check reads the already-loaded user, so it costs no query.
	 *
	 * @return void
	 */
	public static function flush_for_admin(): void {
		if ( current_user_can( 'wb_gam_view_analytics' ) ) {
			self::flush_stats();
		}
	}

	/**
	 * Register the Analytics submenu page under WB Gamification.
	 *
	 * @return void
	 */
	public static function register_menu(): void {
		add_submenu_page(
			'wb-gamification',
			__( 'Analytics', 'wb-gamification' ),
			__( 'Analytics', 'wb-gamification' ),
			'wb_gam_view_analytics',
			'wb-gamification-analytics',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Enqueue analytics CSS on the analytics admin page only.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public static function enqueue( string $hook ): void {
		if ( false === strpos( $hook, 'wb-gamification-analytics' ) ) {
			return;
		}
		wp_enqueue_style(
			'wb-gam-page-analytics',
			plugins_url( 'assets/css/admin/pages/analytics.css', WB_GAM_FILE ),
			array( 'wb-gam-admin-utilities' ),
			WB_GAM_VERSION
		);
		wp_enqueue_style(
			'wb-gam-admin-analytics',
			WB_GAM_URL . 'assets/css/admin-analytics.css',
			array( 'wb-gam-page-analytics' ),
			WB_GAM_VERSION
		);

		// REST-form driver + Tools settings, for the Retry buttons on the
		// dead-lettered side-effects panel.
		wp_enqueue_script(
			'wb-gam-admin-rest-utils',
			plugins_url( 'assets/js/admin-rest-utils.js', WB_GAM_FILE ),
			array( 'wb-gam-dialog', 'wb-gam-toast-core' ),
			WB_GAM_VERSION,
			true
		);
		wp_enqueue_script(
			'wb-gam-admin-rest-form',
			plugins_url( 'assets/js/admin-rest-form.js', WB_GAM_FILE ),
			array( 'wb-gam-admin-rest-utils' ),
			WB_GAM_VERSION,
			true
		);
		wp_localize_script(
			'wb-gam-admin-rest-form',
			'wbGamToolsSettings',
			array(
				'restUrl' => esc_url_raw( rest_url( 'wb-gamification/v1' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'saved'  => __( 'Done.', 'wb-gamification' ),
					'failed' => __( 'Action failed.', 'wb-gamification' ),
				),
			)
		);
	}

	// ── Page render ─────────────────────────────────────────────────────────────

	/**
	 * Render the analytics dashboard page HTML.
	 *
	 * @return void
	 */
	public static function render_page(): void {
		// Handler-level cap guard. The admin menu already gates visibility on
		// wb_gam_view_analytics, but any direct-URL access path (quick links
		// from another plugin, bookmarks shared across sites) bypasses the
		// menu cap. Mirror the pattern from BadgeAdminPage / ChallengeManagerPage
		// so the cap actually enforces on every render entry.
		if ( ! current_user_can( 'wb_gam_view_analytics' ) ) {
			wp_die(
				esc_html__( 'You are not allowed to view analytics.', 'wb-gamification' ),
				esc_html__( 'Forbidden', 'wb-gamification' ),
				array( 'response' => 403 )
			);
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- GET param validated against allowlist, read-only analytics display.
		$period = isset( $_GET['period'] ) && in_array( $_GET['period'], array( '7', '30', '90' ), true )
			? (int) $_GET['period']
			: 30;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$stats = self::get_stats( $period );
		?>
		<div class="wrap wbgam-wrap wb-gam-analytics">
			<hr class="wp-header-end" />
			<header class="wbgam-page-header">
				<div class="wbgam-page-header__main">
					<h1 class="wbgam-page-header__title"><?php esc_html_e( 'Analytics', 'wb-gamification' ); ?></h1>
					<p class="wbgam-page-header__desc"><?php esc_html_e( 'Engagement at a glance - points awarded, badges earned, streaks, kudos and challenge completion across your community.', 'wb-gamification' ); ?></p>
				</div>
			</header>

			<!-- Period selector -->
			<div class="wb-gam-analytics__period-bar wbgam-stack-block">
				<?php
				foreach ( array(
					7  => __( '7 days', 'wb-gamification' ),
					30 => __( '30 days', 'wb-gamification' ),
					90 => __( '90 days', 'wb-gamification' ),
				) as $d => $label ) :
					?>
					<a
						href="<?php echo esc_url( add_query_arg( 'period', $d ) ); ?>"
						class="button<?php echo $d === $period ? ' button-primary' : ''; ?>"
					><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</div>

			<!-- KPI cards -->
			<div class="wb-gam-analytics__kpi-grid">
				<?php
				self::kpi_card(
					__( 'Points Awarded', 'wb-gamification' ),
					number_format_i18n( $stats['points_total'] ),
					sprintf(
						/* translators: %d = number of days */
						__( 'Last %d days', 'wb-gamification' ),
						$period
					),
					'icon-star'
				);
				self::kpi_card(
					__( 'Active Members', 'wb-gamification' ),
					number_format_i18n( $stats['active_members'] ),
					sprintf(
						/* translators: %d = total member count */
						__( '%d total members', 'wb-gamification' ),
						$stats['total_members']
					),
					'icon-users'
				);
				self::kpi_card(
					__( 'Badges Earned', 'wb-gamification' ),
					number_format_i18n( $stats['badges_earned'] ),
					sprintf(
						/* translators: %s: percentage of active members. */
						__( '%s%% of active members', 'wb-gamification' ),
						$stats['badge_earner_pct']
					),
					'icon-medal'
				);
				self::kpi_card(
					__( 'Challenges Completed', 'wb-gamification' ),
					number_format_i18n( $stats['challenges_completed'] ),
					sprintf(
						/* translators: %s: completion rate percentage. */
						__( '%s%% completion rate', 'wb-gamification' ),
						$stats['challenge_completion_pct']
					),
					'icon-target'
				);
				self::kpi_card(
					__( 'Active Streaks', 'wb-gamification' ),
					number_format_i18n( $stats['active_streaks'] ),
					sprintf(
						/* translators: %s: streak health percentage. */
						__( '%s%% streak health', 'wb-gamification' ),
						$stats['streak_health_pct']
					),
					'icon-flame'
				);
				self::kpi_card(
					__( 'Kudos Given', 'wb-gamification' ),
					number_format_i18n( $stats['kudos_given'] ),
					sprintf(
						/* translators: %d = number of days */
						__( 'Last %d days', 'wb-gamification' ),
						$period
					),
					'icon-heart-handshake'
				);
				?>
			</div>

			<div class="wb-gam-analytics__two-col">

				<!-- Top actions -->
				<div class="wb-gam-analytics__panel">
					<h2><?php esc_html_e( 'Top Actions by Points', 'wb-gamification' ); ?></h2>
					<?php if ( empty( $stats['top_actions'] ) ) : ?>
						<?php self::render_no_data(); ?>
					<?php else : ?>
						<table class="wbgam-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Action', 'wb-gamification' ); ?></th>
									<th><?php esc_html_e( 'Events', 'wb-gamification' ); ?></th>
									<th><?php esc_html_e( 'Total pts', 'wb-gamification' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $stats['top_actions'] as $row ) : ?>
									<?php
									$_action_label = \WBGam\Engine\Registry::label_for( (string) $row['action_id'] );
									?>
									<tr>
										<td><?php echo esc_html( $_action_label ); ?></td>
										<td><?php echo esc_html( number_format_i18n( (int) $row['events'] ) ); ?></td>
										<td><?php echo esc_html( number_format_i18n( (int) $row['pts'] ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>

				<!-- Top earners -->
				<div class="wb-gam-analytics__panel">
					<h2>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d = number of days */
								__( 'Top Earners - Last %d Days', 'wb-gamification' ),
								$period
							)
						);
						?>
					</h2>
					<?php if ( empty( $stats['top_earners'] ) ) : ?>
						<?php self::render_no_data(); ?>
					<?php else : ?>
						<?php
						// Resolve the default currency label so the analytics
						// header reads e.g. "Coins" on coins-default sites.
						$pt_service          = new \WBGam\Services\PointTypeService();
						$pt_record_analytics = $pt_service->get( $pt_service->default_slug() );
						$points_label_admin  = (string) ( $pt_record_analytics['label'] ?? __( 'Points', 'wb-gamification' ) );
						?>
						<table class="wbgam-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Member', 'wb-gamification' ); ?></th>
									<th><?php echo esc_html( $points_label_admin ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php
								foreach ( $stats['top_earners'] as $row ) :
									$user = get_userdata( (int) $row['user_id'] );
									if ( ! $user ) {
										continue;
									}
									?>
									<tr>
										<td>
											<?php echo get_avatar( (int) $row['user_id'], 24 ); ?>
											<?php echo esc_html( $user->display_name ); ?>
										</td>
										<td><?php echo esc_html( number_format_i18n( (int) $row['pts'] ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>

			</div><!-- .wb-gam-analytics__two-col -->

			<!-- Daily points sparkline (simple bar chart via inline SVG) -->
			<div class="wb-gam-analytics__panel">
				<h2><?php esc_html_e( 'Daily Points Trend', 'wb-gamification' ); ?></h2>
				<?php self::render_sparkline( $stats['daily_points'], $period ); ?>
			</div>

			<!-- Behavioural intelligence (v2.5 / AI v1 projection) -->
			<?php self::render_intelligence_panels(); ?>

			<!-- Integration drift (unknown action_ids fired in the last 24h) -->
			<?php self::render_unknown_actions_panel(); ?>

			<!-- Dead-lettered side effects (failed badge / notification / webhook fan-out) -->
			<?php self::render_side_effect_failures_panel(); ?>

		</div><!-- .wrap -->
		<?php
	}

	// ── Data queries ─────────────────────────────────────────────────────────────

	/**
	 * Fetch and cache all analytics stats for a given time period.
	 *
	 * @param int $period Number of days to look back (7, 30, or 90).
	 * @return array<string, mixed> Associative array of stat values.
	 */
	public static function get_stats( int $period ): array {
		$cache_key = "wb_gam_analytics_{$period}";

		// Two layers: wp_cache memoises within the request; the transient carries
		// the result ACROSS requests. Without a persistent object cache (Redis),
		// wp_cache is per-request only, so every dashboard load re-ran three
		// full-window GROUP BY scans over wb_gam_points. The transient lands in
		// the options table on such installs and holds for CACHE_TTL. The data is
		// time-windowed; flush_stats() drops it whenever points move, so a hand award shows at once.
		$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $cached ) {
			return (array) $cached;
		}
		$persisted = get_transient( $cache_key );
		if ( false !== $persisted ) {
			wp_cache_set( $cache_key, $persisted, self::CACHE_GROUP, self::CACHE_TTL );
			return (array) $persisted;
		}

		global $wpdb;
		// Every column bounded here is UTC; the window is the site's last N days as a UTC bound.
		$since = Clock::site_cutoff( "-{$period} days" );

		// Points total.
		$points_total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(points),0) FROM {$wpdb->prefix}wb_gam_points WHERE created_at >= %s AND is_spend = 0",
				$since
			)
		);

		// Active members (at least 1 point in period).
		//
		// EVERY member count on this dashboard joins wp_users, and that is not defensive noise.
		//
		// Nothing cleaned up after a deleted member before 1.6.4, so these tables are full of rows
		// belonging to people who no longer exist -- 11,378 orphaned streak rows against 152 real ones
		// on the dev site. Counting those rows against a denominator of LIVE members is what produced
		// "6822.5% streak health" and "125.8% of active members" on a screen an owner is supposed to
		// make decisions from. The purge (MemberData) stops new orphans; this makes the dashboard
		// truthful on the sites that already have them, today, without deleting anything.
		// "Members earning" means members who earned: a positive row. A spend, a
		// deduction or a reversal is negative and does not make a member active
		// (Basecamp 10555844439: one spend-only member moved the count 390 to 391).
		$active_members = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.user_id)
				   FROM {$wpdb->prefix}wb_gam_points p
				   JOIN {$wpdb->users} u ON u.ID = p.user_id
				  WHERE p.created_at >= %s AND p.points > 0",
				$since
			)
		);

		// Total members.
		$total_members = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );

		// Badges earned in period.
		$badges_earned = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_user_badges WHERE earned_at >= %s",
				$since
			)
		);

		// Badge earners, as a share of active members.
		//
		// The label says "% of active members", so the numerator has to BE a subset of active members
		// -- otherwise the figure is not a percentage of anything. It was counting every member who
		// earned a badge in the window (including ghosts, and including members who earned a tenure
		// badge without being active at all) over a denominator of active members, so it could sail
		// past 100% and did: 125.8%.
		$badge_earners    = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT b.user_id)
				   FROM {$wpdb->prefix}wb_gam_user_badges b
				   JOIN {$wpdb->users} u ON u.ID = b.user_id
				  WHERE b.earned_at >= %s
				    AND EXISTS (
				        SELECT 1 FROM {$wpdb->prefix}wb_gam_points p
				         WHERE p.user_id = b.user_id AND p.created_at >= %s AND p.points > 0
				    )",
				$since,
				$since
			)
		);
		$badge_earner_pct = $active_members > 0
			? round( ( $badge_earners / $active_members ) * 100, 1 )
			: 0;

		// Challenges completed in period.
		$challenges_completed = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_challenge_log WHERE completed_at >= %s",
				$since
			)
		);

		// Completion rate over the challenges that were started or finished in the period, so it never passes 100%.
		$challenges_started       = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_challenge_log WHERE created_at >= %s OR completed_at >= %s",
				$since,
				$since
			)
		);
		$challenge_completion_pct = $challenges_started > 0
			? round( ( $challenges_completed / $challenges_started ) * 100, 1 )
			: 0;

		// Active streaks (current_streak > 0 and not lapsed), counting only members who still exist.
		//
		// This is the one that printed 6822.5%: 11,530 streak rows over 169 live members, because
		// 11,378 of those rows belonged to members who had been deleted.
		// live_sql() returns a fragment already run through $wpdb->prepare().
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		$active_streaks = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT s.user_id)
			   FROM {$wpdb->prefix}wb_gam_streaks s
			   JOIN {$wpdb->users} u ON u.ID = s.user_id
			  WHERE s.current_streak > 0 AND " . StreakEngine::live_sql( 's.' )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		$streak_health_pct = $total_members > 0
			? round( ( $active_streaks / $total_members ) * 100, 1 )
			: 0;

		// Kudos given in period; a revoked kudos no longer counts.
		$kudos_given = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_kudos WHERE revoked_at IS NULL AND created_at >= %s",
				$since
			)
		);

		// Points given by hand, over the same window and filter as $points_total. Its own query, not a
		// sum over the top-ten list below: a small hand award never makes that list, so summing it
		// there under-reports (and a big one inflates the share). Uses KEY idx_action.
		$manual_in     = implode( ', ', array_fill( 0, count( ManualAwardPage::ACTION_IDS ), '%s' ) );
		$manual_points = (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $manual_in is one %s per id, bound below.
				"SELECT COALESCE(SUM(points),0) FROM {$wpdb->prefix}wb_gam_points
				  WHERE action_id IN ( {$manual_in} ) AND created_at >= %s AND is_spend = 0",
				array_merge( ManualAwardPage::ACTION_IDS, array( $since ) )
			)
		);

		// Top 10 actions by total points.
		$top_actions = $wpdb->get_results(
			$wpdb->prepare(
				// Awards by hand are stored under three names and read as one.
				"SELECT CASE WHEN action_id IN ( 'manual', 'manual_admin' ) THEN 'manual_award' ELSE action_id END AS action_id, COUNT(*) AS events, SUM(points) AS pts
				   FROM {$wpdb->prefix}wb_gam_points
				  WHERE created_at >= %s AND is_spend = 0
				  GROUP BY 1
				  ORDER BY pts DESC
				  LIMIT 10",
				$since
			),
			ARRAY_A
		) ?: array();

		// Top 10 earners in period.
		$top_earners = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, SUM(points) AS pts
				   FROM {$wpdb->prefix}wb_gam_points
				  WHERE created_at >= %s AND is_spend = 0
				  GROUP BY user_id
				  ORDER BY pts DESC
				  LIMIT 10",
				$since
			),
			ARRAY_A
		) ?: array();

		// Daily points for sparkline, grouped by SITE day (created_at is UTC).
		$local = Clock::sql_utc_to_local( 'created_at', (int) strtotime( $since . ' UTC' ), time() );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $local is built by Clock from a fixed column name.
		$daily_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE({$local}) AS day, SUM(points) AS pts
				   FROM {$wpdb->prefix}wb_gam_points
				  WHERE created_at >= %s AND is_spend = 0
				  GROUP BY day
				  ORDER BY day ASC",
				$since
			),
			ARRAY_A
		) ?: array();
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$daily_points = array();
		foreach ( $daily_rows as $row ) {
			$daily_points[ $row['day'] ] = (int) $row['pts'];
		}

		$data = compact(
			'points_total',
			'manual_points',
			'active_members',
			'total_members',
			'badges_earned',
			'badge_earner_pct',
			'challenges_completed',
			'challenge_completion_pct',
			'active_streaks',
			'streak_health_pct',
			'kudos_given',
			'top_actions',
			'top_earners',
			'daily_points'
		);

		wp_cache_set( $cache_key, $data, self::CACHE_GROUP, self::CACHE_TTL );
		set_transient( $cache_key, $data, self::CACHE_TTL );

		return $data;
	}

	// ── Render helpers ───────────────────────────────────────────────────────────

	/**
	 * Render a single KPI card widget.
	 *
	 * @param string     $title Card heading.
	 * @param string     $value Formatted primary metric value.
	 * @param string     $sub   Sub-label / contextual description.
	 * @param string     $icon  Emoji or icon character for the card.
	 * @param array|null $next Optional next step for an empty number: array{url:string,label:string}.
	 * @return void
	 */
	public static function kpi_card( string $title, string $value, string $sub, string $icon, ?array $next = null ): void {
		?>
		<div class="wb-gam-analytics__kpi-card wb-gam-admin-kpi-card">
			<span class="wb-gam-analytics__kpi-icon wb-gam-admin-kpi-icon <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
			<span class="wb-gam-analytics__kpi-value wb-gam-admin-kpi-value"><?php echo esc_html( $value ); ?></span>
			<span class="wb-gam-analytics__kpi-title wb-gam-admin-kpi-title"><?php echo esc_html( $title ); ?></span>
			<?php if ( '' !== $sub ) : ?>
				<span class="wb-gam-analytics__kpi-sub wb-gam-admin-kpi-sub"><?php echo esc_html( $sub ); ?></span>
			<?php endif; ?>
			<?php if ( $next ) : // An empty number says what to do about it. ?>
				<a class="wb-gam-admin-kpi-next" href="<?php echo esc_url( (string) $next['url'] ); ?>"><?php echo esc_html( (string) $next['label'] ); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render two intelligence panels - high churn-risk + anomaly flagged.
	 *
	 * Surfaces the wb_gam_user_intelligence projection that
	 * IntelligenceProjector populates on the daily cron. Without these
	 * panels the projection is invisible to admins - useful for
	 * scripts and the SDK, but hidden from the people who'd actually
	 * use the data (community managers, growth team).
	 *
	 * Read-only listing. Sorts by churn_risk DESC for the risk panel,
	 * by events_30d DESC for the anomaly panel. Caps at 25 rows per
	 * panel - power users with a big install can build their own
	 * reporting on top of the REST endpoint.
	 */
	private static function render_intelligence_panels(): void {
		if ( ! get_option( 'wb_gam_feature_user_intelligence_v1' ) ) {
			return; // Projection table not migrated yet - silent skip.
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$at_risk = $wpdb->get_results(
			"SELECT i.user_id, i.churn_risk, i.engagement_score, i.recency_days, i.events_30d, u.display_name, u.user_login
			   FROM {$wpdb->prefix}wb_gam_user_intelligence i
			   JOIN {$wpdb->users} u ON u.ID = i.user_id
			  WHERE i.churn_risk >= 0.7
			  ORDER BY i.churn_risk DESC
			  LIMIT 25",
			ARRAY_A
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$anomalies = $wpdb->get_results(
			"SELECT i.user_id, i.events_30d, i.action_diversity, i.engagement_score, u.display_name, u.user_login
			   FROM {$wpdb->prefix}wb_gam_user_intelligence i
			   JOIN {$wpdb->users} u ON u.ID = i.user_id
			  WHERE i.anomaly_flag = 1
			  ORDER BY i.events_30d DESC
			  LIMIT 25",
			ARRAY_A
		);

		$last_computed = (string) $wpdb->get_var(
			"SELECT computed_at FROM {$wpdb->prefix}wb_gam_user_intelligence ORDER BY computed_at DESC LIMIT 1"
		);
		?>
		<div class="wb-gam-analytics__two-col wbgam-mt-md">
			<div class="wb-gam-analytics__panel">
				<h2 class="wbgam-flex-row">
					<span class="icon-trending-down" aria-hidden="true"></span>
					<?php esc_html_e( 'Members at churn risk', 'wb-gamification' ); ?>
				</h2>
				<p class="description">
					<?php esc_html_e( 'Members whose engagement score has fallen far enough that they\'re likely to drift away. Re-engage with a personalised nudge.', 'wb-gamification' ); ?>
				</p>
				<?php if ( empty( $at_risk ) ) : ?>
					<p class="description"><?php esc_html_e( 'No members above the high-risk threshold (0.7). Either your community is exceptionally engaged or the projection cron hasn\'t finished its first pass - check back tomorrow.', 'wb-gamification' ); ?></p>
				<?php else : ?>
					<table class="wbgam-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Member', 'wb-gamification' ); ?></th>
								<th><?php esc_html_e( 'Risk', 'wb-gamification' ); ?></th>
								<th><?php esc_html_e( 'Last seen', 'wb-gamification' ); ?></th>
								<th><?php esc_html_e( '30d events', 'wb-gamification' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $at_risk as $row ) : ?>
								<tr>
									<td><strong><?php echo esc_html( $row['display_name'] ?: $row['user_login'] ); ?></strong></td>
									<td><?php echo esc_html( number_format( (float) $row['churn_risk'], 2 ) ); ?></td>
									<td>
										<?php
										$days = (int) $row['recency_days'];
										echo esc_html(
											$days >= 999
												? __( 'never', 'wb-gamification' )
												: sprintf(
													/* translators: %d: days */
													_n( '%d day ago', '%d days ago', $days, 'wb-gamification' ),
													$days
												)
										);
										?>
									</td>
									<td><?php echo (int) $row['events_30d']; ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>

			<div class="wb-gam-analytics__panel">
				<h2 class="wbgam-flex-row">
					<span class="icon-triangle-alert" aria-hidden="true"></span>
					<?php esc_html_e( 'Possible gaming activity', 'wb-gamification' ); ?>
				</h2>
				<p class="description">
					<?php esc_html_e( 'High event volume with very low action diversity - the "bot grinding one action" pattern. Review before assuming abuse: some legitimate members really do only do one thing.', 'wb-gamification' ); ?>
				</p>
				<?php if ( empty( $anomalies ) ) : ?>
					<p class="description"><?php esc_html_e( 'No members flagged. Anomaly detection requires >500 events in 30 days AND <3 distinct actions; communities below those volumes simply won\'t trip the heuristic.', 'wb-gamification' ); ?></p>
				<?php else : ?>
					<table class="wbgam-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Member', 'wb-gamification' ); ?></th>
								<th><?php esc_html_e( '30d events', 'wb-gamification' ); ?></th>
								<th><?php esc_html_e( 'Actions used', 'wb-gamification' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $anomalies as $row ) : ?>
								<tr>
									<td><strong><?php echo esc_html( $row['display_name'] ?: $row['user_login'] ); ?></strong></td>
									<td><?php echo (int) $row['events_30d']; ?></td>
									<td><?php echo (int) $row['action_diversity']; ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</div>

		<?php if ( ! empty( $last_computed ) ) : ?>
			<p class="description wbgam-mt-sm">
				<?php
				printf(
					/* translators: %s: timestamp */
					esc_html__( 'Intelligence signals last computed: %s. Cron runs daily; force a refresh per-user via the REST endpoint or `wp eval` if you need fresher data.', 'wb-gamification' ),
					'<code>' . esc_html( \WBGam\Engine\Clock::date_label( (string) $last_computed ) ) . '</code>'
				);
				?>
			</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render the "unknown action_ids" diagnostic panel.
	 *
	 * Surfaces events that called `Engine::process()` with an action_id
	 * that is not in the Registry - the silent failure class Engine
	 * v1.5.0 started logging via `wb_gam_unknown_action`. The dashboard
	 * is the production-facing surface; `debug.log` only works in dev.
	 *
	 * The buffer is a 24-hour transient (see {@see \WBGam\Engine\Engine}
	 * UNKNOWN_ACTIONS_TRANSIENT), so it self-clears between runs and
	 * doesn't grow unbounded. Empty buffer renders nothing - no panel,
	 * no noise - so healthy installs see a clean dashboard.
	 */
	private static function render_unknown_actions_panel(): void {
		$buffer = \WBGam\Engine\Engine::get_unknown_actions_recent();
		if ( empty( $buffer ) ) {
			return;
		}
		?>
		<div class="wb-gam-analytics__panel wbgam-mt-md">
			<h2 class="wbgam-flex-row">
				<span class="icon-triangle-alert" aria-hidden="true"></span>
				<?php esc_html_e( 'Unknown action IDs fired (last 24h)', 'wb-gamification' ); ?>
			</h2>
			<p class="description">
				<?php esc_html_e( 'These events were rejected because the action_id was not registered with the engine. Usually means a typo in custom code, a deactivated integration plugin, or a manifest that did not load. Each row aggregates all firings of that ID.', 'wb-gamification' ); ?>
			</p>
			<table class="wbgam-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Action ID', 'wb-gamification' ); ?></th>
						<th><?php esc_html_e( 'Events', 'wb-gamification' ); ?></th>
						<th><?php esc_html_e( 'Last seen', 'wb-gamification' ); ?></th>
						<th><?php esc_html_e( 'Did you mean?', 'wb-gamification' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $buffer as $action_id => $row ) : ?>
						<tr>
							<td><code><?php echo esc_html( (string) $action_id ); ?></code></td>
							<td><?php echo (int) ( $row['count'] ?? 0 ); ?></td>
							<td>
								<?php
								$seen = (int) ( $row['last_seen'] ?? 0 );
								echo esc_html(
									$seen > 0
										? sprintf(
											/* translators: %s: human-readable time difference. */
											__( '%s ago', 'wb-gamification' ),
											human_time_diff( $seen )
										)
										: __( 'unknown', 'wb-gamification' )
								);
								?>
							</td>
							<td>
								<?php
								$suggestions = isset( $row['suggestions'] ) && is_array( $row['suggestions'] )
									? $row['suggestions']
									: array();
								if ( empty( $suggestions ) ) {
									echo '<span class="description">' . esc_html__( 'No close match in registered actions.', 'wb-gamification' ) . '</span>';
								} else {
									$mapped = array_map(
										static fn( $s ) => '<code>' . esc_html( (string) $s ) . '</code>',
										$suggestions
									);
									echo wp_kses( implode( ', ', $mapped ), array( 'code' => array() ) );
								}
								?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description wbgam-mt-sm">
				<?php esc_html_e( 'Rows auto-expire after 24 hours. If a suggestion looks right, update the calling code to use that exact ID. If there is no suggestion, the owning integration plugin is probably not active or its manifest did not load.', 'wb-gamification' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Render the dead-lettered side-effects panel.
	 *
	 * Surfaces the wb_gam_side_effect_failures backlog -- failed badge /
	 * notification / webhook fan-out that {@see \WBGam\Engine\SideEffectDispatcher}
	 * queued for reconciliation. 'pending' rows are still being auto-retried by
	 * the reconcile cron; 'exhausted' rows have hit MAX_RETRIES and need human
	 * triage, so each gets a Retry button (POST /tools/retry-side-effect/{id})
	 * to re-fire once the cause is fixed. An empty backlog renders nothing.
	 *
	 * @return void
	 */
	private static function render_side_effect_failures_panel(): void {
		$counts = \WBGam\Engine\SideEffectDispatcher::get_failure_counts();
		if ( empty( $counts ) ) {
			return;
		}
		$pending   = (int) ( $counts['pending'] ?? 0 );
		$exhausted = (int) ( $counts['exhausted'] ?? 0 );
		$rows      = \WBGam\Engine\SideEffectDispatcher::get_recent_failures( 20 );
		?>
		<div class="wb-gam-analytics__panel wbgam-mt-md">
			<h2 class="wbgam-flex-row">
				<span class="icon-triangle-alert" aria-hidden="true"></span>
				<?php esc_html_e( 'Side effects that failed to run', 'wb-gamification' ); ?>
			</h2>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: count still retrying, 2: count exhausted. */
						__( 'A badge award, notification, or webhook could not be delivered. Still retrying automatically: %1$d. Given up and need attention: %2$d. Fix the cause, then Retry.', 'wb-gamification' ),
						$pending,
						$exhausted
					)
				);
				?>
			</p>
			<table class="wbgam-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Side effect', 'wb-gamification' ); ?></th>
						<th><?php esc_html_e( 'Member', 'wb-gamification' ); ?></th>
						<th><?php esc_html_e( 'Error', 'wb-gamification' ); ?></th>
						<th><?php esc_html_e( 'Tries', 'wb-gamification' ); ?></th>
						<th><?php esc_html_e( 'Status', 'wb-gamification' ); ?></th>
						<th><?php esc_html_e( 'Last attempt', 'wb-gamification' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'wb-gamification' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $rows as $row ) :
						$fid     = (int) $row['id'];
						$status  = (string) ( $row['status'] ?? 'pending' );
						$is_dead = 'exhausted' === $status;
						$user    = get_userdata( (int) $row['user_id'] );
						$last    = (string) ( $row['last_attempt_at'] ?? '' );
						?>
						<tr>
							<td><code><?php echo esc_html( (string) $row['side_effect'] ); ?></code></td>
							<td><?php echo esc_html( $user ? $user->display_name : sprintf( '#%d', (int) $row['user_id'] ) ); ?></td>
							<td><span class="description"><?php echo esc_html( (string) ( $row['error_message'] ?? '' ) ); ?></span></td>
							<td><?php echo (int) $row['retry_count']; ?></td>
							<td>
								<span class="wbgam-pill wbgam-pill--<?php echo $is_dead ? 'error' : 'info'; ?>">
									<?php echo $is_dead ? esc_html__( 'Needs attention', 'wb-gamification' ) : esc_html__( 'Retrying', 'wb-gamification' ); ?>
								</span>
							</td>
							<td>
							<?php
							echo esc_html(
								$last
									? sprintf(
										/* translators: %s: human-readable time difference. */
										__( '%s ago', 'wb-gamification' ),
										human_time_diff( (int) strtotime( $last . ' UTC' ) )
									)
									: '-'
							);
							?>
							</td>
							<td>
								<button
									type="button"
									class="wbgam-btn wbgam-btn--sm wbgam-btn--secondary"
									data-wb-gam-rest-action="wbGamToolsSettings"
									data-wb-gam-rest-method="POST"
									data-wb-gam-rest-path="/tools/retry-side-effect/<?php echo (int) $fid; ?>"
									data-wb-gam-rest-after="reload"
									data-wb-gam-rest-success-toast="<?php esc_attr_e( 'Side effect re-ran successfully.', 'wb-gamification' ); ?>"
									data-wb-gam-rest-error-toast="<?php esc_attr_e( 'Still failing. Check the cause and try again.', 'wb-gamification' ); ?>">
									<?php esc_html_e( 'Retry', 'wb-gamification' ); ?>
								</button>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * The empty state for a panel with nothing to chart yet: say why, and where to go next.
	 */
	private static function render_no_data(): void {
		?>
		<p class="description">
			<?php
			printf(
				/* translators: 1: link to the Points settings, 2: link to the Award Points page */
				esc_html__( 'Nothing earned in this period yet. Members earn points from the actions switched on under %1$s, or you can %2$s by hand.', 'wb-gamification' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=wb-gamification#points' ) ) . '">' . esc_html__( 'Points settings', 'wb-gamification' ) . '</a>',
				'<a href="' . esc_url( admin_url( 'admin.php?page=wb-gamification-award' ) ) . '">' . esc_html__( 'award points', 'wb-gamification' ) . '</a>'
			);
			?>
		</p>
		<?php
	}

	private static function render_sparkline( array $daily_points, int $period ): void {
		if ( empty( $daily_points ) ) {
			self::render_no_data();
			return;
		}

		// Fill gaps so every day in range has a value. Keys are site-calendar days, matching the
		// query's grouping; walking calendar days (not 86400s steps) stays exact across DST.
		$first  = new \DateTimeImmutable( Clock::site_date( "-{$period} days" ) );
		$span   = (int) $first->diff( new \DateTimeImmutable( Clock::site_date() ) )->days;
		$filled = array();
		for ( $i = 0; $i <= $span; $i++ ) {
			$key            = $first->modify( "+{$i} days" )->format( 'Y-m-d' );
			$filled[ $key ] = $daily_points[ $key ] ?? 0;
		}

		$max   = max( $filled ) ?: 1;
		$total = array_sum( $filled );
		$days  = array_keys( $filled );
		// The keys are site-calendar days: show each in the site's date format.
		$label = static fn( string $day ): string => Clock::site_label( ( new \DateTimeImmutable( $day, wp_timezone() ) )->getTimestamp(), $day, get_option( 'date_format' ) );
		$first = (string) reset( $days );
		$last  = (string) end( $days );

		// A chart with no scale is a picture of some rectangles.
		//
		// It rendered as bare bars: no axis, no labels, no baseline. And because one busy day sets the
		// maximum, every other day was drawn at ~1% of 80px - a row of 1px stubs that read as broken
		// rather than as "quiet days". The scale is now stated, so a tall bar next to flat ones is
		// legible as what it is instead of looking like a rendering fault.
		$summary = sprintf(
			/* translators: 1: number of points on the busiest day, 2: total points, 3: start date, 4: end date. */
			__( 'Daily points. Busiest day: %1$s points. Total: %2$s points, %3$s to %4$s.', 'wb-gamification' ),
			number_format_i18n( $max ),
			number_format_i18n( $total ),
			$label( $first ),
			$label( $last )
		);

		echo '<div class="wb-gam-analytics__chart">';

		// role=img + a label, rather than aria-hidden. The chart WAS hidden from assistive tech
		// entirely, which means the only trend on the page did not exist for a screen-reader user.
		echo '<div class="wb-gam-analytics__sparkline" role="img" aria-label="' . esc_attr( $summary ) . '">';

		$w = 100 / max( 1, count( $filled ) ); // % width per bar.

		foreach ( $filled as $day => $pts ) {
			// A day with points must be VISIBLE. Rounded against a large max, a quiet day floors to 0%
			// and disappears, so "a few points" and "no points at all" looked identical.
			$h = $pts > 0 ? max( 2, (int) round( ( $pts / $max ) * 100 ) ) : 0;

			$bar_title = esc_attr(
				sprintf(
					/* translators: 1: date, 2: points earned that day (a number). */
					__( '%1$s: %2$s pts', 'wb-gamification' ),
					$label( $day ),
					number_format_i18n( $pts )
				)
			);
			$bar_width = esc_attr( number_format( $w, 4 ) );

			echo '<div class="wb-gam-analytics__spark-bar' . ( 0 === $h ? ' is-empty' : '' ) . '" style="--bar-h:' . (int) $h . '%;--bar-w:' . $bar_width . '%" title="' . $bar_title . '"></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $h is an int; $bar_width and $bar_title are esc_attr()-escaped.
		}

		echo '</div>';

		// The axis. Without the maximum printed somewhere, the tallest bar could be 10 points or 10
		// million and the chart looks identical.
		echo '<div class="wb-gam-analytics__chart-axis">';
		echo '<span class="wb-gam-analytics__chart-max">' . esc_html( sprintf( /* translators: %s: highest daily points total. */ __( 'peak %s', 'wb-gamification' ), number_format_i18n( $max ) ) ) . '</span>';
		echo '<span class="wb-gam-analytics__chart-dates"><span>' . esc_html( $label( $first ) ) . '</span><span>' . esc_html( $label( $last ) ) . '</span></span>';
		echo '</div>';

		echo '</div>';
	}
}
