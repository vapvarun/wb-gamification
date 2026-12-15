<?php
/**
 * WB Gamification - Weekly job schedule
 *
 * The one place the six weekly jobs get their day and hour, and the one scheduler that arms them.
 *
 * Until 1.7.2 each job was armed with `strtotime( 'next monday 08:00 UTC' )`: a fixed UTC instant, on a
 * recurring "weekly" event, while the job itself reads the SITE-calendar week when it runs. On a site
 * west of UTC the Monday jobs ran on Sunday evening local time and drew the week that was ending; east
 * of UTC the Sunday-night promotion ran after the new week began. A fixed seven-day interval also
 * drifts an hour at every clock change.
 *
 * Now every job is a single event at the site's own weekday and hour (Time Standard: windows people
 * mean are read in the site calendar). The armed slot is remembered, so a change of site time zone
 * moves the pending run instead of leaving the old one behind, and `init` re-arms a job that never
 * armed (these engines used to arm only at activation) or still has the old recurring event.
 *
 * @package WB_Gamification
 * @since   1.7.2
 */

namespace WBGam\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Arms the weekly cron events at site-local times.
 */
final class WeeklySchedule {

	/**
	 * Option holding the slot (UTC timestamp) each job was last armed for.
	 *
	 * @var string
	 */
	private const OPTION = 'wb_gam_weekly_slots';

	/**
	 * Default weekday and site-local time per job.
	 *
	 * @var array<string, array{string, string}>
	 */
	private const SLOTS = array(
		'wb_gam_cohort_assign'           => array( 'monday', '00:05' ),
		'wb_gam_cohort_process'          => array( 'sunday', '23:00' ),
		'wb_gam_weekly_nudge'            => array( 'monday', '08:00' ),
		'wb_gam_weekly_email'            => array( 'monday', '08:30' ),
		'wb_gam_credential_expiry_check' => array( 'friday', '06:00' ),
		'wb_gam_status_retention_check'  => array( 'wednesday', '18:00' ),
	);

	/**
	 * Arm every weekly job on `init` (cron schedules must not be read earlier on WP 6.7+).
	 */
	public static function init(): void {
		// Arm only where the check is free: the cron runner (re-arms a lost job within one tick), wp-admin
		// and WP-CLI. A front-end, REST or AJAX request must not pay a scheduler lookup (Background-Jobs
		// Standard 6.2). Activation arms the first run too.
		if ( SchedulingContext::is_scheduling_request() ) {
			add_action( 'init', array( __CLASS__, 'ensure_all' ), 20 );
		}
		// A new site time zone moves every slot.
		add_action( 'update_option_timezone_string', array( __CLASS__, 'ensure_all' ) );
		add_action( 'update_option_gmt_offset', array( __CLASS__, 'ensure_all' ) );
	}

	/**
	 * The slot of every job, after the site's filter.
	 *
	 * @return array<string, array{string, string}> Hook => [ weekday, 'H:i' ].
	 */
	public static function slots(): array {
		$slots = array();
		foreach ( self::SLOTS as $hook => $default ) {
			/**
			 * The site-local weekday and time a weekly job runs.
			 *
			 * @since 1.7.2
			 *
			 * @param array{string, string} $slot [ English weekday name, 24-hour 'H:i' ] in the site's time zone.
			 * @param string                $hook The job's cron hook, e.g. 'wb_gam_weekly_email'.
			 */
			$slot = apply_filters( 'wb_gam_weekly_job_slot', $default, $hook );

			$valid = is_array( $slot ) && 2 === count( $slot )
				&& in_array( strtolower( (string) $slot[0] ), array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ), true )
				&& 1 === preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', (string) $slot[1] );

			$slots[ $hook ] = $valid ? array( strtolower( (string) $slot[0] ), (string) $slot[1] ) : $default;
		}
		return $slots;
	}

	/**
	 * Keep every weekly job that is already running on its site-local slot.
	 *
	 * Only a job that exists (an old recurring event, a pending run, or a slot we remembered) is touched. A
	 * site that never had a weekly job, because a multisite network activation or a wiped cron option skipped
	 * its activation, does not start sending weekly emails or drawing leagues just because it upgraded.
	 * Activation arms a job outright through ensure().
	 */
	public static function ensure_all(): void {
		$armed = (array) get_option( self::OPTION, array() );
		foreach ( array_keys( self::SLOTS ) as $hook ) {
			if ( isset( $armed[ $hook ] ) || false !== wp_next_scheduled( $hook ) ) {
				self::ensure( $hook );
			}
		}
	}

	/**
	 * Make sure one job has exactly one upcoming run, at its next site-local slot.
	 *
	 * Idempotent and cheap (one option read, one cron lookup), so it is safe on every request.
	 *
	 * @param string $hook The job's cron hook.
	 */
	public static function ensure( string $hook ): void {
		$slots = self::slots();
		if ( ! isset( $slots[ $hook ] ) ) {
			return;
		}

		$slot  = Clock::next_site_weekday( $slots[ $hook ][0], $slots[ $hook ][1] );
		$armed = (array) get_option( self::OPTION, array() );
		$last  = (int) ( $armed[ $hook ] ?? 0 );

		// The old recurring event repeats on a fixed interval, so it drifts at every clock change. Turn it into
		// ONE run at the time it was already due: this week's run happens exactly once, never twice (a site west
		// of UTC would otherwise get it again later the same day) and never skipped (a site east of UTC).
		// The next site-local slot is armed after that run has happened.
		$legacy = wp_get_scheduled_event( $hook );
		if ( $legacy && ! empty( $legacy->schedule ) ) {
			wp_clear_scheduled_hook( $hook );
			wp_schedule_single_event( (int) $legacy->timestamp, $hook );
			$armed[ $hook ] = (int) $legacy->timestamp;
			update_option( self::OPTION, $armed );
			return;
		}

		// A job runs weekly. A slot within three days of the run that just happened is the same week's run
		// again (a time-zone change after this week's run, or the converted run above): take next week's.
		if ( $last > 0 && $last <= Clock::now() && $slot - $last < 3 * DAY_IN_SECONDS ) {
			$slot += 7 * DAY_IN_SECONDS; // One hour off for one week across a clock change; the week after is exact.
		}

		if ( $last === $slot && false !== wp_next_scheduled( $hook ) ) {
			return; // Already armed for exactly this slot.
		}

		// A run still in the future at a different slot (the site zone or the slot filter changed): move it.
		// A run in the past is left alone, an overdue run must still happen.
		if ( $last > Clock::now() && $last !== $slot ) {
			// A new slot a week or more away means this week's run is still ahead and its site slot has just
			// passed (east of UTC, or a zone change late in the week): keep that run, it is the one members expect.
			if ( abs( $slot - $last ) >= 3 * DAY_IN_SECONDS && false !== wp_next_scheduled( $hook ) ) {
				return;
			}
			wp_unschedule_event( $last, $hook );
		}

		wp_schedule_single_event( $slot, $hook );

		$armed[ $hook ] = $slot;
		update_option( self::OPTION, $armed ); // Autoloaded: six integers, read on the cheap paths above only.
	}

	/**
	 * Forget every armed slot and remove the events (plugin deactivation).
	 */
	public static function clear_all(): void {
		foreach ( array_keys( self::SLOTS ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		delete_option( self::OPTION );
	}
}
