<?php
/**
 * Importing history can mint points, so it needs the cap that awards points (1.7.2).
 *
 * Before: any holder of `wb_gam_manage_members` (a roster/moderation role) could POST
 * /events/import with `metadata: { _import: 1, points: 99999 }` and pay out anything. Now the route
 * needs `wb_gam_award_manual` (or an administrator), and request metadata can never carry the
 * engine's own control keys.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\API;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\API\EventsController;

/**
 * Pins the import capability and the metadata that clients may send.
 */
class EventsImportAccessTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		require_once dirname( __DIR__ ) . '/Engine/Stubs/RestControllerStub.php';
		require_once dirname( __DIR__ ) . '/Engine/Stubs/WPErrorStub.php';
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ) );
		Functions\when( 'sanitize_text_field' )->returnArg( 1 );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Grant exactly these caps to the current user.
	 *
	 * @param string[] $caps Caps held.
	 */
	private function grant( array $caps ): void {
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => in_array( $cap, $caps, true ) );
	}

	#[Test]
	public function a_manage_members_role_cannot_import(): void {
		$this->grant( array( 'wb_gam_manage_members' ) );
		$out = ( new EventsController() )->import_permissions_check( null );
		$this->assertInstanceOf( \WP_Error::class, $out );
	}

	#[Test]
	public function award_manual_and_administrators_can_import(): void {
		$this->grant( array( 'wb_gam_award_manual' ) );
		$this->assertTrue( ( new EventsController() )->import_permissions_check( null ) );

		$this->grant( array( 'manage_options' ) );
		$this->assertTrue( ( new EventsController() )->import_permissions_check( null ) );
	}

	#[Test]
	public function request_metadata_cannot_carry_engine_control_keys(): void {
		$clean = ( new EventsController() )->sanitize_metadata(
			array(
				'_import'         => 1,
				'_dynamic_points' => 99999,
				'_site_id'        => 'x',
				'points'          => 99999,
				'point_type'      => 'gems',
				'order_total'     => 42,
				'note'            => 'hello',
			)
		);

		$this->assertSame( array( 'order_total' => 42, 'note' => 'hello' ), $clean );
	}

	#[Test]
	public function an_import_cannot_pass_rows_off_as_demo_content(): void {
		foreach ( array( 'wbgam-demo:challenge:0:0', 'WBGAM-demo:kudos:1' ) as $key ) {
			$out = ( new EventsController() )->import_items( array( 'events' => array( array( 'action_id' => 'x', 'user_id' => 1, 'object_id' => 7, 'source_key' => $key ) ) ) );
			$this->assertInstanceOf( \WP_Error::class, $out );
			$this->assertSame( 'rest_reserved_source_key', $out->get_error_code() );
		}
	}

	#[Test]
	public function giving_kudos_as_someone_else_needs_the_points_capability(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$request = new class() {
			public function get_param( string $key ): ?int {
				return 'user_id' === $key ? 9 : null;
			}
		};
		$kudos = new \WBGam\API\KudosController();

		$this->grant( array( 'wb_gam_manage_members' ) );
		$this->assertInstanceOf( \WP_Error::class, $kudos->create_item_permissions_check( $request ) );

		$this->grant( array( 'wb_gam_award_manual' ) );
		$this->assertTrue( $kudos->create_item_permissions_check( $request ) );
	}
}
