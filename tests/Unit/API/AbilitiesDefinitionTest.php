<?php
/**
 * Every ability can be called (1.7.1, cards 10550216655 and 10550216563).
 *
 * read-member-badges and read-member-streak named a {id} route with no id input, so they always
 * called /members//badges. A route placeholder must come from the input or from "me".
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\API;

use Brain\Monkey;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use WBGam\API\AbilitiesRegistration;

class AbilitiesDefinitionTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const OWNER_CAPS = array( 'wb_gam_award_manual', 'wb_gam_manage_badges', 'wb_gam_manage_rules', 'wb_gam_manage_challenges' );

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Monkey\Functions\when( 'rest_url' )->alias( static fn( $p = '' ) => 'https://example.test/wp-json/' . ltrim( (string) $p, '/' ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_every_route_placeholder_has_an_input_or_defaults_to_me(): void {
		foreach ( AbilitiesRegistration::get_abilities() as $id => $ability ) {
			preg_match_all( '/\{([a-z_]+)\}/', (string) $ability['endpoint'], $m );
			foreach ( $m[1] as $placeholder ) {
				$declared = isset( $ability['parameters'][ $placeholder ] );
				$me       = 'id' === $placeholder && ! empty( $ability['me_default'] );
				$this->assertTrue( $declared || $me, "$id: {$placeholder} has no input" );
			}
		}
	}

	public function test_member_and_owner_outcomes_are_registered(): void {
		$ids = array_keys( AbilitiesRegistration::get_abilities() );
		foreach ( array( 'read-member-points', 'read-member-level', 'read-member-history', 'read-my-rank', 'read-my-kudos', 'manage-my-visibility', 'list-rewards', 'redeem-reward', 'read-my-redemptions', 'read-levels', 'set-action', 'deduct-points', 'award-badge', 'create-challenge', 'end-challenge' ) as $name ) {
			$this->assertContains( "wb-gamification/$name", $ids );
		}
	}

	public function test_spending_and_taking_points_are_marked_destructive(): void {
		$all = AbilitiesRegistration::get_abilities();
		foreach ( array( 'redeem-reward', 'deduct-points' ) as $name ) {
			$this->assertTrue( $all[ "wb-gamification/$name" ]['annotations']['destructive'] ?? false, $name );
		}
		$this->assertSame( -1, $all['wb-gamification/deduct-points']['parameters']['points']['maximum'] );
		// The route keeps `note` in the ledger; its `reason` is only the award toast (card 10550216563).
		$this->assertTrue( $all['wb-gamification/deduct-points']['parameters']['note']['required'] );
		$this->assertArrayNotHasKey( 'reason', $all['wb-gamification/deduct-points']['parameters'] );
	}

	public function test_hand_awards_use_the_hand_award_route_and_keep_a_note(): void {
		$all = AbilitiesRegistration::get_abilities();
		foreach ( array( 'award-points', 'deduct-points' ) as $name ) {
			$this->assertStringEndsWith( '/points/award', $all[ "wb-gamification/$name" ]['endpoint'], $name );
			$this->assertArrayHasKey( 'note', $all[ "wb-gamification/$name" ]['parameters'], $name );
		}
		$this->assertSame( 1, $all['wb-gamification/award-points']['parameters']['points']['minimum'] );
	}

	public function test_owner_abilities_check_the_plugin_capability_their_route_checks(): void {
		$expect = array(
			'award-points'     => 'wb_gam_award_manual',
			'deduct-points'    => 'wb_gam_award_manual',
			'manage-badges'    => 'wb_gam_manage_badges',
			'award-badge'      => 'wb_gam_manage_badges',
			'set-action'       => 'wb_gam_manage_rules',
			'create-challenge' => 'wb_gam_manage_challenges',
			'end-challenge'    => 'wb_gam_manage_challenges',
		);
		$all = AbilitiesRegistration::get_abilities();
		foreach ( $expect as $name => $cap ) {
			$this->assertSame( "cap:$cap", $all[ "wb-gamification/$name" ]['auth'], $name );
			$this->assertContains( $cap, self::OWNER_CAPS );
		}
	}

	public function test_a_call_with_no_input_is_accepted_when_nothing_is_required(): void {
		$make = new \ReflectionMethod( AbilitiesRegistration::class, 'make_input_schema' );
		$all  = AbilitiesRegistration::get_abilities();
		$this->assertSame( array(), $make->invoke( null, $all['wb-gamification/read-levels'] )['default'] ?? null );
		$this->assertArrayNotHasKey( 'default', $make->invoke( null, $all['wb-gamification/deduct-points'] ) );
	}
}
