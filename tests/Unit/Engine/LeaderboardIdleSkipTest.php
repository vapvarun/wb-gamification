<?php
/**
 * The 5-minute leaderboard snapshot tick must cost one indexed read when nothing changed, and must
 * rebuild the moment something did.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use WBGam\Engine\LeaderboardEngine;

#[CoversClass( LeaderboardEngine::class )]
class LeaderboardIdleSkipTest extends TestCase {

	/**
	 * Options.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * Pinned now (UTC).
	 *
	 * @var int
	 */
	private int $now;

	/**
	 * Newest ledger id the fake database reports.
	 *
	 * @var int
	 */
	private int $max_id = 500;

	/**
	 * Read queries the engine ran before it stopped.
	 *
	 * @var int
	 */
	private int $reads = 0;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = array();
		$this->max_id  = 500;
		$this->reads   = 0;
		$this->now     = strtotime( '2026-07-14 12:10:00 UTC' );
		defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
		defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );

		Functions\when( 'current_time' )->alias(
			function ( $type, $gmt = 0 ) {
				if ( 'timestamp' === $type ) {
					return $this->now;
				}
				// The rebuild takes its start stamp here: stop there, we only need to know it was reached.
				throw new \RuntimeException( 'rebuild-started' );
			}
		);
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_option' )->alias( fn( $k, $d = false ) => $this->options[ $k ] ?? $d );
		Functions\when( 'update_option' )->alias(
			function ( $k, $v ) {
				$this->options[ $k ] = $v;
				return true;
			}
		);

		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			function () {
				++$this->reads;
				return $this->max_id;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * The state fingerprint exactly as write_snapshot() builds it.
	 */
	private function fingerprint(): string {
		$period = new ReflectionMethod( LeaderboardEngine::class, 'get_period_start' );
		return md5(
			(string) json_encode(
				array(
					$this->max_id,
					$period->invoke( null, 'day' ),
					$period->invoke( null, 'week' ),
					$period->invoke( null, 'month' ),
					(int) floor( $this->now / 3600 ),
				)
			)
		);
	}

	#[Test]
	public function an_unchanged_ledger_costs_one_read_and_is_stamped_as_verified(): void {
		$this->options['wb_gam_snapshot_state'] = $this->fingerprint();

		LeaderboardEngine::write_snapshot();

		$this->assertSame( 1, $this->reads, 'One indexed MAX(id) read, nothing else.' );
		$this->assertEqualsWithDelta( time(), (int) ( $this->options['wb_gam_snapshot_verified_at'] ?? 0 ), 5, 'Readers must be told the snapshot was re-confirmed, or they fall back to the live query after 10 minutes.' );
	}

	#[Test]
	public function a_new_ledger_row_forces_a_rebuild(): void {
		$this->options['wb_gam_snapshot_state'] = $this->fingerprint();
		$this->max_id                           = 501;

		$this->expectExceptionMessage( 'rebuild-started' );
		LeaderboardEngine::write_snapshot();
	}

	#[Test]
	public function a_new_hour_forces_a_rebuild(): void {
		$this->options['wb_gam_snapshot_state'] = $this->fingerprint();
		$this->now                              = strtotime( '2026-07-14 13:00:00 UTC' );

		$this->expectExceptionMessage( 'rebuild-started' );
		LeaderboardEngine::write_snapshot();
	}

	#[Test]
	public function a_first_run_with_no_remembered_state_rebuilds(): void {
		$this->expectExceptionMessage( 'rebuild-started' );
		LeaderboardEngine::write_snapshot();
	}
}
