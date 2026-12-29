<?php
/**
 * How long a rank arrow lasts, run for real against a database with the clock moved forward.
 *
 * It empties the points and the saved leaderboard, so only on a throwaway site:
 *   WB_GAM_DISPOSABLE_SITE=1 wp --require=wp-content/plugins/wb-gamification/tests/Live/leaderboard-rank-arrows.php rank-arrows-test
 *
 * --require loads it before WordPress, so the plugin finds the clock below from its first call.
 *
 * @package WB_Gamification
 */

namespace WBGam\Engine;

if ( ! defined( 'WP_CLI' ) || '1' !== getenv( 'WB_GAM_DISPOSABLE_SITE' ) ) {
	echo "Refusing to run: this deletes site data. Set WB_GAM_DISPOSABLE_SITE=1 on a throwaway site.\n";
	exit( 2 );
}

/**
 * The engine's clock, pinned: Clock and LeaderboardEngine call current_time() from this namespace.
 *
 * @param string $type 'mysql' or 'timestamp'.
 * @param mixed  $gmt  Passed on while no moment is pinned.
 * @return string|int
 */
function current_time( string $type, $gmt = 0 ) {
	if ( ! isset( $GLOBALS['wb_gam_test_now'] ) ) {
		return \current_time( $type, $gmt );
	}
	$now = strtotime( $GLOBALS['wb_gam_test_now'] . ' UTC' );
	return 'mysql' === $type ? gmdate( 'Y-m-d H:i:s', $now ) : $now;
}

\WP_CLI::add_command( 'rank-arrows-test', static function (): void {
	global $wpdb;
	$fail = 0;
	$is   = static function ( $want, $got, string $what ) use ( &$fail ): void {
		$fail += $want === $got ? 0 : 1;
		\WP_CLI::log( ( $want === $got ? '  PASS: ' : '  FAIL: ' ) . $what . ( $want === $got ? '' : ' - wanted ' . wp_json_encode( $want ) . ', got ' . wp_json_encode( $got ) ) );
	};

	$zone = get_option( 'timezone_string' );
	update_option( 'timezone_string', 'America/New_York' ); // UTC-5: the site's midnight is 05:00 UTC.
	add_filter( 'wb_gam_leaderboard_max_snapshot_age', static fn(): int => PHP_INT_MAX );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}wb_gam_points" );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}wb_gam_leaderboard_cache" );

	$ids = array();
	foreach ( array( 'ann', 'ben', 'cat', 'dan' ) as $name ) {
		$ids[ $name ] = (int) ( username_exists( "arrow_{$name}" ) ?: wp_insert_user( array( 'user_login' => "arrow_{$name}", 'user_pass' => wp_generate_password() ) ) );
	}
	$earn = static function ( string $name, int $points, string $when ) use ( $wpdb, $ids ): void {
		$wpdb->insert( "{$wpdb->prefix}wb_gam_points", array( 'user_id' => $ids[ $name ], 'action_id' => 'manual', 'points' => $points, 'point_type' => 'points', 'created_at' => $when ) );
	};
	// Rebuild at a UTC moment, then read a board: name => rank change, or 'new'.
	$at = static function ( string $utc, string $period ) use ( $ids ): array {
		$GLOBALS['wb_gam_test_now'] = $utc;
		LeaderboardEngine::write_snapshot();
		wp_cache_flush();
		$out = array();
		foreach ( LeaderboardEngine::get_leaderboard( $period, 10 ) as $row ) {
			$out[ (string) array_search( $row['user_id'], $ids, true ) ] = $row['is_new'] ? 'new' : $row['rank_change'];
		}
		return $out;
	};

	// Tuesday 15 December 2026, New York. Ann leads, then Ben, then Cat.
	$earn( 'ann', 300, '2026-12-15 15:00:00' );
	$earn( 'ben', 200, '2026-12-15 15:00:00' );
	$earn( 'cat', 100, '2026-12-15 15:00:00' );
	$first = array( 'ann' => 'new', 'ben' => 'new', 'cat' => 'new' );
	$is( $first, $at( '2026-12-15 16:00:00', 'week' ), 'everyone is new on the first build' );
	$is( $first, $at( '2026-12-16 04:59:00', 'week' ), 'still new at 23:59 the same day on the site, already the next day in UTC' );
	$is( array( 'ann' => 0, 'ben' => 0, 'cat' => 0 ), $at( '2026-12-16 05:01:00', 'week' ), 'the next site day: not new, nobody moved' );

	// Wednesday: Cat passes Ben.
	$earn( 'cat', 150, '2026-12-16 15:00:00' );
	$moved = array( 'ann' => 0, 'cat' => 1, 'ben' => -1 );
	$is( $moved, $at( '2026-12-16 15:05:00', 'week' ), 'Cat moved up one, Ben down one, Ann did not move' );
	$at( '2026-12-16 15:10:00', 'week' );
	$at( '2026-12-16 15:15:00', 'week' );
	$is( $moved, $at( '2026-12-17 04:59:00', 'week' ), 'the same after three more builds, to the end of the site day' );
	$is( $moved, $at( '2026-12-17 04:59:30', 'month' ), 'and on the month board' );
	$is( array( 'ann' => 0, 'cat' => 0, 'ben' => 0 ), $at( '2026-12-17 05:01:00', 'week' ), 'Thursday starts without arrows' );

	// A member who joins later in the week is new; one whose points are gone leaves.
	$earn( 'dan', 50, '2026-12-17 15:00:00' );
	$wpdb->delete( "{$wpdb->prefix}wb_gam_points", array( 'user_id' => $ids['ben'] ) );
	$is( array( 'ann' => 0, 'cat' => 0, 'dan' => 'new' ), $at( '2026-12-17 15:05:00', 'week' ), 'Dan joins as new, Ben is off the board' );

	// Monday 21 December: Cat was second last week and leads this one.
	$earn( 'cat', 20, '2026-12-21 05:00:30' );
	$earn( 'ann', 10, '2026-12-21 05:00:30' );
	$is( array( 'cat' => 'new', 'ann' => 'new' ), $at( '2026-12-21 05:01:00', 'week' ), 'a new week does not compare with last week' );
	$is( array( 'cat' => 'new', 'ann' => 'new' ), $at( '2026-12-21 05:06:00', 'week' ), 'nor on the build after' );
	$is( array( 'ann' => 0, 'cat' => 0, 'dan' => 0 ), $at( '2026-12-21 05:11:00', 'month' ), 'the month board goes on' );

	// 1 January: a new month.
	$earn( 'cat', 20, '2027-01-01 05:00:30' );
	$is( array( 'cat' => 'new' ), $at( '2027-01-01 05:01:00', 'month' ), 'a new month does not compare with last month' );

	$wpdb->query( "DELETE FROM {$wpdb->prefix}wb_gam_points" );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}wb_gam_leaderboard_cache" );
	array_map( 'wp_delete_user', $ids );
	update_option( 'timezone_string', $zone );

	\WP_CLI::log( $fail ? "{$fail} failed" : 'All passed' );
	exit( $fail ? 1 : 0 );
} );
