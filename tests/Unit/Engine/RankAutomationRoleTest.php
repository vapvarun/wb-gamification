<?php
/**
 * A rank rule never hands out a privileged role when it runs, even one saved before the
 * save-time check existed (Basecamp 10570384111).
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\RankAutomation;

#[CoversClass( RankAutomation::class )]
class RankAutomationRoleTest extends TestCase {

	private object $user;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$roles = new class() {
			public array $role_names = array( 'administrator' => 'Administrator', 'contributor' => 'Contributor', 'points_clerk' => 'Points clerk' );
			public array $role_objects;
			public function __construct() {
				$caps = array(
					'administrator' => array( 'manage_options' => true ),
					'contributor'   => array( 'edit_posts' => true ),
					'points_clerk'  => array( 'wb_gam_award_manual' => true ),
				);
				$this->role_objects = array_map( static fn( $c ) => (object) array( 'capabilities' => $c ), $caps );
			}
		};
		Functions\when( 'wp_roles' )->justReturn( $roles );
		Functions\when( 'translate_user_role' )->returnArg( 1 );
		$this->user = new class() {
			public array $roles = array( 'subscriber' );
			public array $added = array();
			public function add_role( string $role ): void {
				$this->added[] = $role;
			}
		};
		Functions\when( 'get_userdata' )->justReturn( $this->user );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function run_role_action( string $role ): void {
		$m = new \ReflectionMethod( RankAutomation::class, 'action_change_wp_role' );
		$m->invoke( null, 5, $role );
	}

	#[Test]
	public function an_ordinary_role_is_added(): void {
		$this->run_role_action( 'contributor' );
		$this->assertSame( array( 'contributor' ), $this->user->added );
	}

	#[Test]
	public function administrator_and_a_plugin_staff_role_are_never_added(): void {
		$this->run_role_action( 'administrator' );
		$this->run_role_action( 'points_clerk' );
		$this->assertSame( array(), $this->user->added );
	}
}
