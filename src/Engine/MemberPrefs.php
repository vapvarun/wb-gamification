<?php
/**
 * WB Gamification - Member preferences
 *
 * The one write path, and the read path for a single member, for a member's own
 * choices in `wb_gam_member_prefs`: hide their rank on their profile, stay off
 * the leaderboards, and stop reward emails. Set-based queries (boards, batches)
 * still join the table directly.
 *
 * Until 1.6.8 these columns were read by the leaderboard, nudges, weekly and
 * transactional emails, the profile header and REST, but nothing wrote them,
 * so a member could not make any of the three choices.
 *
 * @package WB_Gamification
 * @since   1.6.8
 */

namespace WBGam\Engine;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

/**
 * Reads and writes a member's gamification preferences.
 */
final class MemberPrefs {

	/**
	 * Values for a member who has never saved a choice (the table defaults).
	 *
	 * `timezone` is the zone the member sees times in: empty follows the site's.
	 *
	 * @var array{leaderboard_opt_out: bool, show_rank: bool, notification_mode: string, timezone: string}
	 */
	public const DEFAULTS = array(
		'leaderboard_opt_out' => false,
		'show_rank'           => true,
		'notification_mode'   => 'smart',
		'timezone'            => '',
	);

	/**
	 * Zones read this request, by member id (a page shows many times to one viewer).
	 *
	 * @var array<int, string>
	 */
	private static array $timezones = array();

	/**
	 * Allowed `notification_mode` values: 'smart' sends reward emails, 'none' sends none.
	 *
	 * @var string[]
	 */
	public const NOTIFICATION_MODES = array( 'smart', 'none' );

