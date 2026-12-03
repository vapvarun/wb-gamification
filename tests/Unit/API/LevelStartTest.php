<?php
/**
 * Exactly one level starts at 0 points (Basecamp 10570384111).
 *
 * Moving the starting level off 0 left members with no level and could not be undone, because
 * setting it back to 0 was refused as "a second starting level".
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\API;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\API\LevelsController;

#[CoversNothing]
class LevelStartTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		require_once dirname( __DIR__ ) . '/Engine/Stubs/RestControllerStub.php';
		require_once dirname( __DIR__ ) . '/Engine/Stubs/WPErrorStub.php';
		Functions\when( '__' )->returnArg();
		Functions\when( 'apply_filters' )->returnArg( 2 );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Run update_item on a level.
	 *
	 * @param int $current_min    The level's points now.
	 * @param int $new_min        Points asked for.
	 * @param int $others_at_zero Other levels at 0.
	 * @return string Error code, or '' when the change is allowed.
	 */
	private function update( int $current_min, int $new_min, int $others_at_zero ): string {
		$GLOBALS['wpdb'] = new class( $current_min, $others_at_zero ) {
			public string $prefix = 'wp_';
			public function __construct( private int $min, private int $zero ) {}
			public function prepare( $sql, ...$args ) {
				return $sql;
			}
			public function get_row( $sql, $output = null ) {
				return array( 'id' => 1, 'name' => 'Newcomer', 'min_points' => $this->min );
			}
			public function get_var( $sql ) {
				return $this->zero;
			}
			public function update( ...$args ) {
				throw new \RuntimeException( 'allowed' ); // Reaching the write means the change was accepted.
			}
		};
		$request = new class( $new_min ) {
			public function __construct( private int $min ) {}
			public function get_param( $key ) {
				return array( 'id' => 1, 'min_points' => $this->min )[ $key ] ?? null;
			}
		};
		try {
			$result = ( new LevelsController() )->update_item( $request );
		} catch ( \RuntimeException $e ) {
			return '';
		}
		return $result instanceof \WP_Error ? $result->get_error_code() : '';
	}

	#[Test]
	public function the_only_starting_level_cannot_leave_0(): void {
		$this->assertSame( 'wb_gam_level_start_moved', $this->update( 0, 100, 0 ) );
	}

	#[Test]
	public function a_site_left_with_no_level_at_0_can_put_one_back(): void {
		$this->assertSame( '', $this->update( 100, 0, 0 ) );
	}

	#[Test]
	public function a_second_level_at_0_is_still_refused(): void {
		$this->assertSame( 'wb_gam_level_second_start', $this->update( 50, 0, 1 ) );
	}
}
