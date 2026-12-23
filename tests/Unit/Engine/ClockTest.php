<?php
/**
 * Clock: UTC bounds resolved in the site calendar (1.6.5 UTC storage, card 10344291999).
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\Clock;

#[CoversClass( \WBGam\Engine\Clock::class )]
#[CoversMethod( \WBGam\Engine\Clock::class, 'site_day_start' )]
#[CoversMethod( \WBGam\Engine\Clock::class, 'site_date' )]
#[CoversMethod( \WBGam\Engine\Clock::class, 'site_week' )]
#[CoversMethod( \WBGam\Engine\Clock::class, 'site_cutoff' )]
#[CoversMethod( \WBGam\Engine\Clock::class, 'sql_utc_to_local' )]
#[CoversMethod( \WBGam\Engine\Clock::class, 'sql_local_to_utc' )]
#[CoversMethod( \WBGam\Engine\Clock::class, 'is_utc_site' )]
class ClockTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'current_time' )->alias( static fn( $type, $gmt = 0 ) => 'timestamp' === $type ? time() : gmdate( 'Y-m-d H:i:s' ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function zone( string $tz ): void {
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( $tz ) );
	}

	#[Test]
	public function site_midnight_is_returned_as_its_utc_instant(): void {
		$this->zone( 'America/Los_Angeles' );
		$this->assertSame( '2026-07-14 07:00:00', Clock::site_day_start( '2026-07-14' ), 'PDT midnight is 07:00 UTC.' );

		$this->zone( 'Asia/Kolkata' );
		$this->assertSame( '2026-07-13 18:30:00', Clock::site_day_start( '2026-07-14' ), 'IST midnight is 18:30 UTC the day before.' );

		$this->zone( 'UTC' );
		$this->assertSame( '2026-07-14 00:00:00', Clock::site_day_start( '2026-07-14' ) );
	}

	#[Test]
	public function a_dst_day_is_23_hours_long(): void {
		$this->zone( 'America/Los_Angeles' );
		$start = strtotime( Clock::site_day_start( '2026-03-08' ) . ' UTC' );
		$end   = strtotime( Clock::site_day_start( '2026-03-09' ) . ' UTC' );
		$this->assertSame( 23 * 3600, $end - $start, 'Spring-forward day: the next midnight is computed, not added.' );
	}

	#[Test]
	public function calendar_keys_stay_in_the_site_calendar(): void {
		$this->zone( 'Pacific/Auckland' );
		$this->assertSame( '2026-07-13', Clock::site_date( '2026-07-14 -1 days' ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}$/', Clock::site_week() );
	}

	#[Test]
	public function an_unreadable_modifier_falls_back_to_now(): void {
		$this->zone( 'UTC' );
		$this->assertEqualsWithDelta( time(), strtotime( Clock::site_cutoff( 'not a date at all' ) . ' UTC' ), 5 );
	}

	#[Test]
	public function sql_offsets_follow_dst_transitions(): void {
		$this->zone( 'America/Los_Angeles' );
		$from = strtotime( '2026-03-01 00:00:00 UTC' );
		$to   = strtotime( '2026-03-20 00:00:00 UTC' );

		$this->assertSame(
			"DATE_ADD(p.created_at, INTERVAL CASE WHEN p.created_at < '2026-03-08 10:00:00' THEN -28800 ELSE -25200 END SECOND)",
			Clock::sql_utc_to_local( 'p.created_at', $from, $to )
		);
		// A local column crosses the change at 02:00 wall clock: 10:00 UTC minus the old 8 hours.
		$this->assertSame(
			"DATE_SUB(created_at, INTERVAL CASE WHEN created_at < '2026-03-08 02:00:00' THEN -28800 ELSE -25200 END SECOND)",
			Clock::sql_local_to_utc( 'created_at', $from, $to )
		);

		$this->zone( '+05:30' );
		$this->assertSame( 'DATE_ADD(created_at, INTERVAL 19800 SECOND)', Clock::sql_utc_to_local( 'created_at', $from, $to ), 'A fixed offset needs no CASE.' );
	}

	#[Test]
	public function a_column_reference_is_guarded(): void {
		$this->zone( 'UTC' );
		$this->expectException( \InvalidArgumentException::class );
		Clock::sql_utc_to_local( 'created_at); DROP TABLE x; --', 0, 1 );
	}

	#[Test]
	public function a_utc_site_is_recognised(): void {
		$this->zone( 'UTC' );
		$this->assertTrue( Clock::is_utc_site( time() - 86400 * 400, time() ) );
		$this->zone( 'Europe/London' );
		$this->assertFalse( Clock::is_utc_site( time() - 86400 * 400, time() ), 'London is UTC in winter but not in summer.' );
	}

	#[Test]
	public function a_sent_date_is_stored_as_utc_or_refused(): void {
		$this->zone( 'America/New_York' );
		$this->assertSame( '2026-10-01 00:00:00', Clock::from_input( '2026-10-01' ), 'No zone means UTC, whatever the site uses.' );
		$this->assertSame( '2026-10-01 07:30:00', Clock::from_input( '2026-10-01T09:30:00+02:00' ) );
		foreach ( array( 'soon', '2026-02-30', '', '0000-00-00 00:00:00', 5, null ) as $bad ) {
			$this->assertNull( Clock::from_input( $bad ) );
		}
	}
}
