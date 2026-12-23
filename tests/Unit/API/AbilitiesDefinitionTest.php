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
		foreach ( array( 'read-member-points', 'read-member-level', 'read-member-history', 'read-my-rank', 'read-my-kudos', 'manage-my-visibility', 'list-rewards', 'redeem-reward', 'read-my-redemptions', 'read-levels', 'set-action', 'create-badge', 'update-badge', 'delete-badge', 'list-api-keys', 'create-api-key', 'revoke-api-key', 'delete-api-key', 'read-my-visibility', 'set-my-visibility', 'change-action', 'reset-action', 'deduct-points', 'award-badge', 'create-challenge', 'end-challenge', 'describe', 'get-settings', 'update-settings', 'get-setup-state', 'run-setup', 'get-demo-state', 'seed-demo', 'remove-demo', 'launch', 'export-settings', 'import-settings' ) as $name ) {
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

	/** Every row: administrators only, four annotations, both schemas, and a "yes" before anything destructive. */
	public function test_every_ability_follows_the_rules(): void {
		$admin = false;
		$cap   = '';
		Monkey\Functions\when( 'current_user_can' )->alias(
			static function ( $asked ) use ( &$admin, &$cap ): bool {
				$cap = $asked;
				return $admin;
			}
		);
		foreach ( AbilitiesRegistration::get_abilities() as $id => $ability ) {
			$args  = AbilitiesRegistration::ability_args( $id, $ability );
			$admin = false;
			$this->assertFalse( $args['permission_callback'](), "$id: refused to everybody else" );
			$admin = true;
			$this->assertTrue( $args['permission_callback'](), $id );
			$this->assertSame( 'manage_options', $cap, $id );

			$notes = $args['meta']['annotations'];
			$this->assertSame( array( 'readonly', 'destructive', 'idempotent', 'open_world' ), array_keys( $notes ), $id );
			$this->assertContainsOnlyBool( $notes, $id );
			$this->assertSame( array( 'GET' ) === $ability['methods'], $notes['readonly'], $id );

			$this->assertFalse( $args['input_schema']['additionalProperties'], $id );
			$this->assertSame( 'object', $args['output_schema']['type'], $id );
			$this->assertNotEmpty( $args['output_schema']['properties'], $id );
			$this->assertSame( $notes['destructive'], in_array( 'confirm', $args['input_schema']['required'] ?? array(), true ), "$id: confirm" );
		}
	}

	public function test_abilities_that_return_a_key_are_not_offered_to_ai_tools(): void {
		$hidden = array();
		foreach ( AbilitiesRegistration::get_abilities() as $id => $ability ) {
			if ( ! AbilitiesRegistration::ability_args( $id, $ability )['meta']['public'] ) {
				$hidden[] = $id;
			}
		}
		$this->assertSame( array( 'wb-gamification/create-api-key', 'wb-gamification/manage-api-keys' ), $hidden );
	}

	public function test_a_call_with_no_input_is_accepted_when_nothing_is_required(): void {
		$make = new \ReflectionMethod( AbilitiesRegistration::class, 'make_input_schema' );
		$all  = AbilitiesRegistration::get_abilities();
		$this->assertSame( array(), $make->invoke( null, $all['wb-gamification/read-levels'] )['default'] ?? null );
		$this->assertArrayNotHasKey( 'default', $make->invoke( null, $all['wb-gamification/deduct-points'] ) );
	}

	/**
	 * The one HTTP verb core's run controller accepts, from an ability's annotations.
	 *
	 * @param array<string, mixed> $ability Definition.
	 */
	private function core_verb( array $ability ): string {
		$notes = $ability['annotations'];
		if ( $notes['readonly'] ) {
			return 'GET';
		}
		return $notes['destructive'] && $notes['idempotent'] ? 'DELETE' : 'POST';
	}

	/**
	 * A client picks the verb from the annotations, so they must name the verb the effect needs
	 * (card 10574883156: end-challenge advertised DELETE and core refused it).
	 */
	public function test_each_single_verb_ability_is_run_with_the_verb_of_its_effect(): void {
		$aliases = array( 'manage-badges', 'manage-api-keys', 'manage-my-visibility', 'set-action' );
		foreach ( AbilitiesRegistration::get_abilities() as $id => $ability ) {
			if ( in_array( substr( $id, strlen( 'wb-gamification/' ) ), $aliases, true ) ) {
				continue;
			}
			$this->assertCount( 1, $ability['methods'], "$id: one ability, one verb" );
			if ( 'DELETE' === $ability['methods'][0] ) {
				$this->assertSame( 'DELETE', $this->core_verb( $ability ), $id );
			}
		}
	}

	public function test_the_old_ids_keep_the_verb_that_works_today(): void {
		$all    = AbilitiesRegistration::get_abilities();
		$expect = array(
			'manage-badges'        => 'POST',
			'manage-api-keys'      => 'POST',
			'manage-my-visibility' => 'POST',
			'set-action'           => 'DELETE',
		);
		foreach ( $expect as $name => $verb ) {
			$this->assertSame( $verb, $this->core_verb( $all[ "wb-gamification/$name" ] ), $name );
			$this->assertStringContainsString( 'Deprecated', $all[ "wb-gamification/$name" ]['description'], $name );
		}
	}

	public function test_changing_and_removing_point_at_one_record(): void {
		$all    = AbilitiesRegistration::get_abilities();
		$expect = array(
			'update-badge'   => '/badges/{id}',
			'delete-badge'   => '/badges/{id}',
			'revoke-api-key' => '/api-keys/{id}/revoke',
			'delete-api-key' => '/api-keys/{id}',
		);
		foreach ( $expect as $name => $path ) {
			$ability = $all[ "wb-gamification/$name" ];
			$this->assertStringEndsWith( $path, $ability['endpoint'], $name );
			$this->assertTrue( $ability['parameters']['id']['required'], $name );
		}
	}
}
