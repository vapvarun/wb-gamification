<?php
/**
 * GET /members/{id}/level refuses another viewer while the member hides their level and points
 * (Basecamp 10570384111), by behaviour rather than source text.
 *
 * The standing-only routes (/level, and /points, which is private-history only) refuse with 403;
 * the whole-member route /members/{id} keeps the member and blanks the two fields instead.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\API;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\API\MembersController;

#[CoversNothing]
class LevelRouteStandingTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		require_once dirname( __DIR__ ) . '/Engine/Stubs/RestControllerStub.php';
		require_once dirname( __DIR__ ) . '/Engine/Stubs/WPErrorStub.php';
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'get_userdata' )->justReturn( (object) array( 'ID' => 7 ) );
		Functions\when( 'user_can' )->justReturn( false );
		Functions\when( 'get_option' )->justReturn( true );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		// Member 7 has "Show my level and points" off.
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public function prepare( $sql, ...$args ) {
				return $sql;
			}
			public function get_row( $sql, $output = null ) {
				return array( 'leaderboard_opt_out' => '0', 'show_rank' => '0', 'notification_mode' => 'smart' );
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function another_viewer_is_refused_with_403(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 8 );
		$out = ( new MembersController() )->get_level( array( 'id' => 7 ) );
		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'wb_gam_standing_hidden', $out->get_error_code() );
	}

	#[Test]
	public function a_guest_is_refused_with_403(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		$out = ( new MembersController() )->get_level( array( 'id' => 7 ) );
		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'wb_gam_standing_hidden', $out->get_error_code() );
	}
}
