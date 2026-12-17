<?php
/**
 * WB Gamification - Recap Engine (Phase 3)
 *
 * Computes a "Year in Community" summary for a given user and year.
 * Inspired by Spotify Wrapped - surfaces moments of pride and
 * encourages sharing to drive organic growth.
 *
 * Data returned:
 *   - Total points earned in year
 *   - Points rank vs all members (percentile)
 *   - Top 3 actions by event count
 *   - Badges earned in year (count + list)
 *   - Peak activity week (ISO week, points earned)
 *   - Longest streak achieved in year (from points log density)
 *   - Challenges completed in year
 *   - Kudos given and received in year
 *   - Total events (actions) fired in year
 *   - Headline stat ("You were in the top N% of contributors")
 *
 * All queries are index-range scans on created_at (already indexed).
 * Results are object-cache backed (1 hour TTL).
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
 * Computes a yearly activity recap (Spotify Wrapped model) for a given user and year.
 *
 * @package WB_Gamification
 */
final class RecapEngine {

	private const CACHE_GROUP = 'wb_gamification';
	private const CACHE_TTL   = HOUR_IN_SECONDS;

	/**
	 * Get the full year recap for a user.
	 *
	 * @param int $user_id User ID to generate recap for.
	 * @param int $year    Four-digit year (e.g. 2024). 0 = previous calendar year.
	 * @return array Recap data array.
	 */
	public static function get_recap( int $user_id, int $year = 0 ): array {
		if ( $year <= 0 ) {
			$year = (int) wp_date( 'Y' ) - 1;
		}

		$cache_key = "wb_gam_recap_{$user_id}_{$year}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $cached ) {
			return (array) $cached;
		}

		// The site's calendar year, as UTC bounds for the UTC columns.
		$start = get_gmt_from_date( "{$year}-01-01 00:00:00" );
		$end   = get_gmt_from_date( "{$year}-12-31 23:59:59" );

		global $wpdb;

