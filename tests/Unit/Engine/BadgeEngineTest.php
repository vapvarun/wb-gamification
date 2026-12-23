<?php
/**
 * Unit tests for BadgeEngine.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\BadgeEngine;

#[CoversClass( \WBGam\Engine\BadgeEngine::class )]
#[CoversMethod( \WBGam\Engine\BadgeEngine::class, 'has_badge' )]
#[CoversMethod( \WBGam\Engine\BadgeEngine::class, 'get_user_earned_badge_ids' )]
#[CoversMethod( \WBGam\Engine\BadgeEngine::class, 'award_badge' )]
#[CoversMethod( \WBGam\Engine\BadgeEngine::class, 'repair_zero_date_expiry' )]
#[CoversMethod( \WBGam\Engine\BadgeEngine::class, 'run_cron_pass' )]
class BadgeEngineTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->justReturn( '1' ); // Launch: live.
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function reports_badge_held_when_present_in_cached_list(): void {
		Functions\when( 'wp_cache_get' )->alias(
			fn( $key ) => 'wb_gam_earned_badges_42' === $key
				? array( 'first_post', 'champion' )
				: false
		);

		$this->assertTrue( BadgeEngine::has_badge( 42, 'first_post' ) );
		$this->assertTrue( BadgeEngine::has_badge( 42, 'champion' ) );
		$this->assertFalse( BadgeEngine::has_badge( 42, 'never_earned' ) );
	}

	#[Test]
	public function user_with_no_badges_returns_empty_set(): void {
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );

		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			fn( $q, ...$args ) => vsprintf( str_replace( '%d', '%s', $q ), array_map( 'strval', $args ) )
		);
		$wpdb->shouldReceive( 'get_col' )->andReturn( array() );

		$this->assertFalse( BadgeEngine::has_badge( 99, 'any_badge' ) );
	}

	// ── award_badge() — gating logic ─────────────────────────────────────────
	//
	// award_badge protects the user_badges table behind 4 gates:
	//   1. has_badge → already-held → no-op
	//   2. closes_at cutoff in the past → expired-promo → no-op
	//   3. max_earners cap reached → no-op
	//   4. wb_gam_should_award_badge filter returns false → no-op
	// All four MUST short-circuit before $wpdb->insert is called.

	private function setup_award_environment( array $cache_overrides = array() ): void {
		Functions\when( 'wp_cache_get' )->alias(
			fn( $key ) => $cache_overrides[ $key ] ?? false
		);
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'do_action' )->justReturn( null );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'current_time' )->alias(
			static fn ( $type ) => 'mysql' === $type ? '2026-05-03 10:00:00' : time()
		);
	}

	#[Test]
	public function award_returns_false_when_user_already_holds_badge(): void {
		$this->setup_award_environment(
			array( 'wb_gam_earned_badges_7' => array( 'first_post' ) )
		);

		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldNotReceive( 'insert' );

		$this->assertFalse( BadgeEngine::award_badge( 7, 'first_post' ) );
	}

	#[Test]
	public function award_returns_false_after_closes_at_cutoff(): void {
		$this->setup_award_environment();

		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn ( $q ) => $q );
		$wpdb->shouldReceive( 'get_col' )->andReturn( array() );
		$wpdb->shouldReceive( 'get_row' )->andReturn(
			array(
				'id'        => 'expired_promo',
				'name'          => 'Test badge',
				'description'   => '',
				'image_url'     => '',
				'is_credential' => 0,
				'category'      => 'general',
				'closes_at' => '2020-01-01 00:00:00',
				'is_active' => 1,
			)
		);
		$wpdb->shouldNotReceive( 'insert' );

		$this->assertFalse( BadgeEngine::award_badge( 7, 'expired_promo' ) );
	}

	#[Test]
	public function award_returns_false_when_max_earners_reached(): void {
		$this->setup_award_environment();

		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn ( $q ) => $q );
		$wpdb->shouldReceive( 'get_col' )->andReturn( array() );
		$wpdb->shouldReceive( 'get_row' )->andReturn(
			array(
				'id'          => 'limited_pioneer',
				'name'          => 'Test badge',
				'description'   => '',
				'image_url'     => '',
				'is_credential' => 0,
				'category'      => 'general',
				'max_earners' => 10,
				'closes_at'   => null,
				'is_active'   => 1,
			)
		);
		$wpdb->shouldReceive( 'get_var' )->andReturn( '10' ); // earner count.
		$wpdb->shouldNotReceive( 'insert' );

		$this->assertFalse( BadgeEngine::award_badge( 7, 'limited_pioneer' ) );
	}

	#[Test]
	public function should_award_filter_can_block_award(): void {
		$this->setup_award_environment();

		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn ( $q ) => $q );
		$wpdb->shouldReceive( 'get_col' )->andReturn( array() );
		$wpdb->shouldReceive( 'get_row' )->andReturn(
			array( 'name' => 'Test badge', 'description' => '', 'image_url' => '', 'is_credential' => 0, 'category' => 'general', 'id' => 'first_post', 'closes_at' => null, 'max_earners' => null )
		);
		$wpdb->shouldNotReceive( 'insert' );

		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value, ...$args ) {
				return 'wb_gam_should_award_badge' === $hook ? false : $value;
			}
		);

		$this->assertFalse( BadgeEngine::award_badge( 7, 'first_post' ) );
	}

	#[Test]
	public function award_inserts_when_all_gates_pass(): void {
		$this->setup_award_environment();

		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn ( $q ) => $q );
		$wpdb->shouldReceive( 'get_col' )->andReturn( array() );
		$wpdb->shouldReceive( 'get_row' )->andReturn(
			array(
				'id'            => 'first_post',
				'name'          => 'Test badge',
				'description'   => '',
				'image_url'     => '',
				'is_credential' => 0,
				'category'      => 'general',
				'closes_at'     => null,
				'max_earners'   => null,
				'validity_days' => 0,
			)
		);
		// 1.4.1 — award_badge now uses INSERT IGNORE via $wpdb->query()
		// instead of $wpdb->insert() so the duplicate-key race documented
		// in PERF-004 is absorbed silently. Mock query() returning 1 to
		// represent a successful insert (rows_affected = 1).
		// A lapsed credential row is cleared first, so a re-earn can insert (1.7.0).
		$wpdb->shouldReceive( 'query' )->once()->with( Mockery::on( static fn ( $sql ) => 0 === strpos( $sql, 'DELETE FROM `wp_wb_gam_user_badges`' ) ) )->andReturn( 0 );
		$wpdb->shouldReceive( 'query' )
			->once()
			->with( Mockery::on( static fn ( $sql ) => false !== strpos( $sql, 'INSERT IGNORE INTO `wp_wb_gam_user_badges`' ) ) )
			->andReturn( 1 );
		// Post-award hook fans out to WebhookDispatcher, which looks up
		// subscribers via $wpdb->get_results — return an empty list so
		// the webhook fan-out is a no-op for this assertion.
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() );

		$this->assertTrue( BadgeEngine::award_badge( 7, 'first_post' ) );
	}

	#[Test]
	public function award_returns_false_and_logs_when_insert_fails(): void {
		$this->setup_award_environment();

		global $wpdb;
		$wpdb             = Mockery::mock();
		$wpdb->prefix     = 'wp_';
		$wpdb->last_error = 'duplicate key';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn ( $q ) => $q );
		$wpdb->shouldReceive( 'get_col' )->andReturn( array() );
		$wpdb->shouldReceive( 'get_row' )->andReturn(
			array( 'name' => 'Test badge', 'description' => '', 'image_url' => '', 'is_credential' => 0, 'category' => 'general', 'id' => 'first_post', 'closes_at' => null, 'max_earners' => null, 'validity_days' => 0 )
		);
		// 1.4.1 — INSERT IGNORE returns 0 rows on duplicate-key race (the
		// race-loser path). $wpdb->last_error stays non-empty for a
		// genuine DB failure; the mock sets it above so award_badge logs
		// the failure and returns false.
		$wpdb->shouldReceive( 'query' )->andReturn( 0 );

		$this->assertFalse( BadgeEngine::award_badge( 7, 'first_post' ) );
	}

	// ── award_badge() — expires_at NULL contract ─────────────────────────────
	//
	// 1.5.4 regression lock (Basecamp 9985131435): $wpdb->prepare() coerces a
	// PHP null bound to %s into '', which non-strict MySQL stores as the
	// zero-date 0000-00-00 in the DATETIME expires_at column. Zero-dates fail
	// the `expires_at IS NULL OR expires_at > now` visibility filter, so every
	// badge awarded on 1.5.0–1.5.3 existed in the table but displayed as 0
	// everywhere. Never-expiring awards MUST emit a literal SQL NULL.

	#[Test]
	public function award_without_validity_emits_sql_null_for_expires_at(): void {
		$this->setup_award_environment();

		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn ( $q ) => $q );
		$wpdb->shouldReceive( 'get_col' )->andReturn( array() );
		$wpdb->shouldReceive( 'get_row' )->andReturn(
			array( 'name' => 'Test badge', 'description' => '', 'image_url' => '', 'is_credential' => 0, 'category' => 'general', 'id' => 'first_post', 'closes_at' => null, 'max_earners' => null, 'validity_days' => 0 )
		);
		// A lapsed credential row is cleared first, so a re-earn can insert (1.7.0).
		$wpdb->shouldReceive( 'query' )->once()->with( Mockery::on( static fn ( $sql ) => 0 === strpos( $sql, 'DELETE FROM `wp_wb_gam_user_badges`' ) ) )->andReturn( 0 );
		$wpdb->shouldReceive( 'query' )
			->once()
			->with(
				Mockery::on(
					static fn ( $sql ) => false !== strpos( $sql, 'INSERT IGNORE INTO `wp_wb_gam_user_badges`' )
						&& false !== strpos( $sql, ', NULL)' )
				)
			)
			->andReturn( 1 );
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() );

		$this->assertTrue( BadgeEngine::award_badge( 7, 'first_post' ) );
	}

	#[Test]
	public function award_with_validity_window_binds_expires_at_placeholder(): void {
		$this->setup_award_environment();

		$bound = array();
		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $q, ...$args ) use ( &$bound ) {
				$bound = 0 === strpos( $q, 'INSERT' ) ? $args : $bound;
				return $q;
			}
		);
		$wpdb->shouldReceive( 'get_col' )->andReturn( array() );
		$wpdb->shouldReceive( 'get_row' )->andReturn(
			array( 'name' => 'Test badge', 'description' => '', 'image_url' => '', 'is_credential' => 0, 'category' => 'general', 'id' => 'cert_30d', 'closes_at' => null, 'max_earners' => null, 'validity_days' => 30 )
		);
		// A lapsed credential row is cleared first, so a re-earn can insert (1.7.0).
		$wpdb->shouldReceive( 'query' )->once()->with( Mockery::on( static fn ( $sql ) => 0 === strpos( $sql, 'DELETE FROM `wp_wb_gam_user_badges`' ) ) )->andReturn( 0 );
		$wpdb->shouldReceive( 'query' )
			->once()
			->with(
				Mockery::on(
					static fn ( $sql ) => false !== strpos( $sql, 'INSERT IGNORE INTO `wp_wb_gam_user_badges`' )
						&& false !== strpos( $sql, '(%d, %s, %s, %s)' )
				)
			)
			->andReturn( 1 );
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() );

		$this->assertTrue( BadgeEngine::award_badge( 7, 'cert_30d', '2026-11-01 08:00:00' ) );
		$this->assertContains( '2026-12-01 08:00:00', $bound, 'Counted from the day it was earned.' );
	}

	#[Test]
	public function repair_fixes_zero_date_rows_and_busts_affected_user_caches(): void {
		Functions\when( 'wp_cache_set' )->justReturn( true );
		$deleted = array();
		Functions\when( 'wp_cache_delete' )->alias(
			static function ( $key ) use ( &$deleted ) {
				$deleted[] = $key;
				return true;
			}
		);

		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'get_col' )
			->once()
			->with( Mockery::on( static fn ( $sql ) => false !== strpos( $sql, "expires_at < '1971-01-01'" ) ) )
			->andReturn( array( '5', '9' ) );
		$wpdb->shouldReceive( 'query' )
			->once()
			->with(
				Mockery::on(
					static fn ( $sql ) => false !== strpos( $sql, 'UPDATE `wp_wb_gam_user_badges`' )
						&& false !== strpos( $sql, 'validity_days' )
						&& false !== strpos( $sql, "expires_at < '1971-01-01'" )
				)
			)
			->andReturn( 3 );

		$this->assertSame( 3, BadgeEngine::repair_zero_date_expiry() );
		$this->assertSame( array( 'wb_gam_earned_badges_5', 'wb_gam_earned_badges_9' ), $deleted );
	}

	#[Test]
	public function repair_is_a_noop_when_no_zero_date_rows_exist(): void {
		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'get_col' )->once()->andReturn( array() );
		$wpdb->shouldNotReceive( 'query' );

		$this->assertSame( 0, BadgeEngine::repair_zero_date_expiry() );
	}

	/**
	 * The fresh-install flag must end with the pass, or the site would stay silent for ever.
	 */
	#[Test]
	public function first_check_flag_is_cleared_when_there_is_nothing_to_check(): void {
		Functions\when( 'wp_cache_get' )->justReturn( array() );
		Functions\expect( 'delete_option' )->once()->with( BadgeEngine::FIRST_CHECK_OPTION );

		BadgeEngine::run_cron_pass();
	}
}
