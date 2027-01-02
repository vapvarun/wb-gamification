<?php
/**
 * The Hub's "N ways to earn" and the guide behind it read one list: Registry::ways_to_earn().
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\Registry;

#[CoversClass( Registry::class )]
class RegistryWaysToEarnTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, $args ) );
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'get_option' )->alias(
			static fn( $name, $fallback = false ) => array(
				'wb_gam_enabled_ways_off'  => false,
				'wb_gam_points_ways_zero'  => 0,
			)[ $name ] ?? $fallback
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_only_what_a_member_can_earn_with_now_each_once(): void {
		foreach (
			array(
				'ways_on'      => array(),
				'ways_same'    => array( 'label' => 'ways_on' ),
				'ways_off'     => array(),
				'ways_zero'    => array(),
				'ways_penalty' => array( 'penalty' => true ),
			) as $id => $extra
		) {
			Registry::register_action(
				$extra + array(
					'id'             => $id,
					'label'          => $id,
					'hook'           => 'ways_to_earn_test_' . $id,
					'user_callback'  => static fn() => 1,
					'default_points' => 5,
				)
			);
		}
		$ours = array_filter( array_keys( Registry::ways_to_earn() ), static fn( $id ) => str_starts_with( $id, 'ways_' ) );
		$this->assertSame( array( 'ways_on' ), array_values( $ours ) );
	}
}
