<?php
/**
 * Setting one role's gamification permissions leaves the other roles alone.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\API;

use Brain\Monkey;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use WBGam\API\CapabilitiesController;

/**
 * @covers \WBGam\API\CapabilitiesController
 */
class RolePermissionsUpdateTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		require_once dirname( __DIR__ ) . '/Engine/Stubs/RestControllerStub.php';
		if ( ! class_exists( 'WP_REST_Response' ) ) {
			eval( 'class WP_REST_Response { public function __construct( public $data = null, public $status = 200 ) {} public function get_data() { return $this->data; } public function get_status() { return $this->status; } public function header( $key, $value ) {} }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test double for a core class.
		}
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_a_role_left_out_keeps_its_permissions(): void {
		$role  = static fn( array $caps ) => new class( $caps ) {
			public function __construct( public array $caps ) {}
			public function has_cap( $cap ) {
				return in_array( $cap, $this->caps, true );
			}
			public function add_cap( $cap ) {
				$this->caps[] = $cap;
			}
			public function remove_cap( $cap ) {
				$this->caps = array_values( array_diff( $this->caps, array( $cap ) ) );
			}
		};
		$roles = array(
			'editor'     => $role( array() ),
			'author'     => $role( array( 'wb_gam_award_manual' ) ),
			'subscriber' => $role( array( 'wb_gam_award_manual' ) ),
		);
		Monkey\Functions\when( 'wp_roles' )->justReturn(
			new class( array_combine( array_keys( $roles ), array_keys( $roles ) ) ) {
				public function __construct( private array $names ) {}
				public function get_names() {
					return $this->names;
				}
			}
		);
		Monkey\Functions\when( 'get_role' )->alias( static fn( $slug ) => $roles[ $slug ] ?? null );
		Monkey\Functions\when( 'sanitize_key' )->returnArg( 1 );
		Monkey\Functions\when( 'wp_list_pluck' )->alias( static fn( $rows, $field ) => array_map( static fn( $row ) => $row[ $field ], $rows ) );

		$request = \Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_param' )->with( 'roles' )->andReturn(
			array(
				'editor'     => array( 'wb_gam_award_manual' ),
				'subscriber' => array(),
			)
		);
		( new CapabilitiesController() )->update_role_caps( $request );

		$this->assertSame( array( 'wb_gam_award_manual' ), $roles['editor']->caps );
		$this->assertSame( array( 'wb_gam_award_manual' ), $roles['author']->caps, 'Left out: unchanged.' );
		$this->assertSame( array(), $roles['subscriber']->caps, 'An empty list takes them away.' );
	}
}
