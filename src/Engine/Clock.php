<?php
/**
 * The plugin clock: every stored moment is UTC, every window is read in the site calendar.
 *
 * The WordPress model (post_date_gmt): a datetime column holds UTC, written from PHP with
 * `current_time( 'mysql', true )`, never SQL NOW() (the database server's zone varies by host).
 * What a person means by "today", "this week" or "the last 7 days" is the SITE's calendar
 * (Settings > General), so a window is worked out in the site zone and converted to the UTC instant
 * the column can be compared with. Pure calendar keys (a streak's last active DATE, a cohort week)
 * stay site-calendar strings.
 *
 *     $since = Clock::site_cutoff( '-7 days' );       // UTC bound: 7 days ago
 *     $today = Clock::site_day_start( 'today' );      // UTC instant of the site's midnight
 *     $day   = Clock::site_date( '-1 days' );         // site-calendar Y-m-d key
 *
 * Before 1.6.5 the plugin stored site-local wall-clock strings instead; DbUpgrader converts those
 * rows once (card 10344291999). bin/check-clock-contract.sh enforces this contract.
 *
 * @package WB_Gamification
 * @since   1.6.4
 */

namespace WBGam\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * UTC bounds for moment columns, resolved in the site calendar.
 *
 * @package WB_Gamification
 */
final class Clock {

	/**
	 * Which timezone are times shown in? One door for every edit field and label.
	 *
	 * @param int $user_id Who the time is shown to; 0 for the current user.
	 * @return \DateTimeZone
	 */
	public static function display_timezone( int $user_id = 0 ): \DateTimeZone {
		/**
		 * The timezone times are shown in to a person (Time Standard
		 * display_timezone()). Default the member's own choice (Profile > "Show
		 * times in"), else the site's (Settings > General); a site can still
		 * return any zone here. Storage stays UTC and calendar windows ("today",
		 * "this week") stay in the site calendar so boards are the same for all.
		 *
		 * @since 1.7.1
		 *
		 * @param \DateTimeZone $timezone Site timezone.
		 * @param int           $user_id  Who the time is shown to (current user when 0 was passed).
		 */
		$viewer = $user_id > 0 ? $user_id : get_current_user_id();
		$zone   = wp_timezone();

		// The member's own choice (Profile > "Show times in"), when they made one.
		$own = MemberPrefs::timezone( $viewer );
		if ( '' !== $own ) {
			try {
				$zone = new \DateTimeZone( $own );
			} catch ( \Exception $e ) {
				$zone = wp_timezone();
			}
		}

		$tz = apply_filters( 'wb_gam_display_timezone', $zone, $viewer );
		return $tz instanceof \DateTimeZone ? $tz : wp_timezone();
	}

