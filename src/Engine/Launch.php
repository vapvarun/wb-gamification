<?php
/**
 * WB Gamification - the Live / Not live switch.
 *
 * A community that adds gamification to a running site needs to configure and test it before
 * members meet it. While the site is Not live members earn nothing and see nothing; administrators
 * (and staff holding a plugin permission) earn and see everything, to test. One option, one rule,
 * one public question for other plugins: wb_gam_is_live().
 *
 * New installs start Not live. A site that already has the plugin (no option stored) is Live, so an
 * update never hides anything.
 *
 * @package WB_Gamification
 * @since   1.7.2
 */

namespace WBGam\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * The launch state and the places that ask about it.
 */
final class Launch {

	/**
	 * The one stored setting: '1' = Live, '0' = Not live. Absent = Live.
	 *
	 * @var string
	 */
	public const OPTION = 'wb_gam_live';

	/**
	 * Hook the two places that sit in front of everything else: block rendering and our REST routes.
	 *
	 * @return void
	 */
	public static function init(): void {
		// Last, because core's own pre_render_block callback returns null and would undo an earlier answer.
		add_filter( 'pre_render_block', array( __CLASS__, 'hold_block' ), PHP_INT_MAX, 2 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'hold_rest' ), 1, 3 );
	}

	/**
	 * A first install starts Not live, so the owner configures and tests before members meet it.
	 * A site that already has the plugin keeps working as it was, and a choice already made stays.
	 *
	 * @return void
	 */
	public static function start_not_live_on_first_install(): void {
		if ( '' === (string) get_option( 'wb_gam_db_version', '' ) && false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, '0' );
		}
	}

	/**
	 * Is the community open to members?
	 *
	 * @return bool
	 */
	public static function is_live(): bool {
		return '0' !== get_option( self::OPTION, '1' );
	}

	/**
	 * Open or close the community. Nothing is deleted either way.
	 *
	 * @param bool $live True to launch.
	 * @return void
	 */
	public static function set_live( bool $live ): void {
		update_option( self::OPTION, $live ? '1' : '0' );
		/**
		 * Fires when the owner launches or pauses the community.
		 *
		 * @since 1.7.2
		 * @param bool $live Whether the community is now live.
		 */
		do_action( 'wb_gam_launch_changed', $live );
	}

	/**
	 * Does this person test the site while it is Not live: an administrator, or staff holding any
	 * plugin permission (their admin screens must keep working)?
	 *
	 * @param int $user_id Person to test; 0 for the current visitor.
	 * @return bool
	 */
	public static function is_staff( int $user_id = 0 ): bool {
		$user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		foreach ( array_keys( Capabilities::labels() ) as $cap ) {
			if ( user_can( $user_id, $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * May the current visitor see member-facing gamification?
	 *
	 * @return bool
	 */
	public static function can_see(): bool {
		return self::is_live() || self::is_staff();
	}

	/**
	 * May this member earn?
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public static function can_earn( int $user_id ): bool {
		return self::is_live() || self::is_staff( $user_id );
	}

	/**
	 * Hold back our blocks (and with them every shortcode, which renders through them) from
	 * visitors while the site is Not live. The Hub says so in one line; the rest print nothing.
	 *
	 * @param string|null          $pre          Pre-rendered content, null to render normally.
	 * @param array<string, mixed> $parsed_block The block being rendered.
	 * @return string|null
	 */
	public static function hold_block( $pre, $parsed_block ) {
		$name = (string) ( $parsed_block['blockName'] ?? '' );
		if ( 0 !== strpos( $name, 'wb-gamification/' ) || self::can_see() ) {
			return $pre;
		}
		if ( 'wb-gamification/hub' === $name ) {
			return '<p class="wb-gam-not-live">' . esc_html__( 'Rewards are not open yet. Check back soon.', 'wb-gamification' ) . '</p>';
		}
		return '';
	}

	/**
	 * Answer every request to our REST namespace with "not open yet" for visitors while Not live.
	 * Abilities and API keys run through these routes as the user they act for, so they follow too.
	 *
	 * @param mixed            $result  Response so far.
	 * @param mixed            $server  REST server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function hold_rest( $result, $server, $request ) {
		if ( null !== $result || 0 !== strpos( (string) $request->get_route(), '/wb-gamification/v1' ) || self::can_see() ) {
			return $result;
		}
		return new \WP_Error(
			'wb_gam_not_live',
			__( 'Rewards are not open yet.', 'wb-gamification' ),
			array( 'status' => 403 )
		);
	}
}
