<?php
/**
 * Tests for optional-module toggles (1.5.3).
 *
 * Locks the default-on, explicit-'0'-off semantics + the filter override.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\ModuleToggles;

#[CoversClass( \WBGam\Engine\ModuleToggles::class )]
#[CoversMethod( \WBGam\Engine\ModuleToggles::class, 'enabled' )]
#[CoversMethod( \WBGam\Engine\ModuleToggles::class, 'modules' )]
class ModuleTogglesTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'apply_filters' )->returnArg( 2 );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function modules_are_enabled_by_default(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$this->assertTrue( ModuleToggles::enabled( 'kudos' ) );
		$this->assertTrue( ModuleToggles::enabled( 'redemption' ) );
	}

	#[Test]
	public function an_explicit_zero_disables_only_that_module(): void {
		Functions\when( 'get_option' )->justReturn( array( 'redemption' => '0' ) );
		$this->assertFalse( ModuleToggles::enabled( 'redemption' ) );
		$this->assertTrue( ModuleToggles::enabled( 'kudos' ) );
	}

	#[Test]
	public function the_filter_can_force_a_module_off(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value, $slug ) {
				return ( 'wb_gam_module_enabled' === $hook && 'streaks' === $slug ) ? false : $value;
			}
		);
		$this->assertFalse( ModuleToggles::enabled( 'streaks' ) );
		$this->assertTrue( ModuleToggles::enabled( 'kudos' ) );
	}

	#[Test]
	public function the_module_map_covers_the_optional_modules(): void {
		$slugs = array_keys( ModuleToggles::modules() );
		$this->assertContains( 'kudos', $slugs );
		$this->assertContains( 'redemption', $slugs );
		$this->assertContains( 'cohort_leagues', $slugs );
	}

	#[Test]
	public function switching_leagues_on_queues_this_weeks_cohorts_even_when_the_engine_did_not_boot(): void {
		// Basecamp 10570384111: the listener lived in CohortEngine::init(), which runs only while
		// the module is already on, so switching it on queued nothing until Monday.
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'wp_parse_args' )->alias( static fn( $a, $b ) => array_merge( $b, (array) $a ) );
		Functions\when( 'current_time' )->justReturn( 1764720000 );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
		Functions\expect( 'as_enqueue_async_action' )->once()->with( 'wb_gam_cohort_assign', array(), 'wb-gamification' );
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public function prepare( $sql, ...$args ) {
				return $sql;
			}
			public function get_var( $sql ) {
				return null; // No cohorts formed this week yet.
			}
		};

		\WBGam\Engine\CohortEngine::on_module_toggled( 'cohort_leagues', true );
		unset( $GLOBALS['wpdb'] );
	}

	#[Test]
	public function every_switch_fires_the_module_toggled_action_and_the_league_listener_is_always_hooked(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'wp_parse_args' )->alias( static fn( $a, $b ) => array_merge( $b, (array) $a ) );
		\Brain\Monkey\Actions\expectDone( 'wb_gam_module_toggled' )->once()->with( 'cohort_leagues', true );
		ModuleToggles::set( 'cohort_leagues', true );

		// Hooked in the always-loaded bootstrap, not inside the league engine's own boot,
		// which runs only while its module is on and so would miss the switch-on itself.
		$boot = (string) file_get_contents( dirname( __DIR__, 3 ) . '/wb-gamification.php' );
		$this->assertStringContainsString( "add_action( 'wb_gam_module_toggled', array( \\WBGam\\Engine\\CohortEngine::class, 'on_module_toggled' ), 10, 2 )", $boot );
	}
}
