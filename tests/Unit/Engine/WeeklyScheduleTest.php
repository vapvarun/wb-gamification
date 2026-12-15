<?php
/**
 * The six weekly jobs fire at the SITE's weekday and hour, re-arm on a zone change, and heal (1.7.2).
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\WeeklySchedule;

/**
 * Drives WeeklySchedule against an in-memory cron table.
 */
class WeeklyScheduleTest extends TestCase {

	/**
	 * Pending events: list of [timestamp, hook, recurrence|false].
	 *
	 * @var array<int, array{int, string, string|false}>
	 */
	private array $cron = array();

	/**
	 * Options.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * Pinned now.
	 *
	 * @var int
	 */
	private int $now;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
		defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
		$this->cron    = array();
		$this->options = array();
		$this->now     = strtotime( '2026-07-14 12:00:00 UTC' ); // Tuesday.
		Functions\when( 'current_time' )->alias( fn( $t, $g = 0 ) => 'timestamp' === $t ? $this->now : gmdate( 'Y-m-d H:i:s', $this->now ) );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		$this->zone( 'UTC' );

		Functions\when( 'get_option' )->alias( fn( $k, $d = false ) => $this->options[ $k ] ?? $d );
		Functions\when( 'update_option' )->alias(
			function ( $k, $v ) {
				$this->options[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'wp_next_scheduled' )->alias(
			function ( $hook ) {
				foreach ( $this->cron as $e ) {
					if ( $e[1] === $hook ) {
						return $e[0];
					}
				}
				return false;
			}
		);
		Functions\when( 'wp_get_scheduled_event' )->alias(
			function ( $hook ) {
				foreach ( $this->cron as $e ) {
					if ( $e[1] === $hook ) {
						return (object) array( 'timestamp' => $e[0], 'hook' => $hook, 'schedule' => $e[2] );
					}
				}
				return false;
			}
		);
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( $ts, $hook ) {
				$this->cron[] = array( $ts, $hook, false );
				return true;
			}
		);
		Functions\when( 'wp_unschedule_event' )->alias(
			function ( $ts, $hook ) {
				$this->cron = array_values( array_filter( $this->cron, static fn( $e ) => ! ( $e[0] === $ts && $e[1] === $hook ) ) );
				return true;
			}
		);
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			function ( $hook ) {
				$this->cron = array_values( array_filter( $this->cron, static fn( $e ) => $e[1] !== $hook ) );
				return 1;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function zone( string $tz ): void {
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( $tz ) );
	}

	/**
	 * Pending timestamps for a hook.
	 *
	 * @param string $hook Hook.
	 * @return int[]
	 */
	private function pending( string $hook ): array {
		return array_values( array_map( static fn( $e ) => $e[0], array_filter( $this->cron, static fn( $e ) => $e[1] === $hook ) ) );
	}

	#[Test]
	public function the_six_jobs_have_the_agreed_local_slots(): void {
		$this->assertSame(
			array(
				'wb_gam_cohort_assign'           => array( 'monday', '00:05' ),
				'wb_gam_cohort_process'          => array( 'sunday', '23:00' ),
				'wb_gam_weekly_nudge'            => array( 'monday', '08:00' ),
				'wb_gam_weekly_email'            => array( 'monday', '08:30' ),
				'wb_gam_credential_expiry_check' => array( 'friday', '06:00' ),
				'wb_gam_status_retention_check'  => array( 'wednesday', '18:00' ),
			),
			WeeklySchedule::slots()
		);
	}

	#[Test]
	public function a_job_is_armed_at_the_sites_local_slot(): void {
		$this->zone( 'America/Los_Angeles' );

		WeeklySchedule::ensure( 'wb_gam_weekly_email' );

		// Monday 20 July 08:30 in Los Angeles (PDT) is 15:30 UTC.
		$this->assertSame( array( strtotime( '2026-07-20 15:30:00 UTC' ) ), $this->pending( 'wb_gam_weekly_email' ) );
	}

	#[Test]
	public function arming_twice_does_not_double_schedule(): void {
		WeeklySchedule::ensure( 'wb_gam_weekly_email' );
		WeeklySchedule::ensure( 'wb_gam_weekly_email' );

		$this->assertCount( 1, $this->pending( 'wb_gam_weekly_email' ) );
	}

	#[Test]
	public function once_the_slot_has_passed_the_next_week_is_armed(): void {
		WeeklySchedule::ensure( 'wb_gam_weekly_email' );
		$this->cron = array(); // The event ran and WordPress removed it.
		$this->now  = strtotime( '2026-07-20 09:00:00 UTC' );

		WeeklySchedule::ensure( 'wb_gam_weekly_email' );

		$this->assertSame( array( strtotime( '2026-07-27 08:30:00 UTC' ) ), $this->pending( 'wb_gam_weekly_email' ) );
	}

	#[Test]
	public function an_overdue_event_is_left_to_run_and_the_next_week_is_armed_beside_it(): void {
		WeeklySchedule::ensure( 'wb_gam_weekly_email' ); // Armed for 20 July 08:30.
		$this->now = strtotime( '2026-07-20 20:00:00 UTC' ); // Cron has not run since (a quiet site).

		WeeklySchedule::ensure( 'wb_gam_weekly_email' );

		$this->assertSame(
			array( strtotime( '2026-07-20 08:30:00 UTC' ), strtotime( '2026-07-27 08:30:00 UTC' ) ),
			$this->pending( 'wb_gam_weekly_email' ),
			'The overdue run must not be dropped.'
		);
	}

	#[Test]
	public function changing_the_site_zone_moves_the_pending_run(): void {
		WeeklySchedule::ensure( 'wb_gam_weekly_email' ); // UTC: 20 July 08:30 UTC.
		$this->zone( 'Asia/Kolkata' );

		WeeklySchedule::ensure( 'wb_gam_weekly_email' );

		$this->assertSame( array( strtotime( '2026-07-20 03:00:00 UTC' ) ), $this->pending( 'wb_gam_weekly_email' ), 'Monday 08:30 IST, and the old UTC run is gone.' );
	}

	#[Test]
	public function an_old_recurring_event_becomes_one_run_at_its_own_time(): void {
		$this->cron[] = array( strtotime( '2026-07-20 08:30:00 UTC' ), 'wb_gam_weekly_email', 'weekly' );
		$this->zone( 'Pacific/Auckland' );

		WeeklySchedule::ensure( 'wb_gam_weekly_email' );

		$this->assertSame( array( strtotime( '2026-07-20 08:30:00 UTC' ) ), $this->pending( 'wb_gam_weekly_email' ), 'This week\'s run still happens, once, when it was already due.' );
		foreach ( $this->cron as $e ) {
			$this->assertFalse( $e[2], 'No recurring event may remain: a fixed interval drifts an hour at every clock change.' );
		}
	}

	#[Test]
	public function the_site_slot_after_a_converted_run_never_lands_the_same_week(): void {
		$this->zone( 'America/New_York' ); // Monday 08:30 here is 12:30 UTC.
		$this->cron[] = array( strtotime( '2026-07-20 08:30:00 UTC' ), 'wb_gam_weekly_email', 'weekly' );
		$this->now    = strtotime( '2026-07-20 06:00:00 UTC' );
		WeeklySchedule::ensure( 'wb_gam_weekly_email' );

		$this->cron = array(); // The kept run fired at 08:30 UTC.
		$this->now  = strtotime( '2026-07-20 09:00:00 UTC' );
		WeeklySchedule::ensure( 'wb_gam_weekly_email' );

		$this->assertSame( array( strtotime( '2026-07-27 12:30:00 UTC' ) ), $this->pending( 'wb_gam_weekly_email' ), 'Not 20 July 12:30 UTC: members would get the email twice in one day.' );
	}

	#[Test]
	public function an_east_of_utc_site_does_not_lose_a_run_that_was_already_due(): void {
		$this->zone( 'Asia/Kolkata' );
		$this->cron[] = array( strtotime( '2026-07-20 00:05:00 UTC' ), 'wb_gam_cohort_assign', 'weekly' );
		$this->now    = strtotime( '2026-07-19 20:00:00 UTC' );

		WeeklySchedule::ensure( 'wb_gam_cohort_assign' );

		$this->assertSame( array( strtotime( '2026-07-20 00:05:00 UTC' ) ), $this->pending( 'wb_gam_cohort_assign' ) );
	}

	#[Test]
	public function the_converted_run_survives_the_next_request_east_of_utc(): void {
		$this->zone( 'Asia/Kolkata' ); // Monday 00:05 IST is Sunday 18:35 UTC: already past at 20:00 UTC.
		$this->cron[] = array( strtotime( '2026-07-20 00:05:00 UTC' ), 'wb_gam_cohort_assign', 'weekly' );
		$this->now    = strtotime( '2026-07-19 20:00:00 UTC' );

		WeeklySchedule::ensure( 'wb_gam_cohort_assign' ); // First request converts.
		WeeklySchedule::ensure( 'wb_gam_cohort_assign' ); // Any later request must leave it alone.
		WeeklySchedule::ensure( 'wb_gam_cohort_assign' );

		$this->assertSame( array( strtotime( '2026-07-20 00:05:00 UTC' ) ), $this->pending( 'wb_gam_cohort_assign' ), 'This week\'s run must still happen, once.' );
	}

	#[Test]
	public function the_converted_run_is_moved_to_the_site_slot_when_that_is_the_same_week_west_of_utc(): void {
		$this->zone( 'America/New_York' );
		$this->cron[] = array( strtotime( '2026-07-20 08:30:00 UTC' ), 'wb_gam_weekly_email', 'weekly' );
		$this->now    = strtotime( '2026-07-19 20:00:00 UTC' );

		WeeklySchedule::ensure( 'wb_gam_weekly_email' );
		WeeklySchedule::ensure( 'wb_gam_weekly_email' );

		$this->assertSame( array( strtotime( '2026-07-20 12:30:00 UTC' ) ), $this->pending( 'wb_gam_weekly_email' ), 'One run, at 08:30 New York.' );
	}

	#[Test]
	public function a_job_that_was_never_armed_is_not_started_by_the_upgrade(): void {
		WeeklySchedule::ensure_all();

		$this->assertSame( array(), $this->cron, 'A site that never had the weekly jobs must not start sending them on upgrade.' );
	}

	#[Test]
	public function a_job_with_an_old_event_or_a_remembered_slot_is_kept_going(): void {
		$this->cron[] = array( strtotime( '2026-07-20 08:30:00 UTC' ), 'wb_gam_weekly_email', 'weekly' );
		$this->options['wb_gam_weekly_slots'] = array( 'wb_gam_weekly_nudge' => strtotime( '2026-07-13 08:00:00 UTC' ) );

		WeeklySchedule::ensure_all();

		$this->assertNotSame( array(), $this->pending( 'wb_gam_weekly_email' ) );
		$this->assertNotSame( array(), $this->pending( 'wb_gam_weekly_nudge' ) );
		$this->assertSame( array(), $this->pending( 'wb_gam_cohort_process' ) );
	}

	#[Test]
	public function a_site_can_move_a_slot_with_the_filter(): void {
		Functions\when( 'apply_filters' )->alias(
			static fn( $hook, $value, ...$rest ) => 'wb_gam_weekly_job_slot' === $hook && 'wb_gam_weekly_email' === ( $rest[0] ?? '' ) ? array( 'friday', '17:00' ) : $value
		);

		WeeklySchedule::ensure( 'wb_gam_weekly_email' );

		$this->assertSame( array( strtotime( '2026-07-17 17:00:00 UTC' ) ), $this->pending( 'wb_gam_weekly_email' ) );
	}

	#[Test]
	public function a_garbage_slot_from_the_filter_falls_back_to_the_default(): void {
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'wb_gam_weekly_job_slot' === $hook ? array( 'someday', '99:99' ) : $value );

		WeeklySchedule::ensure( 'wb_gam_weekly_email' );

		$this->assertSame( array( strtotime( '2026-07-20 08:30:00 UTC' ) ), $this->pending( 'wb_gam_weekly_email' ) );
	}

	#[Test]
	public function an_unknown_hook_schedules_nothing(): void {
		WeeklySchedule::ensure( 'not_ours' );
		$this->assertSame( array(), $this->cron );
	}
}
