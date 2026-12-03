<?php
/**
 * One limit for a manual award or deduction, on every entry point (Basecamp 10570510377).
 *
 * The Award Points screen said ±10,000 while the REST route accepted ±100,000. Every entry
 * point now declares PointsEngine::MAX_MANUAL_POINTS; RestArgsEnforcer (its own test) refuses
 * a value past a declared limit, so 10,001 is refused wherever this limit is declared.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\API;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\API\AbilitiesRegistration;
use WBGam\Engine\PointsEngine;

#[CoversNothing]
class ManualPointsLimitTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		require_once dirname( __DIR__ ) . '/Engine/Stubs/RestControllerStub.php';
		if ( ! class_exists( 'WP_REST_Server' ) ) {
			eval( 'class WP_REST_Server { const READABLE = "GET"; const CREATABLE = "POST"; const EDITABLE = "POST, PUT, PATCH"; const DELETABLE = "DELETE"; const ALLMETHODS = "GET, POST, PUT, PATCH, DELETE"; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test double for a core class.
		}
		Functions\when( 'rest_url' )->alias( static fn( $p = '' ) => 'https://example.test/wp-json/' . ltrim( (string) $p, '/' ) );
		Functions\when( '__' )->returnArg( 1 );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/** The `points` arg each points route registers, by route. */
	private function points_args(): array {
		$routes = array();
		Functions\when( 'register_rest_route' )->alias(
			static function ( $ns, $route, $args ) use ( &$routes ) {
				foreach ( isset( $args[0] ) ? $args : array( $args ) as $endpoint ) {
					if ( isset( $endpoint['args']['points'] ) ) {
						$routes[ $route ] = $endpoint['args']['points'];
					}
				}
				return true;
			}
		);
		( new \WBGam\API\PointsController() )->register_routes();
		return $routes;
	}

	#[Test]
	public function the_limit_is_ten_thousand(): void {
		$this->assertSame( 10000, PointsEngine::MAX_MANUAL_POINTS );
	}

	#[Test]
	public function award_and_bulk_routes_declare_the_one_limit(): void {
		$args = $this->points_args();
		$this->assertSame( -PointsEngine::MAX_MANUAL_POINTS, $args['/points/award']['minimum'] ?? null );
		$this->assertSame( PointsEngine::MAX_MANUAL_POINTS, $args['/points/award']['maximum'] ?? null );
		$this->assertSame( PointsEngine::MAX_MANUAL_POINTS, $args['/points/bulk']['maximum'] ?? null );
	}

	#[Test]
	public function both_abilities_declare_the_one_limit(): void {
		$all = AbilitiesRegistration::get_abilities();
		$this->assertSame( PointsEngine::MAX_MANUAL_POINTS, $all['wb-gamification/award-points']['parameters']['points']['maximum'] ?? null );
		$this->assertSame( -PointsEngine::MAX_MANUAL_POINTS, $all['wb-gamification/deduct-points']['parameters']['points']['minimum'] ?? null );
	}
}
