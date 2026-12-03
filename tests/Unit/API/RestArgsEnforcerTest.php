<?php
/**
 * Every declared limit on our REST args is enforced (1.7.1), e.g. a level's min_points of -5 is refused.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\API;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\API\RestArgsEnforcer;

#[CoversClass( RestArgsEnforcer::class )]
class RestArgsEnforcerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function a_limited_arg_gets_the_validator_and_others_are_left_alone(): void {
		$own = static fn() => true;
		$out = RestArgsEnforcer::enforce(
			array(
				'/wb-gamification/v1/levels/(?P<id>\d+)' => array(
					array(
						'args' => array(
							'min_points' => array( 'type' => 'integer', 'minimum' => 0 ),
							'name'       => array( 'type' => 'string' ),
							'icon_url'   => array( 'type' => 'string', 'format' => 'uri', 'validate_callback' => $own ),
						),
					),
				),
				'/other/v1/thing' => array( array( 'args' => array( 'n' => array( 'type' => 'integer', 'minimum' => 0 ) ) ) ),
			)
		);
		$args = $out['/wb-gamification/v1/levels/(?P<id>\d+)'][0]['args'];
		$this->assertSame( array( RestArgsEnforcer::class, 'validate' ), $args['min_points']['validate_callback'] );
		$this->assertArrayNotHasKey( 'validate_callback', $args['name'] );
		$this->assertSame( $own, $args['icon_url']['validate_callback'] );
		$this->assertArrayNotHasKey( 'validate_callback', $out['/other/v1/thing'][0]['args']['n'] );
	}

	#[Test]
	public function a_negative_min_points_is_held_to_the_schema_and_a_blank_one_is_not(): void {
		$refused = new \stdClass();
		Functions\expect( 'rest_validate_request_arg' )->once()->with( -5, 'req', 'min_points' )->andReturn( $refused );
		$this->assertSame( $refused, RestArgsEnforcer::validate( -5, 'req', 'min_points' ) );
		$this->assertTrue( RestArgsEnforcer::validate( null, 'req', 'min_points' ) );
	}
}
