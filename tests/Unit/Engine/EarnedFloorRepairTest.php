<?php
/**
 * One-time repair of `earned` on sites whose ledger was pruned before 1.7.2.
 *
 * `earned` was backfilled from a ledger the pruner had already thinned, so members held `earned = 0`
 * with a real balance: level and all-time rank read zero. `total = earned - spent`, so `earned >= total`
 * always holds, and `earned = GREATEST(earned, total)` is a provable lower bound that can never credit a
 * member with more than they earned.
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
use ReflectionMethod;
use WBGam\Engine\DbUpgrader;

/**
 * Pins the shape and the bounds of the earned floor repair.
 */
class EarnedFloorRepairTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Statements run, in order.
	 *
	 * @var string[]
	 */
	private array $sql = array();

	/**
	 * Options written.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * Range ends the fake database reports, in order.
	 *
	 * @var array<int, int|null>
	 */
	private array $bounds = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->sql     = array();
		$this->options = array();
		Functions\when( 'get_option' )->alias( fn( $k, $d = false ) => $this->options[ $k ] ?? $d );
		Functions\when( 'update_option' )->alias(
			function ( $k, $v ) {
				$this->options[ $k ] = $v;
				return true;
			}
		);
		defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
		Functions\when( 'add_option' )->alias(
			function ( $k, $v ) {
				if ( array_key_exists( $k, $this->options ) ) {
					return false;
				}
				$this->options[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $k ) {
				unset( $this->options[ $k ] );
				return true;
			}
		);
		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $q, ...$a ) => $q . ' /* ' . implode( ',', array_map( 'strval', $a ) ) . ' */' );
		$this->bounds = array( 5000, 9000, null ); // Range ends the keyset walk finds, then nothing left.
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			function ( $q ) {
				$this->sql[] = $q;
				return array_shift( $this->bounds );
			}
		);
		$wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( $q ) {
				$this->sql[] = $q;
				return 1;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function run_step(): void {
		( new ReflectionMethod( DbUpgrader::class, 'ensure_earned_floor' ) )->invoke( null );
	}

	#[Test]
	public function it_only_ever_raises_earned_up_to_total_one_key_range_at_a_time(): void {
		$this->run_step();

		$updates = array_values( array_filter( $this->sql, static fn( $q ) => 0 === strpos( ltrim( $q ), 'UPDATE' ) ) );
		$this->assertCount( 2, $updates, 'One UPDATE per key range found.' );
		foreach ( $updates as $q ) {
			$this->assertMatchesRegularExpression( '/SET\s+earned\s*=\s*total\s+WHERE\s+user_id\s*>\s*%d\s+AND\s+user_id\s*<=\s*%d\s+AND\s+earned\s*<\s*total/i', $q, 'The repair may only lift earned to total, and only inside a primary-key range: an unbounded predicate rescans the whole table on every chunk.' );
		}
		$this->assertStringContainsString( '/* 0,5000 */', $updates[0], 'First range starts at 0.' );
		$this->assertStringContainsString( '/* 5000,9000 */', $updates[1], 'Each range starts where the last ended.' );
	}

	#[Test]
	public function it_walks_to_the_end_then_marks_itself_done(): void {
		$this->run_step();

		$this->assertEmpty( $this->bounds, 'Walked until the keyset ran out.' );
		$this->assertNotEmpty( $this->options['wb_gam_feature_earned_floor_v1'] ?? '', 'Done flag must be set so it runs once.' );
	}

	#[Test]
	public function it_does_nothing_once_done(): void {
		$this->options['wb_gam_feature_earned_floor_v1'] = '1';
		$this->run_step();
		$this->assertSame( array(), $this->sql );
	}

	#[Test]
	public function a_second_request_does_not_repeat_the_work_while_the_first_runs(): void {
		$this->options['wb_gam_earned_floor_lock'] = time();
		$this->run_step();
		$this->assertSame( array(), $this->sql );
	}

	#[Test]
	public function a_lock_left_by_a_dead_request_is_taken_over_and_released(): void {
		$this->options['wb_gam_earned_floor_lock'] = time() - 3600;
		$this->run_step();
		$this->assertNotEmpty( $this->sql );
		$this->assertArrayNotHasKey( 'wb_gam_earned_floor_lock', $this->options );
	}
}
