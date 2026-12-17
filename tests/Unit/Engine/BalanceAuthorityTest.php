<?php
/**
 * The member's balance comes from wb_gam_user_totals, never from the ledger (1.7.2).
 *
 * user_totals is bumped inside the same transaction as every ledger row, so it is the balance. The ledger
 * is history, and history can be pruned: a debit that summed it refused to spend or deduct points the
 * member visibly had (Basecamp: "Points ledger pruning breaks balances and once-only rewards").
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
use WBGam\Engine\PointsEngine;
use WBGam\Engine\Transaction;

/**
 * Pins where debit() reads the balance from.
 */
class BalanceAuthorityTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Every prepared statement, in order.
	 *
	 * @var string[]
	 */
	private array $queries = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->alias( static fn( $name, $default_value = false ) => in_array( $name, array( 'wb_gam_excluded_users', 'wb_gam_excluded_roles' ), true ) ? array() : $default_value );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_users' )->justReturn( array() );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set_last_changed' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'current_time' )->justReturn( '2026-12-15 00:00:00' );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
		Functions\when( 'sanitize_key' )->returnArg( 1 );
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );

		$this->queries = array();
		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			function ( $q ) {
				$this->queries[] = $q;
				return $q;
			}
		);
		// Balance 500 in user_totals; the ledger (never asked) would say 0 after a prune.
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			static fn( $q ) => str_contains( (string) $q, 'wb_gam_user_totals' ) ? 500 : 0
		);
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() );
		$wpdb->shouldReceive( 'insert' )->andReturn( 1 );
		$wpdb->shouldReceive( 'query' )->andReturn( 1 );
		$wpdb->insert_id = 1;
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		Transaction::reset_for_tests();
		parent::tearDown();
	}

	/**
	 * Whether any captured statement matches a pattern.
	 *
	 * @param string $pattern PCRE pattern.
	 */
	private function ran( string $pattern ): bool {
		foreach ( $this->queries as $q ) {
			if ( preg_match( $pattern, $q ) ) {
				return true;
			}
		}
		return false;
	}

	#[Test]
	public function debit_reads_the_balance_from_user_totals_under_a_row_lock(): void {
		$result = PointsEngine::debit( 7, 400, 'redemption' );

		$this->assertTrue( $result['success'], 'A member holding 500 can spend 400 even when the ledger rows are pruned.' );
		$this->assertSame( 100, $result['new_balance'] );
		$this->assertTrue( $this->ran( '/SELECT\s+total\s+FROM\s+wp_wb_gam_user_totals.*FOR UPDATE/s' ), 'The balance must be read from user_totals FOR UPDATE.' );
	}

	#[Test]
	public function debit_never_sums_the_ledger_for_the_balance(): void {
		PointsEngine::debit( 7, 400, 'redemption' );
		$this->assertFalse( $this->ran( '/SUM\(\s*points\s*\).*wb_gam_points.*FOR UPDATE/s' ), 'The ledger is history and may be pruned; it is not the balance.' );
	}

	#[Test]
	public function a_member_with_no_balance_row_still_has_a_row_to_lock(): void {
		PointsEngine::debit( 7, 10, 'redemption' );
		$this->assertTrue( $this->ran( '/INSERT\s+IGNORE\s+INTO\s+wp_wb_gam_user_totals/i' ), 'A row must exist before it is locked, or two first-time debits do not serialise.' );
	}

	#[Test]
	public function spending_more_than_the_balance_is_still_refused(): void {
		$result = PointsEngine::debit( 7, 600, 'redemption' );
		$this->assertFalse( $result['success'] );
		$this->assertSame( 'insufficient_balance', $result['reason'] );
	}
}
