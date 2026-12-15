<?php
/**
 * An excluded member has no rank and no league standing (1.7.2, Basecamp 10574883850).
 *
 * 1.7.1 removed excluded members from every board and count, but get_user_rank() still ranked the
 * excluded member themselves (the Hub drawer and /leaderboard/me showed "Your rank #1"), and the weekly
 * cohort (league) engine never asked who is excluded: it placed them in a cohort, ranked them, and
 * counted them in other members' standings.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\CohortEngine;
use WBGam\Engine\LeaderboardEngine;

/**
 * Pins the exclusion contract on the rank and cohort paths.
 */
class ExcludedMemberRankTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Every prepared statement the engine built, in order.
	 *
	 * @var string[]
	 */
	private array $queries = array();

	/**
	 * Whether the member the test asks about is excluded.
	 *
	 * @var bool
	 */
	private bool $excluded = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'current_time' )->alias( static fn( $type, $gmt = 0 ) => 'timestamp' === $type ? strtotime( '2026-09-26 12:00:00 UTC' ) : '2026-09-26 12:00:00' );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => $default );
		Functions\when( 'sanitize_key' )->returnArg( 1 );
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults = array() ) => array_merge( (array) $defaults, (array) $args ) );
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'get_user_meta' )->alias(
			function ( $user_id, $key ) {
				return ( $this->excluded && 'wb_gam_sandboxed' === $key ) ? '1' : '';
			}
		);

		$this->queries = array();
		$this->excluded = false;
		global $wpdb;
		$wpdb           = Mockery::mock();
		$wpdb->prefix   = 'wp_';
		$wpdb->usermeta = 'wp_usermeta';
		$wpdb->users    = 'wp_users';
		$wpdb->shouldReceive( 'get_blog_prefix' )->andReturn( 'wp_' );
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			function ( $q, ...$args ) {
				// Keep the bound values beside the SQL: the exclusion key is bound, not written into the text.
				$flat            = array();
				array_walk_recursive( $args, static function ( $v ) use ( &$flat ) { $flat[] = (string) $v; } );
				$this->queries[] = $q . ' /* binds: ' . implode( ' | ', $flat ) . ' */';
				return $q;
			}
		);
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() );
		$wpdb->shouldReceive( 'get_var' )->andReturn( 0 );
		$wpdb->shouldReceive( 'query' )->andReturn( 0 );
		$wpdb->shouldReceive( 'get_row' )->andReturn( array( 'cohort_id' => '2026-39-t0-0', 'tier' => 0 ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Whether any captured statement mentions the Members > Exclude flag, i.e. carries the exclusion fragment.
	 *
	 * @param string $needle Text a statement must contain.
	 */
	private function some_query_contains( string $needle ): bool {
		foreach ( $this->queries as $q ) {
			if ( str_contains( $q, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	#[Test]
	public function an_excluded_member_has_no_rank_and_the_database_is_never_asked(): void {
		$this->excluded = true;
		global $wpdb;
		$wpdb = Mockery::mock();
		$wpdb->shouldNotReceive( 'get_var' );
		$wpdb->shouldNotReceive( 'get_results' );

		$this->assertSame(
			array( 'rank' => 0, 'points' => 0, 'points_to_next' => null ),
			LeaderboardEngine::get_user_rank( 7, 'all' )
		);
	}

	#[Test]
	public function an_excluded_member_has_no_league_standing(): void {
		$this->excluded = true;
		$this->assertNull( CohortEngine::get_user_standing( 7 ) );
		$this->assertSame( array(), $this->queries, 'No cohort query should run for an excluded member.' );
	}

	#[Test]
	public function other_members_standings_do_not_count_excluded_members(): void {
		CohortEngine::get_user_standing( 7 );
		$this->assertTrue( $this->some_query_contains( 'wb_gam_sandboxed' ), 'The standings query must carry the exclusion predicate.' );
	}

	#[Test]
	public function cohort_assignment_skips_excluded_members(): void {
		CohortEngine::assign_cohorts();
		$assignment = array_values( array_filter( $this->queries, fn( $q ) => str_contains( $q, 'GROUP BY p.user_id' ) ) );
		$this->assertNotEmpty( $assignment, 'The assignment query did not run.' );
		$this->assertStringContainsString( 'wb_gam_sandboxed', $assignment[0] );
	}

	#[Test]
	public function this_weeks_cohort_rows_of_excluded_members_are_pruned(): void {
		CohortEngine::assign_cohorts();
		$prune = array_values( array_filter( $this->queries, fn( $q ) => preg_match( '/DELETE\s+cm\s+FROM\s+wp_wb_gam_cohort_members/i', $q ) ) );
		$this->assertNotEmpty( $prune, 'assign_cohorts() must remove excluded members from the current week.' );
		$this->assertStringContainsString( 'wb_gam_sandboxed', $prune[0] );
	}
}