	/**
	 * The one formatter for every time shown (Time Standard date_label()).
	 *
	 * @param string|int|null $utc      Stored UTC datetime (a naive string is read as UTC) or a Unix timestamp.
	 * @param string          $fallback Returned for empty, zero-date or unparseable values.
	 * @param string|null     $format   PHP date format; null for the site's date and time formats.
	 * @param int             $user_id  Who the time is shown to; 0 for the current user.
	 * @return string
	 */
	public static function date_label( $utc, string $fallback = '', ?string $format = null, int $user_id = 0 ): string {
		if ( is_int( $utc ) ) {
			$ts = $utc;
		} else {
			$utc = (string) $utc;
			$ts  = ( '' === $utc || 0 === strpos( $utc, '0000-00-00' ) ) ? false : strtotime( $utc . ( preg_match( '/[zZ]|[+-]\d{2}:?\d{2}$/', $utc ) ? '' : ' UTC' ) );
		}
		if ( false === $ts || $ts <= 0 ) {
			return $fallback;
		}
		$format = $format ?? trim( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
		return (string) wp_date( $format, $ts, self::display_timezone( $user_id ) );
	}

	/**
	 * A stored moment in the SITE's zone, whoever is looking.
	 *
	 * For things that belong to the site calendar rather than to a viewer: challenge windows (they open and
	 * close at site midnight), exports an admin hands to someone else, images cached for everyone.
	 *
	 * @since 1.7.2
	 *
	 * @param string|int|null $utc      Stored UTC datetime or Unix timestamp.
	 * @param string          $fallback Returned for empty or unparseable values.
	 * @param string|null     $format   PHP date format; null for the site's date and time formats.
	 * @return string
	 */
	public static function site_label( $utc, string $fallback = '', ?string $format = null ): string {
		$ts = is_int( $utc ) ? $utc : ( '' === (string) $utc ? false : strtotime( (string) $utc . ' UTC' ) ); // " UTC" alone reads as now.
		if ( false === $ts || $ts <= 0 || ( ! is_int( $utc ) && 0 === strpos( (string) $utc, '0000-00-00' ) ) ) {
			return $fallback;
		}
		$format = $format ?? trim( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
		return (string) wp_date( $format, $ts, wp_timezone() );
	}

	/**
	 * The refusal for a challenge that ends before it starts, or null.
	 *
	 * @since 1.7.3
	 *
	 * @param string|null $starts Stored UTC datetime, empty for none.
	 * @param string|null $ends   Stored UTC datetime, empty for none.
	 * @return \WP_Error|null
	 */
	public static function window_error( ?string $starts, ?string $ends ): ?\WP_Error {
		$from = strtotime( (string) $starts );
		$to   = strtotime( (string) $ends );
		return false === $from || false === $to || $to > $from ? null : new \WP_Error( 'wb_gam_invalid_window', __( 'The end must be after the start.', 'wb-gamification' ), array( 'status' => 400 ) );
	}

	/**
	 * The current instant, as a Unix timestamp. One door so tests can pin it.
	 *
	 * @since 1.7.2
	 *
	 * @return int
	 */
	public static function now(): int {
		return (int) current_time( 'timestamp', true ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.RequestedUTC -- gmt epoch, stubbable in tests.
	}

	/**
	 * The UTC instant of the next time the site clock reads `$weekday` at `$time`.
	 *
	 * "Monday 08:00" means the site's Monday 08:00, whatever the UTC offset, and it stays 08:00 across a
	 * clock change. Always strictly in the future: today counts only while its time is still ahead.
	 *
	 * @since 1.7.2
	 *
	 * @param string $weekday English weekday name, e.g. 'monday'.
	 * @param string $time    Site-local 24-hour time, 'H:i'.
	 * @return int Unix timestamp (UTC).
	 */
	public static function next_site_weekday( string $weekday, string $time = '00:00' ): int {
		$now       = self::site_now();
		[ $h, $m ] = array_map( 'intval', explode( ':', $time . ':0' ) );
		$target    = strtolower( $weekday );

		// At most eight days: today (if still ahead) through the same weekday next week.
		for ( $i = 0; $i <= 7; $i++ ) {
			$day = $now->modify( "+{$i} days" )->setTime( $h, $m );
			if ( strtolower( $day->format( 'l' ) ) === $target && $day->getTimestamp() > $now->getTimestamp() ) {
				return $day->getTimestamp();
			}
		}

		return $now->modify( "next {$target}" )->setTime( $h, $m )->getTimestamp(); // Unknown weekday name: PHP's own reading.
	}

	/**
	 * The site-calendar week key (Y-W) an instant falls in.
	 *
	 * For a job scheduled ahead: the week it is FOR is decided when it is scheduled and passed to it,
	 * so a delayed run still works on the right week.
	 *
	 * @since 1.7.2
	 *
	 * @param int $timestamp Unix timestamp (UTC).
	 * @return string
	 */
	public static function site_week_of( int $timestamp ): string {
		return ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( wp_timezone() )->format( 'Y-W' );
	}

	/**
	 * A stored UTC moment as ISO-8601 with an explicit `Z`, for REST and webhook output.
	 *
	 * Without a zone marker a client reads "2026-07-14 12:00:00" as ITS local time. Clients show it
	 * in the member's zone; the server never guesses.
	 *
	 * @since 1.7.2
	 *
	 * @param string|int|null $utc Stored UTC datetime (a naive string is read as UTC), an ISO string, or a Unix timestamp.
	 * @return string|null `Y-m-d\TH:i:s\Z`, or null for empty, zero-date or unparseable values.
	 */
	public static function iso( $utc ): ?string {
		if ( is_int( $utc ) ) {
			$ts = $utc;
		} else {
			$utc = (string) $utc;
			$ts  = ( '' === $utc || 0 === strpos( $utc, '0000-00-00' ) ) ? false : strtotime( $utc . ( preg_match( '/[zZ]|[+-]\d{2}:?\d{2}$/', $utc ) ? '' : ' UTC' ) );
		}
		return ( false === $ts || $ts <= 0 ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', $ts );
	}

	/**
	 * A date a person or client sent, as the UTC datetime we store. No zone means UTC.
	 *
	 * @since 1.7.3
	 *
	 * @param mixed $value Such as 2026-10-01, 2026-10-01T09:30 or 2026-10-01T09:30:00+02:00.
	 * @return string|null `Y-m-d H:i:s`, or null when it is not a date.
	 */
	public static function from_input( $value ): ?string {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?([zZ]|[+-]\d{2}:?\d{2})?)?$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		$iso = self::iso( $value );
		return null === $iso ? null : gmdate( 'Y-m-d H:i:s', (int) strtotime( $iso ) );
	}

	/**
	 * REST validate_callback for a date that may be left empty.
	 *
	 * @since 1.7.3
	 *
	 * @param mixed            $value   Value sent.
	 * @param \WP_REST_Request $request Request.
	 * @param string           $param   Its name.
	 * @return true|\WP_Error
	 */
	public static function validate_input( $value, $request, $param ) {
		return '' === $value || null === $value || null !== self::from_input( $value )
			? true
			/* translators: %s: field name. */
			: new \WP_Error( 'rest_invalid_param', sprintf( __( '%s must be a date such as 2026-10-01 09:30 (UTC).', 'wb-gamification' ), $param ), array( 'status' => 400 ) );
	}

	/**
	 * A UTC bound, offset by a relative modifier resolved in the SITE calendar.
	 *
	 * "-1 month" or "monday this week" mean the site's month and week, so they are applied to the
	 * site-zone "now" and the result is converted to UTC for comparison with a UTC column.
	 *
	 * @param string $modifier A strtotime() relative modifier, e.g. '-7 days', 'monday this week'.
	 * @return string MySQL datetime (Y-m-d H:i:s), UTC.
	 */
	public static function site_cutoff( string $modifier ): string {
		return self::utc( self::modify( $modifier ) );
	}

	/**
	 * The UTC instant of the site's midnight, offset by a relative modifier.
	 *
	 * "Since midnight 7 days ago" in the site calendar. Correct across DST: the day a clock change
	 * lands on is 23 or 25 hours long, and the next midnight is computed, not added.
	 *
	 * @param string $modifier A strtotime() relative modifier, e.g. 'today', '-7 days', 'tomorrow'.
	 * @return string MySQL datetime (Y-m-d H:i:s), UTC.
	 */
	public static function site_day_start( string $modifier = 'today' ): string {
		return self::utc( self::modify( $modifier )->setTime( 0, 0 ) );
	}

	/**
	 * A site-calendar date key (Y-m-d). Not a moment: compare it only with DATE columns and keys.
	 *
	 * @param string $modifier A strtotime() relative modifier, e.g. 'now', '-1 days'.
	 * @return string
	 */
	public static function site_date( string $modifier = 'now' ): string {
		return self::modify( $modifier )->format( 'Y-m-d' );
	}

	/**
	 * The current site-calendar week key (Y-W) the cohort tables file members under.
	 *
	 * @return string
	 */
	public static function site_week(): string {
		return self::site_now()->format( 'Y-W' );
	}

	/**
	 * SQL that shifts a UTC datetime column into site wall-clock time, for grouping by site day.
	 *
	 * Exact across DST: the offset is a CASE over the zone's transitions inside [$from, $to], so a
	 * point earned at 23:30 site time on a DST day lands on that day, not the next.
	 *
	 * @param string $column Column reference, e.g. 'created_at' or 'p.created_at'.
	 * @param int    $from   Earliest UTC timestamp the query covers.
	 * @param int    $to     Latest UTC timestamp the query covers.
	 * @return string SQL expression.
	 */
	public static function sql_utc_to_local( string $column, int $from, int $to ): string {
		return 'DATE_ADD(' . self::column( $column ) . ', INTERVAL ' . self::offset_case( $column, $from, $to, false ) . ' SECOND)';
	}

	/**
	 * SQL that converts a site wall-clock datetime column to UTC. Used once, by the storage migration.
	 *
	 * An ambiguous fall-back hour resolves to its first occurrence, as PHP does.
	 *
	 * @param string $column Column reference.
	 * @param int    $from   Earliest UTC timestamp the rows can hold.
	 * @param int    $to     Latest UTC timestamp the rows can hold.
	 * @return string SQL expression.
	 */
	public static function sql_local_to_utc( string $column, int $from, int $to ): string {
		return 'DATE_SUB(' . self::column( $column ) . ', INTERVAL ' . self::offset_case( $column, $from, $to, true ) . ' SECOND)';
	}

	/**
	 * Whether the site zone is UTC for the whole span (the storage migration then has nothing to do).
	 *
	 * @param int $from Span start, UTC timestamp.
	 * @param int $to   Span end, UTC timestamp.
	 * @return bool
	 */
	public static function is_utc_site( int $from, int $to ): bool {
		foreach ( self::offsets( $from, $to ) as $offset ) {
			if ( 0 !== $offset['offset'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The site-zone "now".
	 *
	 * @return \DateTimeImmutable
	 */
	private static function site_now(): \DateTimeImmutable {
		// A true UTC epoch (gmt = true), read through current_time() so tests can pin "now".
		return ( new \DateTimeImmutable( '@' . (int) current_time( 'timestamp', true ) ) )->setTimezone( wp_timezone() ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.RequestedUTC -- gmt epoch, stubbable in tests.
	}

	/**
	 * The site-zone "now" moved by a relative modifier; an unparseable modifier falls back to now.
	 *
	 * @param string $modifier Relative modifier.
	 * @return \DateTimeImmutable
	 */
	private static function modify( string $modifier ): \DateTimeImmutable {
		$now = self::site_now();
		try {
			$moved = $now->modify( $modifier );
			// DateMalformedStringException only exists as a throwable contract on PHP 8.3+.
			// PHPStan's CI job analyses under PHP 8.2 (this plugin supports 8.1-8.5, see
			// CLAUDE.md), where ->modify() cannot throw and this catch is correctly unreachable
			// FOR THAT VERSION -- but it is live, load-bearing code on 8.3+, where an unparseable
			// modifier throws instead of returning false. Removing the catch to satisfy the 8.2
			// analysis would make 8.3+ fatal on a bad modifier instead of falling back to $now.
			// @phpstan-ignore-next-line -- unreachable only under the PHP version PHPStan runs on, not on 8.3+.
		} catch ( \Exception $e ) {
			return $now;
		}
		return false === $moved ? $now : $moved;
	}

	/**
	 * Format a moment as a UTC MySQL datetime.
	 *
	 * @param \DateTimeImmutable $at Moment.
	 * @return string
	 */
	private static function utc( \DateTimeImmutable $at ): string {
		return $at->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Guard a column reference before it is concatenated into SQL.
	 *
	 * @param string $column Column reference.
	 * @return string
	 * @throws \InvalidArgumentException When the reference is not a plain column name.
	 */
	private static function column( string $column ): string {
		if ( 1 !== preg_match( '/^[a-z0-9_.]+$/i', $column ) ) {
			throw new \InvalidArgumentException( 'Clock: invalid column reference.' );
		}
		return $column;
	}

	/**
	 * The zone's offsets over a span: [ [ 'ts' => int, 'offset' => int ], ... ], first entry at $from.
	 *
	 * @param int $from Span start, UTC timestamp.
	 * @param int $to   Span end, UTC timestamp.
	 * @return array<int, array{ts:int, offset:int}>
	 */
	private static function offsets( int $from, int $to ): array {
		$zone        = wp_timezone();
		$transitions = $zone->getTransitions( $from, max( $from, $to ) );
		if ( ! $transitions ) { // A fixed-offset zone such as "+05:30".
			return array(
				array(
					'ts'     => $from,
					'offset' => $zone->getOffset( new \DateTimeImmutable( '@' . $from ) ),
				),
			);
		}
		return array_map(
			static fn( array $t ): array => array(
				'ts'     => (int) $t['ts'],
				'offset' => (int) $t['offset'],
			),
			$transitions
		);
	}

	/**
	 * The offset (seconds) as SQL: a constant, or a CASE over the span's transition boundaries.
	 *
	 * @param string $column   Column reference (already guarded).
	 * @param int    $from     Span start.
	 * @param int    $to       Span end.
	 * @param bool   $is_local Whether the column holds site wall-clock values (boundaries shift).
	 * @return string
	 */
	private static function offset_case( string $column, int $from, int $to, bool $is_local ): string {
		$offsets = self::offsets( $from, $to );
		if ( 1 === count( $offsets ) ) {
			return (string) $offsets[0]['offset'];
		}
		$sql = 'CASE';
		for ( $i = 1, $n = count( $offsets ); $i < $n; $i++ ) {
			// A local column crosses a transition at the wall-clock time the change happens.
			$edge = $offsets[ $i ]['ts'] + ( $is_local ? $offsets[ $i - 1 ]['offset'] : 0 );
			$sql .= " WHEN {$column} < '" . gmdate( 'Y-m-d H:i:s', $edge ) . "' THEN " . $offsets[ $i - 1 ]['offset'];
		}
		return $sql . ' ELSE ' . $offsets[ $n - 1 ]['offset'] . ' END';
	}
}