		// ── Points earned this year ──────────────────────────────────────────
		$points_this_year = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(points), 0)
				   FROM {$wpdb->prefix}wb_gam_points
				  WHERE user_id = %d AND is_spend = 0 AND created_at BETWEEN %s AND %s",
				$user_id,
				$start,
				$end
			)
		);

		// ── Total events fired ──────────────────────────────────────────────
		$total_events = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_events
				  WHERE user_id = %d AND created_at BETWEEN %s AND %s
				    AND action_id NOT LIKE %s AND action_id NOT LIKE %s",
				$user_id,
				$start,
				$end,
				// Content-removal rows are corrections, not something the member did (as top actions).
				'%' . $wpdb->esc_like( PointsEngine::REMOVED_SUFFIX ),
				'%' . $wpdb->esc_like( PointsEngine::RESTORED_SUFFIX )
			)
		);

		// ── Top 3 actions by frequency ──────────────────────────────────────
		$top_actions = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT action_id, COUNT(*) AS event_count
				   FROM {$wpdb->prefix}wb_gam_events
				  WHERE user_id = %d AND created_at BETWEEN %s AND %s
				    AND action_id NOT LIKE %s AND action_id NOT LIKE %s
				  GROUP BY action_id
				  ORDER BY event_count DESC
				  LIMIT 3",
				$user_id,
				$start,
				$end,
				// Content-removal rows are corrections, not something the member did.
				'%' . $wpdb->esc_like( PointsEngine::REMOVED_SUFFIX ),
				'%' . $wpdb->esc_like( PointsEngine::RESTORED_SUFFIX )
			),
			ARRAY_A
		) ?: array();

		// ── Badges earned this year ─────────────────────────────────────────
		$badges_this_year = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ub.badge_id, b.name, ub.earned_at
				   FROM {$wpdb->prefix}wb_gam_user_badges ub
				   JOIN {$wpdb->prefix}wb_gam_badge_defs b ON b.id = ub.badge_id
				  WHERE ub.user_id = %d AND ub.earned_at BETWEEN %s AND %s
				  ORDER BY ub.earned_at ASC",
				$user_id,
				$start,
				$end
			),
			ARRAY_A
		) ?: array();

		// ── Peak activity week ──────────────────────────────────────────────
		$peak_week = self::get_peak_week( $user_id, $year );

		// ── Challenges completed this year ──────────────────────────────────
		$challenges_completed = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_challenge_log
				  WHERE user_id = %d
				    AND completed_at IS NOT NULL
				    AND completed_at BETWEEN %s AND %s",
				$user_id,
				$start,
				$end
			)
		);

		// ── Kudos given / received (a revoked kudos no longer counts, as everywhere else) ──
		$kudos_given = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_kudos
				  WHERE giver_id = %d AND revoked_at IS NULL AND created_at BETWEEN %s AND %s",
				$user_id,
				$start,
				$end
			)
		);

		$kudos_received = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_kudos
				  WHERE receiver_id = %d AND revoked_at IS NULL AND created_at BETWEEN %s AND %s",
				$user_id,
				$start,
				$end
			)
		);

		// ── Rank / percentile among all members in year ─────────────────────
		$percentile = self::get_points_percentile( $user_id, $year, $points_this_year );

		// ── Headline ─────────────────────────────────────────────────────────
		$headline = self::compute_headline( $points_this_year, $percentile, $badges_this_year, $challenges_completed );

		$recap = array(
			'user_id'              => $user_id,
			'year'                 => $year,
			'points_this_year'     => $points_this_year,
			'total_events'         => $total_events,
			'top_actions'          => array_map(
				static fn( array $r ) => array(
					'action_id'   => $r['action_id'],
					'event_count' => (int) $r['event_count'],
				),
				$top_actions
			),
			'badges_earned'        => array(
				'count'  => count( $badges_this_year ),
				'badges' => array_map(
					static fn( array $r ) => array(
						'badge_id'  => $r['badge_id'],
						'name'      => $r['name'],
						'earned_at' => $r['earned_at'],
					),
					$badges_this_year
				),
			),
			'peak_week'            => $peak_week,
			'challenges_completed' => $challenges_completed,
			'kudos'                => array(
				'given'    => $kudos_given,
				'received' => $kudos_received,
			),
			'percentile'           => $percentile,
			'headline'             => $headline,
		);

		/**
		 * Filter the recap data before caching and returning.
		 *
		 * @param array $recap   Computed recap data.
		 * @param int   $user_id User ID.
		 * @param int   $year    Recap year.
		 */
		$recap = (array) apply_filters( 'wb_gam_recap_data', $recap, $user_id, $year );

		wp_cache_set( $cache_key, $recap, self::CACHE_GROUP, self::CACHE_TTL );

		return $recap;
	}

	// ── Private helpers ─────────────────────────────────────────────────────

	/**
	 * Find the ISO week in which the user earned the most points.
	 *
	 * @param int $user_id User ID to query.
	 * @param int $year    Four-digit year to search within.
	 * @return array{ week: string, week_start: string, points: int }|null Peak week data or null if no activity.
	 */
	private static function get_peak_week( int $user_id, int $year ): ?array {
		global $wpdb;

		// The site's calendar year, as UTC bounds for the UTC columns.
		$start = get_gmt_from_date( "{$year}-01-01 00:00:00" );
		$end   = get_gmt_from_date( "{$year}-12-31 23:59:59" );

		// Week of the SITE's calendar, not UTC's.
		$local = Clock::sql_utc_to_local( 'created_at', (int) strtotime( $start . ' UTC' ), (int) strtotime( $end . ' UTC' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $local is built by Clock from a fixed column name.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT DATE_SUB(DATE({$local}), INTERVAL WEEKDAY({$local}) DAY) AS week_start,
				        SUM(points) AS week_points
				   FROM {$wpdb->prefix}wb_gam_points
				  WHERE user_id = %d AND is_spend = 0 AND created_at BETWEEN %s AND %s
				  GROUP BY week_start
				  ORDER BY week_points DESC
				  LIMIT 1",
				$user_id,
				$start,
				$end
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $row ) {
			return null;
		}

		// The Monday the week starts on, in the site's calendar. 'week' stays the ISO code for API
		// readers (it paired the calendar year with the ISO week number, wrong around New Year).
		$monday = new \DateTimeImmutable( (string) $row['week_start'], wp_timezone() );
		return array(
			'week'       => $monday->format( 'o-\WW' ),
			'week_start' => $monday->format( 'Y-m-d' ),
			'points'     => (int) $row['week_points'],
		);
	}

	/**
	 * Compute the user's points percentile among all members who earned points in the given year.
	 *
	 * Returns a rounded integer 1–100 (100 = top earner).
	 *
	 * @param int $user_id     User ID to compute percentile for.
	 * @param int $year        Four-digit year to query.
	 * @param int $user_points Total points the user earned that year.
	 * @return int Percentile rank 0–100.
	 */
	private static function get_points_percentile( int $user_id, int $year, int $user_points ): int {
		if ( $user_points <= 0 ) {
			return 0;
		}

		global $wpdb;

		// The site's calendar year, as UTC bounds for the UTC columns.
		$start = get_gmt_from_date( "{$year}-01-01 00:00:00" );
		$end   = get_gmt_from_date( "{$year}-12-31 23:59:59" );

		$total_members = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT user_id)
				   FROM {$wpdb->prefix}wb_gam_points
				  WHERE created_at BETWEEN %s AND %s",
				$start,
				$end
			)
		);

		if ( $total_members <= 1 ) {
			return 100;
		}

		// Members who earned strictly fewer points than this user.
		$below = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (
				    SELECT user_id, SUM(points) AS total
				      FROM {$wpdb->prefix}wb_gam_points
				     WHERE is_spend = 0 AND created_at BETWEEN %s AND %s
				     GROUP BY user_id
				    HAVING total < %d
				 ) AS sub",
				$start,
				$end,
				$user_points
			)
		);

		return (int) round( ( $below / $total_members ) * 100 );
	}

	/**
	 * Generate a short, personalised headline for the recap card.
	 *
	 * @param int   $points     Total points earned in the year.
	 * @param int   $percentile Percentile rank 0–100 among all earners.
	 * @param array $badges     Array of badge rows earned in the year.
	 * @param int   $challenges Number of challenges completed in the year.
	 * @return string Translated headline string.
	 */
	private static function compute_headline(
		int $points,
		int $percentile,
		array $badges,
		int $challenges
	): string {
		if ( $points <= 0 ) {
			return __( 'Your journey starts here - see you next year!', 'wb-gamification' );
		}

		if ( $percentile >= 99 ) {
			return __( 'Top 1% contributor. You defined this community this year.', 'wb-gamification' );
		}

		if ( $percentile >= 90 ) {
			return sprintf(
				/* translators: %d = percentile rank */
				__( 'Top %d%% contributor - an outstanding year.', 'wb-gamification' ),
				100 - $percentile
			);
		}

		if ( $percentile >= 75 ) {
			return sprintf(
				/* translators: %d = percentile rank */
				__( 'You were in the top %d%% of contributors this year.', 'wb-gamification' ),
				100 - $percentile
			);
		}

		if ( count( $badges ) >= 5 ) {
			return sprintf(
				/* translators: %d = badge count */
				__( 'A badge collector - you earned %d badges this year.', 'wb-gamification' ),
				count( $badges )
			);
		}

		if ( $challenges >= 3 ) {
			return sprintf(
				/* translators: %d = challenges */
				__( 'Challenge champion - you completed %d challenges this year.', 'wb-gamification' ),
				$challenges
			);
		}

		return sprintf(
			/* translators: %d = points earned */
			__( 'You earned %s points this year - keep the momentum going!', 'wb-gamification' ),
			number_format_i18n( $points )
		);
	}

	/**
	 * A kudos was revoked: drop the cached recap of both members for the year it was given.
	 *
	 * The recap counts only live kudos, and is cached for an hour; without this the revoked kudos
	 * stayed in "kudos received" until the cache expired.
	 *
	 * @since 1.6.8
	 *
	 * @param int $kudos_id    Revoked kudos.
	 * @param int $giver_id    Giver.
	 * @param int $receiver_id Receiver.
	 * @return void
	 */
	public static function forget_kudos( int $kudos_id, int $giver_id, int $receiver_id ): void {
		global $wpdb;
		$created = (string) $wpdb->get_var( $wpdb->prepare( "SELECT created_at FROM {$wpdb->prefix}wb_gam_kudos WHERE id = %d", $kudos_id ) );
		// @clock-ok: the site-calendar year a member joined, converted from the stored UTC moment.
		$year = '' !== $created ? (int) get_date_from_gmt( $created, 'Y' ) : (int) wp_date( 'Y' );
		foreach ( array( $giver_id, $receiver_id ) as $user_id ) {
			wp_cache_delete( "wb_gam_recap_{$user_id}_{$year}", self::CACHE_GROUP );
		}
	}
}
