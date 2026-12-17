<?php
/**
 * Tests for settings import guards (1.5.3).
 *
 * Locks the import contract: only a genuine WB Gamification export is applied,
 * only wb_gam_ keys are written, and runtime/schema keys are never imported
 * even if present in the file.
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
use WBGam\Engine\SettingsIO;

#[CoversClass( \WBGam\Engine\SettingsIO::class )]
#[CoversMethod( \WBGam\Engine\SettingsIO::class, 'import' )]
class SettingsIOTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Option names that update_option() was called with this test.
	 *
	 * @var string[]
	 */
	private array $written = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->written = array();
		Functions\when( 'update_option' )->alias(
			function ( $name ) {
				$this->written[] = $name;
				return true;
			}
		);
		// PointsEngine::flush_exclusion_cache() is called at the end of import().
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'get_users' )->justReturn( array() );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function rejects_a_foreign_document(): void {
		$res = SettingsIO::import( array( 'plugin' => 'something-else', 'options' => array( 'wb_gam_x' => 1 ) ) );
		$this->assertFalse( $res['ok'] );
		$this->assertSame( 0, $res['applied'] );
		$this->assertEmpty( $this->written );
	}

	#[Test]
	public function rejects_a_document_without_options(): void {
		$res = SettingsIO::import( array( 'plugin' => 'wb-gamification' ) );
		$this->assertFalse( $res['ok'] );
	}

	#[Test]
	public function applies_wb_gam_settings_and_skips_runtime_plus_foreign_keys(): void {
		$res = SettingsIO::import(
			array(
				'plugin'  => 'wb-gamification',
				'options' => array(
					'wb_gam_points_bp_activity_update' => 25,   // applied
					'wb_gam_excluded_roles'            => array( 'administrator' ), // applied
					'wb_gam_db_version'                => '9.9', // skipped (runtime)
					'wb_gam_feature_point_types_v'     => 3,     // skipped (schema gate)
					'some_other_plugin_option'         => 'x',   // skipped (foreign prefix)
				),
			)
		);

		$this->assertTrue( $res['ok'] );
		$this->assertSame( 2, $res['applied'] );
		$this->assertSame( 3, $res['skipped'] );
		$this->assertContains( 'wb_gam_points_bp_activity_update', $this->written );
		$this->assertContains( 'wb_gam_excluded_roles', $this->written );
		$this->assertNotContains( 'wb_gam_db_version', $this->written );
		$this->assertNotContains( 'wb_gam_feature_point_types_v', $this->written );
		$this->assertNotContains( 'some_other_plugin_option', $this->written );
	}

	/**
	 * Secrets, consent and per-site bookkeeping must never travel in a settings file.
	 */
	private const NOT_PORTABLE = array(
		'wb_gam_license_key',
		'wb_gam_license_key_allow_tracking',
		'wb_gam_some_addon_secret',
		'wb_gam_some_addon_api_key',
		'wb_gam_some_addon_token',
		'wb_gam_weekly_slots',
		'wb_gam_credential_expiry_last_run',
		'wb_gam_object_awards_since',
		'wb_gam_tenure_seeded',
		'wb_gam_caps_version',
		'wb_gam_migrated_stock_null_unlimited',
		'wb_gam_give_goal_reached_7',
		'wb_gam_backfill_first_post',
		'wb_gam_pending_setup_redirect',
		'wb_gam_hub_page_id',
	);

	#[Test]
	public function export_leaves_out_secrets_and_site_bookkeeping(): void {
		$rows = array_map(
			static fn( $name ) => array( 'option_name' => $name, 'option_value' => 'x' ),
			array_merge( self::NOT_PORTABLE, array( 'wb_gam_toast_position' ) )
		);

		$GLOBALS['wpdb'] = \Mockery::mock();
		$GLOBALS['wpdb']->options = 'wp_options';
		$GLOBALS['wpdb']->shouldReceive( 'get_results' )->andReturn( $rows );
		Functions\when( 'maybe_unserialize' )->returnArg();

		$this->assertSame( array( 'wb_gam_toast_position' ), array_keys( SettingsIO::export()['options'] ) );
		unset( $GLOBALS['wpdb'] );
	}

	#[Test]
	public function import_never_writes_secrets_or_site_bookkeeping(): void {
		$res = SettingsIO::import(
			array(
				'plugin'  => 'wb-gamification',
				'options' => array_fill_keys( self::NOT_PORTABLE, 'from-another-site' ),
			)
		);

		$this->assertSame( 0, $res['applied'] );
		$this->assertEmpty( $this->written );
	}
}
