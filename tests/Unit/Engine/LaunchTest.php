<?php
/**
 * The Live / Not live switch (Basecamp 10582122699).
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\Launch;

#[CoversClass( Launch::class )]
class LaunchTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var array<string, mixed> */
	private array $options = array();

	/** @var array<int, string[]> Caps held by user id. */
	private array $caps = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = array();
		$this->caps    = array();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias( fn( $k, $d = false ) => $this->options[ $k ] ?? $d );
		Functions\when( 'update_option' )->alias(
			function ( $k, $v ) {
				$this->options[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'user_can' )->alias( fn( $uid, $cap ) => in_array( $cap, $this->caps[ (int) $uid ] ?? array(), true ) );
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => in_array( $cap, $this->caps[ 7 ] ?? array(), true ) );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'esc_html__' )->returnArg();
		require_once __DIR__ . '/Stubs/WPErrorStub.php';
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function a_site_with_no_setting_is_live(): void {
		$this->assertTrue( Launch::is_live(), 'An update never hides anything.' );
	}

	#[Test]
	public function only_an_explicit_not_live_hides_the_site(): void {
		$this->options[ Launch::OPTION ] = '0';
		$this->assertFalse( Launch::is_live() );
		$this->options[ Launch::OPTION ] = '1';
		$this->assertTrue( Launch::is_live() );
	}

	#[Test]
	public function while_not_live_members_neither_earn_nor_see(): void {
		$this->options[ Launch::OPTION ] = '0';
		$this->caps[7]                   = array(); // A member.

		$this->assertFalse( Launch::can_earn( 7 ) );
		$this->assertFalse( Launch::can_see() );
	}

	#[Test]
	public function while_not_live_administrators_and_staff_still_test_everything(): void {
		$this->options[ Launch::OPTION ] = '0';

		$this->caps[7] = array( 'manage_options' );
		$this->assertTrue( Launch::can_see() );
		$this->assertTrue( Launch::can_earn( 7 ) );

		// Staff given one plugin permission keep their admin screens working.
		$this->caps[7] = array( 'wb_gam_manage_members' );
		$this->assertTrue( Launch::can_see() );
		$this->assertTrue( Launch::can_earn( 7 ) );
	}

	#[Test]
	public function once_live_everyone_sees_and_earns(): void {
		$this->caps[7] = array();
		$this->assertTrue( Launch::can_see() );
		$this->assertTrue( Launch::can_earn( 7 ) );
	}

	#[Test]
	public function the_setting_is_stored_as_one_option(): void {
		Launch::set_live( false );
		$this->assertSame( '0', $this->options[ Launch::OPTION ] );
		Launch::set_live( true );
		$this->assertSame( '1', $this->options[ Launch::OPTION ] );
	}

	#[Test]
	public function only_our_own_blocks_and_routes_are_held_back(): void {
		$this->options[ Launch::OPTION ] = '0';
		$this->caps[7]                   = array();

		$this->assertNull( Launch::hold_block( null, array( 'blockName' => 'core/paragraph' ) ) );
		$this->assertSame( '', Launch::hold_block( null, array( 'blockName' => 'wb-gamification/leaderboard' ) ) );
		$this->assertNull( Launch::hold_rest( null, null, new class() {
			public function get_route(): string {
				return '/wp/v2/posts';
			}
		} ) );
		$blocked = Launch::hold_rest( null, null, new class() {
			public function get_route(): string {
				return '/wb-gamification/v1/leaderboard';
			}
		} );
		$this->assertInstanceOf( \WP_Error::class, $blocked );
	}

	#[Test]
	public function a_brand_new_install_starts_not_live_and_an_existing_one_is_left_alone(): void {
		Functions\when( 'add_option' )->alias(
			function ( $k, $v ) {
				$this->options[ $k ] = $v;
				return true;
			}
		);

		// An update: the schema version is already recorded.
		$this->options['wb_gam_db_version'] = '1.7.1';
		Launch::start_not_live_on_first_install();
		$this->assertArrayNotHasKey( Launch::OPTION, $this->options );
		$this->assertTrue( Launch::is_live() );

		// A first install: no schema version yet.
		$this->options = array();
		Launch::start_not_live_on_first_install();
		$this->assertSame( '0', $this->options[ Launch::OPTION ] );
		$this->assertFalse( Launch::is_live() );

		// A choice already made is never overwritten.
		$this->options = array( Launch::OPTION => '1' );
		Launch::start_not_live_on_first_install();
		$this->assertSame( '1', $this->options[ Launch::OPTION ] );
	}
}
