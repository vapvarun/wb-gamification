<?php
/**
 * Weekly jobs fire at the site's own weekday and hour, and REST dates carry a zone (1.7.2).
 *
 * Before: every weekly job was `strtotime( 'next monday 08:00 UTC' )`, a fixed UTC instant, while the
 * job read the SITE-calendar week when it ran. On a site west of UTC the Monday jobs ran on Sunday
 * evening local time; east of UTC the Sunday-night promotion ran after the new week began.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\Clock;

/**
 * Pins next_site_weekday(), site_week_of() and iso().
 */
class ClockScheduleTest extends TestCase {

	/**
	 * Pinned "now" (UTC epoch).
	 *
	 * @var int
	 */
	private int $now = 0;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'current_time' )->alias( fn( $type, $gmt = 0 ) => 'timestamp' === $type ? $this->now : gmdate( 'Y-m-d H:i:s', $this->now ) );
		Functions\when( 'apply_filters' )->returnArg( 2 );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function at( string $utc, string $zone ): void {
		$this->now = strtotime( $utc . ' UTC' );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( $zone ) );
	}

	#[Test]
	public function a_site_label_ignores_the_viewers_zone(): void {
		$this->at( '2026-07-14 12:00', 'Pacific/Auckland' );
		Functions\when( 'wp_date' )->alias( fn( $f, $ts, $tz ) => ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz )->format( $f ) );

		$this->assertSame( '2026-07-15 00:00', Clock::site_label( '2026-07-14 12:00:00', '', 'Y-m-d H:i' ), 'Auckland site: noon UTC is midnight there.' );
		$this->assertSame( 'none', Clock::site_label( '0000-00-00 00:00:00', 'none' ) );
		$this->assertSame( 'none', Clock::site_label( '', 'none' ), 'No date is not today.' );
		$this->assertSame( 'none', Clock::site_label( null, 'none' ) );
	}

	private static function utc( int $ts ): string {
		return gmdate( 'Y-m-d H:i', $ts );
	}

	/**
	 * Tuesday 14 July 2026 12:00 UTC: the next Monday 08:00 is the same LOCAL moment on every site.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function next_monday_0800(): array {
		return array(
			'UTC'           => array( 'UTC', '2026-07-20 08:00' ),
			'Los Angeles'   => array( 'America/Los_Angeles', '2026-07-20 15:00' ),
			'Paris'         => array( 'Europe/Paris', '2026-07-20 06:00' ),
			'Auckland'      => array( 'Pacific/Auckland', '2026-07-19 20:00' ),
			'Kolkata'       => array( 'Asia/Kolkata', '2026-07-20 02:30' ),
		);
	}

	#[Test]
	#[DataProvider( 'next_monday_0800' )]
	public function monday_0800_is_the_sites_monday_0800( string $zone, string $expected_utc ): void {
		$this->at( '2026-07-14 12:00:00', $zone );
		$this->assertSame( $expected_utc, self::utc( Clock::next_site_weekday( 'monday', '08:00' ) ) );
	}

	#[Test]
	public function today_counts_when_the_time_has_not_passed_yet(): void {
		$this->at( '2026-07-20 05:00:00', 'UTC' ); // Monday.
		$this->assertSame( '2026-07-20 08:00', self::utc( Clock::next_site_weekday( 'monday', '08:00' ) ) );

		$this->at( '2026-07-20 09:00:00', 'UTC' ); // Monday, already past.
		$this->assertSame( '2026-07-27 08:00', self::utc( Clock::next_site_weekday( 'monday', '08:00' ) ) );
	}

	#[Test]
	public function it_is_always_in_the_future(): void {
		$this->at( '2026-07-20 08:00:00', 'UTC' ); // Exactly the moment.
		$this->assertGreaterThan( $this->now, Clock::next_site_weekday( 'monday', '08:00' ) );
	}

	#[Test]
	public function the_local_hour_survives_a_clock_change(): void {
		// Los Angeles springs forward on 8 March 2026: Monday 9 March 08:00 is PDT (15:00 UTC), not PST (16:00).
		$this->at( '2026-03-05 12:00:00', 'America/Los_Angeles' );
		$this->assertSame( '2026-03-09 15:00', self::utc( Clock::next_site_weekday( 'monday', '08:00' ) ) );
	}

	#[Test]
	public function the_week_key_of_an_instant_is_read_in_the_site_calendar(): void {
		// 2026-07-20 03:00 UTC is still Sunday 19 July in Los Angeles (ISO week 29), Monday (week 30) in Paris.
		$ts = strtotime( '2026-07-20 03:00:00 UTC' );

		$this->at( '2026-07-14 12:00:00', 'America/Los_Angeles' );
		$this->assertSame( '2026-29', Clock::site_week_of( $ts ) );

		$this->at( '2026-07-14 12:00:00', 'Europe/Paris' );
		$this->assertSame( '2026-30', Clock::site_week_of( $ts ) );
	}

	#[Test]
	public function iso_marks_a_stored_utc_value_as_utc(): void {
		$this->assertSame( '2026-07-14T12:00:00Z', Clock::iso( '2026-07-14 12:00:00' ) );
		$this->assertSame( '2026-07-14T12:00:00Z', Clock::iso( strtotime( '2026-07-14 12:00:00 UTC' ) ) );
		$this->assertSame( '2026-07-14T12:00:00Z', Clock::iso( '2026-07-14T14:00:00+02:00' ), 'An offset value is normalised to Z.' );
	}

	#[Test]
	public function iso_gives_null_for_nothing(): void {
		$this->assertNull( Clock::iso( null ) );
		$this->assertNull( Clock::iso( '' ) );
		$this->assertNull( Clock::iso( '0000-00-00 00:00:00' ) );
		$this->assertNull( Clock::iso( 'not a date' ) );
	}
}
