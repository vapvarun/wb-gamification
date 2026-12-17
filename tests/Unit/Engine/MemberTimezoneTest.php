<?php
/**
 * A member can choose the time zone they see times in (1.7.2).
 *
 * Storage stays UTC and the calendar windows ("today", "this week") stay in the SITE calendar so
 * leaderboards are fair. Only the display moves: a member's own choice, then the site zone, with the
 * `wb_gam_display_timezone` filter still the last word.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\Clock;
use WBGam\Engine\MemberPrefs;

/**
 * Pins validation, the saved column, and how Clock picks the zone.
 */
class MemberTimezoneTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Zone stored per member id, as the database would return it.
	 *
	 * @var array<int, string>
	 */
	private array $stored = array();

	/**
	 * Statements the store ran.
	 *
	 * @var string[]
	 */
	private array $written = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->stored  = array();
		$this->written = array();
		Functions\when( 'do_action' )->justReturn( null );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'America/New_York' ) );
		Functions\when( 'get_option' )->justReturn( 'Y-m-d' );
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts, $tz ) => ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz )->format( $format ) );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wp_cache_flush_group' )->justReturn( true );
		Functions\when( 'wp_cache_set_last_changed' )->justReturn( 'x' );
		Functions\when( 'wp_cache_supports' )->justReturn( false );

		$test            = $this;
		$GLOBALS['wpdb'] = new class( $test ) {
			/** @var string */
			public $prefix = 'wp_';
			/** @var object */
			private $t;
			public function __construct( $t ) {
				$this->t = $t;
			}
			public function prepare( $sql, ...$args ) {
				$args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
				return preg_replace_callback(
					'/%[ids]/',
					static function ( $m ) use ( &$args ) {
						$v = array_shift( $args );
						return '%i' === $m[0] ? "`{$v}`" : (string) $v;
					},
					$sql
				);
			}
			public function query( $sql ) {
				$this->t->record( $sql );
				return 1;
			}
			public function get_var( $sql ) {
				return $this->t->lookup( $sql );
			}
			public function get_row( $sql ) {
				$zone = $this->t->lookup( $sql );
				return null === $zone ? null : array(
					'leaderboard_opt_out' => 0,
					'show_rank'           => 1,
					'notification_mode'   => 'smart',
					'timezone'            => $zone,
				);
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Called by the database double.
	 *
	 * @param string $sql Statement.
	 */
	public function record( string $sql ): void {
		$this->written[] = $sql;
	}

	/**
	 * Called by the database double: the stored zone for the id named in the statement.
	 *
	 * @param string $sql Statement.
	 * @return string|null
	 */
	public function lookup( string $sql ) {
		return preg_match( '/user_id = (\d+)/', $sql, $m ) ? ( $this->stored[ (int) $m[1] ] ?? null ) : null;
	}

	#[Test]
	public function only_real_zones_and_offsets_are_accepted(): void {
		$this->assertSame( 'Asia/Kolkata', MemberPrefs::normalize_timezone( 'Asia/Kolkata' ) );
		$this->assertSame( 'UTC', MemberPrefs::normalize_timezone( 'UTC' ) );
		$this->assertSame( '+05:30', MemberPrefs::normalize_timezone( '+05:30' ) );
		$this->assertSame( '', MemberPrefs::normalize_timezone( '' ), 'Empty means follow the site.' );

		foreach ( array( 'Mars/Olympus', 'not a zone', '+25:00', '<script>', str_repeat( 'a', 100 ) ) as $bad ) {
			$this->assertSame( '', MemberPrefs::normalize_timezone( $bad ), "'{$bad}' must not be stored." );
		}
	}

	#[Test]
	public function saving_a_zone_writes_only_that_column(): void {
		MemberPrefs::set( 11, array( 'timezone' => 'Asia/Tokyo' ) );

		$this->assertCount( 1, $this->written );
		$this->assertStringContainsString( '`timezone`', $this->written[0] );
		$this->assertStringContainsString( 'Asia/Tokyo', $this->written[0] );
		$this->assertStringNotContainsString( 'notification_mode', $this->written[0] );
	}

	#[Test]
	public function an_invalid_zone_is_stored_as_follow_the_site(): void {
		MemberPrefs::set( 12, array( 'timezone' => 'Mars/Olympus' ) );

		$this->assertCount( 1, $this->written );
		$this->assertStringNotContainsString( 'Mars', $this->written[0] );
	}

	#[Test]
	public function a_member_with_a_zone_sees_times_in_it(): void {
		$this->stored[21] = 'Asia/Tokyo';

		$this->assertSame( 'Asia/Tokyo', Clock::display_timezone( 21 )->getName() );
		$this->assertSame( '2026-07-14 21:00', Clock::date_label( '2026-07-14 12:00:00', '', 'Y-m-d H:i', 21 ) );
	}

	#[Test]
	public function a_member_without_a_zone_sees_the_site_zone(): void {
		$this->assertSame( 'America/New_York', Clock::display_timezone( 22 )->getName() );
	}

	#[Test]
	public function the_filter_still_has_the_last_word(): void {
		$this->stored[23] = 'Asia/Tokyo';
		Functions\when( 'apply_filters' )->alias(
			static fn( $hook, $value ) => 'wb_gam_display_timezone' === $hook ? new \DateTimeZone( 'Europe/Paris' ) : $value
		);

		$this->assertSame( 'Europe/Paris', Clock::display_timezone( 23 )->getName() );
	}

	#[Test]
	public function the_calendar_windows_stay_in_the_site_zone(): void {
		$this->stored[24] = 'Pacific/Auckland';
		Functions\when( 'current_time' )->alias( static fn( $type, $gmt = 0 ) => 'timestamp' === $type ? time() : gmdate( 'Y-m-d H:i:s' ) );

		// New York midnight on 14 July is 04:00 UTC whatever zone the member displays in.
		$this->assertSame( '2026-07-14 04:00:00', Clock::site_day_start( '2026-07-14' ) );
	}
}