	/**
	 * A member's preferences, defaults filled in.
	 *
	 * @param int $user_id Member.
	 * @return array{leaderboard_opt_out: bool, show_rank: bool, notification_mode: string, timezone: string}
	 */
	public static function get( int $user_id ): array {
		global $wpdb;

		// No row for id 0 (a guest), so the lookup itself returns the defaults.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wb_gam_member_prefs WHERE user_id = %d",
				$user_id
			),
			ARRAY_A
		);

		if ( ! $row ) {
			return self::DEFAULTS;
		}

		return array(
			'leaderboard_opt_out' => (bool) $row['leaderboard_opt_out'],
			'show_rank'           => (bool) $row['show_rank'],
			'notification_mode'   => in_array( $row['notification_mode'], self::NOTIFICATION_MODES, true ) ? $row['notification_mode'] : 'smart',
			'timezone'            => self::normalize_timezone( (string) ( $row['timezone'] ?? '' ) ),
		);
	}

	/**
	 * A zone the member may store: a real IANA zone, a fixed offset, or empty (follow the site).
	 *
	 * Anything else becomes empty, so a stale or hand-typed value can never break a date.
	 *
	 * @param string $zone Candidate, e.g. 'Asia/Kolkata', 'UTC', '+05:30', ''.
	 * @return string The zone, or '' to follow the site.
	 */
	public static function normalize_timezone( string $zone ): string {
		if ( '' === $zone || strlen( $zone ) > 64 ) {
			return '';
		}
		if ( 1 === preg_match( '/^[+-](?:0\d|1[0-4]):[0-5]\d$/', $zone ) ) {
			return $zone;
		}
		return in_array( $zone, \DateTimeZone::listIdentifiers(), true ) ? $zone : '';
	}

	/**
	 * The zone a member chose to see times in, or '' when they follow the site.
	 *
	 * One indexed primary-key read per member per request.
	 *
	 * @param int $user_id Member.
	 * @return string
	 */
	public static function timezone( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		if ( ! isset( self::$timezones[ $user_id ] ) ) {
			global $wpdb;
			self::$timezones[ $user_id ] = self::normalize_timezone(
				(string) $wpdb->get_var(
					$wpdb->prepare( "SELECT timezone FROM {$wpdb->prefix}wb_gam_member_prefs WHERE user_id = %d", $user_id )
				)
			);
		}
		return self::$timezones[ $user_id ];
	}

	/**
	 * Save some or all of a member's preferences. Keys not given keep their value.
	 *
	 * @param int                  $user_id Member.
	 * @param array<string, mixed> $changes Any of leaderboard_opt_out (bool), show_rank (bool), notification_mode ('smart'|'none'), timezone (zone name, offset, or '' to follow the site).
	 * @return array{leaderboard_opt_out: bool, show_rank: bool, notification_mode: string, timezone: string} The saved preferences.
	 */
	public static function set( int $user_id, array $changes ): array {
		global $wpdb;

		$columns = array();
		foreach ( array( 'leaderboard_opt_out', 'show_rank' ) as $key ) {
			if ( array_key_exists( $key, $changes ) ) {
				$columns[ $key ] = $changes[ $key ] ? 1 : 0;
			}
		}
		if ( isset( $changes['notification_mode'] ) && in_array( $changes['notification_mode'], self::NOTIFICATION_MODES, true ) ) {
			$columns['notification_mode'] = $changes['notification_mode'];
		}
		if ( array_key_exists( 'timezone', $changes ) ) {
			$columns['timezone'] = self::normalize_timezone( (string) $changes['timezone'] );
		}
		if ( $user_id <= 0 || ! $columns ) {
			return self::get( $user_id );
		}
		unset( self::$timezones[ $user_id ] );

		// Only the given columns, in one statement: two choices saved at once must not
		// overwrite each other, which a read-then-replace of the whole row does.
		// Table and column names go in as %i identifiers (column names are from the fixed list above).
		$names  = array_keys( $columns );
		$update = array();
		foreach ( $names as $name ) {
			array_push( $update, $name, $name );
		}
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (user_id, ' . implode( ', ', array_fill( 0, count( $names ), '%i' ) ) . ') VALUES (%d, ' . implode( ', ', array_fill( 0, count( $names ), '%s' ) ) . ') ON DUPLICATE KEY UPDATE ' . implode( ', ', array_fill( 0, count( $names ), '%i = VALUES(%i)' ) ), // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholder count follows count( $names ).
				array_merge( array( $wpdb->prefix . 'wb_gam_member_prefs' ), $names, array( $user_id ), array_values( $columns ), $update )
			)
		);

		// Leaving or rejoining the leaderboard must show on the next read, not after the cache expires.
		LeaderboardEngine::invalidate_cache();

		$prefs = self::get( $user_id );

		/**
		 * Fires after a member's gamification preferences are saved.
		 *
		 * @since 1.6.8
		 * @param int   $user_id Member.
		 * @param array $prefs   Saved preferences.
		 */
		do_action( 'wb_gam_member_prefs_saved', $user_id, $prefs );

		return $prefs;
	}

	/**
	 * The member's own controls for these choices, saved on change via REST.
	 *
	 * Shown on the member's own profile page and BuddyPress Achievements tab.
	 *
	 * Also bound to the public action `wb_gam_render_member_prefs`, so the argument is untyped: a
	 * host calling do_action() with no id gets the current member, never a TypeError.
	 *
	 * @param int|string $user_id Member (the current user); empty for the current user.
	 * @return void
	 */
	public static function render_controls( $user_id = 0 ): void {
		$user_id = (int) $user_id ? (int) $user_id : get_current_user_id();
		if ( $user_id <= 0 || get_current_user_id() !== $user_id ) {
			return;
		}

		wp_enqueue_script( 'wb-gam-member-prefs', WB_GAM_URL . 'assets/js/member-prefs.js', array( 'wb-gam-mount', 'wb-gam-rest' ), WB_GAM_VERSION, true );
		wp_enqueue_style( 'wb-gamification' );

		$prefs   = self::get( $user_id );
		$choices = array(
			'show_rank'           => array( $prefs['show_rank'], __( 'Show my level and points on my profile', 'wb-gamification' ) ),
			'leaderboard_opt_out' => array( ! $prefs['leaderboard_opt_out'], __( 'Show me on leaderboards', 'wb-gamification' ) ),
			'notification_mode'   => array( 'none' !== $prefs['notification_mode'], __( 'Email me about my rewards', 'wb-gamification' ) ),
		);

		printf(
			'<section class="wb-gam-profile-page__section wb-gam-profile-privacy wb-gam-member-prefs" data-rest-url="%s" data-rest-nonce="%s" data-error="%s" data-saved="%s">',
			esc_url( rest_url( 'wb-gamification/v1/members/' . $user_id . '/preferences' ) ),
			esc_attr( wp_create_nonce( 'wp_rest' ) ),
			esc_attr__( 'Could not save. Please try again.', 'wb-gamification' ),
			esc_attr__( 'Saved.', 'wb-gamification' )
		);
		echo '<fieldset class="wb-gam-member-prefs__set"><legend class="wb-gam-profile-privacy__label">' . esc_html__( 'Your gamification choices', 'wb-gamification' ) . '</legend>';
		foreach ( $choices as $key => $choice ) {
			printf(
				'<label class="wb-gam-member-prefs__choice"><input type="checkbox" name="%s" %s> %s</label>',
				esc_attr( $key ),
				checked( $choice[0], true, false ),
				esc_html( $choice[1] )
			);
		}
		echo '</fieldset>';
		printf(
			'<p class="wb-gam-member-prefs__zone"><label for="wb-gam-member-timezone">%s</label> <select id="wb-gam-member-timezone" name="timezone" data-saved-value="%s">%s</select></p>',
			esc_html__( 'Show times in', 'wb-gamification' ),
			esc_attr( $prefs['timezone'] ),
			// First option follows the site; the rest is core's own zone list. Core treats an empty selection as the site default.
			'<option value=""' . selected( '', $prefs['timezone'], false ) . '>' . esc_html__( 'The site\'s time zone', 'wb-gamification' ) . '</option>'
				// Core prepends its own empty "Select a city" option (and selects it when nothing is saved); ours replaces it.
				. preg_replace( array( '#<option[^>]*value=""[^>]*>[^<]*</option>#', '#<optgroup(?:(?!</optgroup>).)*?value="UTC[+-].*?</optgroup>#s' ), '', wp_timezone_choice( $prefs['timezone'] ), 1 ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds escaped option markup.
		);
		echo '<p class="wb-gam-profile-privacy__status" role="status" aria-live="polite"></p></section>';
	}
}
