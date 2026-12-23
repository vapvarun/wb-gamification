<?php
/**
 * Settings change together or not at all, and a change that deletes history asks first.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Services;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\API\AdminController;
use WBGam\Services\SettingsService;

#[CoversNothing]
class SettingsServiceTest extends TestCase {

	/** @var array<string, mixed> */
	private array $options = array();

	/** @var int Writes made. */
	private int $writes = 0;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		require_once dirname( __DIR__ ) . '/Engine/Stubs/RestControllerStub.php';
		require_once dirname( __DIR__ ) . '/Engine/Stubs/WPErrorStub.php';
		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				++$this->writes;
				return true;
			}
		);
		foreach ( array( '__', 'sanitize_text_field', 'sanitize_textarea_field', 'wp_html_excerpt', 'admin_url' ) as $same ) {
			Functions\when( $same )->returnArg( 1 );
		}
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'is_wp_error' )->alias( static fn( $v ): bool => $v instanceof \WP_Error );
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults = array() ) => array_merge( $defaults, (array) $args ) );
		Functions\when( 'get_bloginfo' )->justReturn( 'Site' );
		Functions\when( 'wp_roles' )->justReturn(
			new class() {
				public function get_names(): array {
					return array( 'editor' => 'Editor' );
				}
			}
		);
		// Core's own rules for the two types.
		Functions\when( 'rest_is_integer' )->alias( static fn( $v ): bool => is_numeric( $v ) && round( (float) $v ) === (float) $v );
		Functions\when( 'rest_is_boolean' )->alias( static fn( $v ): bool => is_bool( $v ) || in_array( $v, array( 0, 1, '0', '1', 'true', 'false' ), true ) );
		Functions\when( 'rest_sanitize_boolean' )->alias( static fn( $v ): bool => is_string( $v ) ? ! in_array( strtolower( $v ), array( '', '0', 'false' ), true ) : (bool) $v );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function one_and_zero_are_numbers_for_a_number(): void {
		$answer = SettingsService::update( array( 'wb_gam_kudos_daily_limit' => 1, 'wb_gam_kudos_giver_points' => 0 ) );
		$this->assertIsArray( $answer );
		$this->assertSame( array( 1, 0 ), array( $this->options['wb_gam_kudos_daily_limit'], $this->options['wb_gam_kudos_giver_points'] ) );
	}

	/** Core casts a value to the first type that fits, so 1 would arrive as true with boolean first. */
	#[Test]
	public function the_route_does_not_offer_boolean_before_integer(): void {
		$types = AdminController::update_args()['settings']['additionalProperties']['type'];
		$this->assertLessThan( array_search( 'boolean', $types, true ), array_search( 'integer', $types, true ) );
	}

	#[Test]
	public function one_wrong_value_changes_nothing(): void {
		foreach ( array( array( 'wb_gam_kudos_daily_limit' => 1000 ), array( 'wb_gam_nudge_email' => 'maybe' ), array( 'wb_gam_nothing' => 1 ), array( 'wb_gam_excluded_roles' => array( 'king' ) ) ) as $bad ) {
			$answer = SettingsService::update( array( 'wb_gam_kudos_giver_points' => 9 ) + $bad, false, true );
			$this->assertInstanceOf( \WP_Error::class, $answer, (string) key( $bad ) );
		}
		$this->assertSame( 0, $this->writes );
	}

	#[Test]
	public function a_dry_run_reports_and_writes_nothing(): void {
		$answer = SettingsService::update( array( 'wb_gam_kudos_daily_limit' => 9 ), true );
		$this->assertSame( array( 5, 9, true ), array( $answer['settings'][0]['old'], $answer['settings'][0]['new'], $answer['settings'][0]['changed'] ) );
		$this->assertSame( 0, $this->writes );
	}

	#[Test]
	public function deleting_history_or_expiring_points_needs_the_owner(): void {
		foreach ( array( 'wb_gam_log_retention_months' => 6, 'wb_gam_events_retention_months' => 6, 'wb_gam_points_decay_enabled' => true ) as $id => $value ) {
			$this->assertInstanceOf( \WP_Error::class, SettingsService::update( array( $id => $value ) ), $id );
			$this->assertSame( 0, $this->writes, $id );
		}
		// Keeping it longer deletes nothing.
		$this->assertIsArray( SettingsService::update( array( 'wb_gam_events_retention_months' => 24 ) ) );
		$this->assertIsArray( SettingsService::update( array( 'wb_gam_points_decay_enabled' => true ), false, true ) );
	}

	#[Test]
	public function a_form_turns_an_unticked_box_off_and_keeps_numbers_in_range(): void {
		$this->options = array( 'wb_gam_points_decay_enabled' => 1, 'wb_gam_points_decay_days' => 90 );
		$this->assertSame( array(), SettingsService::save_form( 'points', array( 'wb_gam_events_retention_months' => '999' ) ) );
		$this->assertSame( array( 0, 60, 90 ), array( $this->options['wb_gam_points_decay_enabled'], $this->options['wb_gam_events_retention_months'], $this->options['wb_gam_points_decay_days'] ) );
	}

	/** The demo content names only badges and people it brings itself. */
	#[Test]
	public function demo_content_is_complete(): void {
		$demo = require dirname( __DIR__, 3 ) . '/content/demo/en.php';
		foreach ( array( 'people', 'badges', 'kudos', 'challenges' ) as $kind ) {
			$this->assertNotEmpty( $demo[ $kind ], $kind );
		}
		foreach ( $demo['badges'] as $badge ) {
			$this->assertFileExists( dirname( __DIR__, 3 ) . '/assets/badges/' . $badge['image'] );
		}
	}

	#[Test]
	public function points_that_expire_sooner_or_more_of_them_ask_first(): void {
		$this->options = array( 'wb_gam_points_decay_enabled' => 1, 'wb_gam_points_decay_days' => 365, 'wb_gam_points_decay_percent' => 10 );
		$asks          = static fn( array $values ): bool => SettingsService::update( $values ) instanceof \WP_Error;

		$this->assertTrue( $asks( array( 'wb_gam_points_decay_days' => 1 ) ) );
		$this->assertTrue( $asks( array( 'wb_gam_points_decay_percent' => 100 ) ) );
		$this->assertSame( 0, $this->writes );
		$this->assertFalse( $asks( array( 'wb_gam_points_decay_days' => 400, 'wb_gam_points_decay_percent' => 5 ) ) );

		$this->options['wb_gam_points_decay_enabled'] = 0;
		$this->assertFalse( $asks( array( 'wb_gam_points_decay_days' => 1 ) ), 'Nothing expires while it is off; turning it on asks.' );
	}
}
