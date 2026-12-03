<?php
/**
 * Two ledger rules 1.7.1 relies on (Basecamp 10570384111, review item 8):
 * a spend never moves `earned` (revoking a -40 spend raised earned 115 to 155, Basecamp 10555931682),
 * and a reset starts `earned` over too, by reclassifying the member's spends (Basecamp 10561229620).
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\PointsEngine;

#[CoversClass( PointsEngine::class )]
class LedgerEarnedRulesTest extends TestCase {

	/**
	 * Fake database that records each statement with its bound values.
	 *
	 * @var object
	 */
	private object $db;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wp_cache_get' )->justReturn( array( array( 'slug' => 'points', 'is_default' => 1 ) ) );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'get_option' )->justReturn( 'points' );
		$this->db = new class() {
			public string $prefix = 'wp_';
			public array $sql     = array();
			public function prepare( $sql, ...$args ) {
				return array( 'sql' => $sql, 'args' => $args );
			}
			public function query( $q ) {
				$this->sql[] = $q;
				return 1;
			}
		};
		$GLOBALS['wpdb'] = $this->db;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function taking_back_a_spend_moves_the_balance_but_not_earned(): void {
		PointsEngine::bump_user_total( 7, 'points', 40, true ); // Revoke a -40 spend.
		PointsEngine::bump_user_total( 7, 'points', -10 );      // Revoke a +10 award.

		$this->assertSame( array( 7, 'points', 40, 0 ), $this->db->sql[0]['args'], 'a spend leaves earned alone' );
		$this->assertSame( array( 7, 'points', -10, -10 ), $this->db->sql[1]['args'], 'an award moves both' );
	}

	#[Test]
	public function a_reset_sets_earned_to_the_balance_and_reclassifies_the_spends_for_that_type(): void {
		PointsEngine::reset_earned( 7, 'points' );

		$this->assertStringContainsString( 'SET is_spend = 0', $this->db->sql[0]['sql'] );
		$this->assertSame( array( 7, 'points' ), $this->db->sql[0]['args'] );
		$this->assertStringContainsString( 'SET earned = total', $this->db->sql[1]['sql'] );
		$this->assertSame( array( 7, 'points' ), $this->db->sql[1]['args'] );
	}

	#[Test]
	public function the_reset_route_covers_every_point_type_the_member_holds(): void {
		$src  = (string) file_get_contents( dirname( __DIR__, 3 ) . '/src/API/MembersController.php' );
		$body = substr( $src, (int) strpos( $src, 'public function reset_points(' ), 2600 );
		$this->assertStringContainsString( 'array_keys( PointsEngine::get_totals_by_type( $id ) )', $body );
		$this->assertMatchesRegularExpression( '/foreach \( \$types as \$type \).*PointsEngine::reset_earned\( \$id, \$type \)/s', $body );
	}
}
