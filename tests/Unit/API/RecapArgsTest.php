<?php
/**
 * A recap request without a year is answered for last year, not refused.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\API;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\API\RecapController;

#[CoversNothing]
class RecapArgsTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		require_once __DIR__ . '/../Engine/Stubs/RestControllerStub.php';
		if ( ! class_exists( 'WP_REST_Server' ) ) {
			eval( 'class WP_REST_Server { const READABLE = "GET"; const CREATABLE = "POST"; const EDITABLE = "POST, PUT, PATCH"; const DELETABLE = "DELETE"; const ALLMETHODS = "GET, POST, PUT, PATCH, DELETE"; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test double for a core class.
		}
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function no_default_breaks_its_own_limits(): void {
		$args = array();
		Functions\when( 'register_rest_route' )->alias(
			static function ( $ns, $route, $handlers ) use ( &$args ) {
				$args += $handlers[0]['args'];
			}
		);

		( new RecapController() )->register_routes();

		// WordPress validates a default like any input: 0 under a minimum of 2020 was a 400.
		foreach ( $args as $name => $arg ) {
			if ( isset( $arg['default'], $arg['minimum'] ) ) {
				$this->assertGreaterThanOrEqual( $arg['minimum'], $arg['default'], $name );
			}
		}
		$this->assertArrayHasKey( 'year', $args );
	}
}
