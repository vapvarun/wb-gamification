<?php
/**
 * The leaderboard exclusion is network-wide user meta: one site's admin may set it only for that
 * site's own members.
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
class NetworkExclusionTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		require_once dirname( __DIR__ ) . '/Engine/Stubs/RestControllerStub.php';
		require_once dirname( __DIR__ ) . '/Engine/Stubs/WPErrorStub.php';
		if ( ! class_exists( \WP_REST_Request::class ) ) {
			eval( 'class WP_REST_Request implements ArrayAccess { private $p = array(); public function set_param( $k, $v ) { $this->p[ $k ] = $v; } public function get_param( $k ) { return $this->p[ $k ] ?? null; } public function offsetExists( $k ): bool { return isset( $this->p[ $k ] ); } public function offsetGet( $k ): mixed { return $this->p[ $k ] ?? null; } public function offsetSet( $k, $v ): void { $this->p[ $k ] = $v; } public function offsetUnset( $k ): void { unset( $this->p[ $k ] ); } }' );
		}
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'get_userdata' )->justReturn( (object) array( 'ID' => 7 ) );
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_super_admin' )->justReturn( false );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function a_person_from_another_site_is_not_changed(): void {
		Functions\when( 'is_user_member_of_blog' )->justReturn( false );
		Functions\expect( 'update_user_meta' )->never();
		Functions\expect( 'delete_user_meta' )->never();
		$request = new \WP_REST_Request();
		$request->set_param( 'id', 7 );
		$request->set_param( 'excluded', true );

		$out = ( new MembersController() )->set_excluded( $request );

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'rest_user_invalid', $out->get_error_code() );
	}
}
