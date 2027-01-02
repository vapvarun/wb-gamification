<?php
/**
 * BuddyPress bell rows for WB Gamification.
 *
 * The one writer and the one reader of this plugin's BuddyPress notifications.
 * Every community event (badge, level, challenge, kudos, streak, record,
 * expired credential and the rest) already funnels through one hook,
 * `wb_gam_notification_created`, carrying the member's own words and link
 * (see CommunityNotifications). This class turns that payload into a
 * BuddyPress row, keeps the words and link on the row's meta, and renders the
 * row in the bell and on the Notifications screen. The two nudges that are not
 * community events (weekly rank, close to the next level) write through add().
 *
 * Before 1.7.1 four engines wrote rows under the `wb_gamification` component
 * with nothing registered to render them, and the documented events wrote no
 * row at all (Basecamp 10572468946).
 *
 * @package WB_Gamification
 * @since   1.7.1
 */

namespace WBGam\Integrations;

use WBGam\Engine\CommunityNotifications;
use WBGam\Engine\MemberPrefs;
use WBGam\Engine\PointsEngine;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- bp_* hooks are BuddyPress's; wb_gam_* is this plugin's documented prefix.

/**
 * Writes and renders this plugin's BuddyPress notifications.
 */
final class BuddyPressNotifications {

	public const COMPONENT = 'wb_gamification';

	private const META_TEXT = 'wb_gam_text';
	private const META_LINK = 'wb_gam_link';

	/**
	 * Which rows a removed community object takes with it, by its object type.
	 */
	private const REMOVED_WITH = array(
		'badge' => array( 'badge_awarded', 'credential_expired' ),
		'kudos' => array( 'kudos_received' ),
	);

	/**
	 * Hook in. Cheap when BuddyPress is absent: nothing here runs until BuddyPress or an event calls it.
	 */
	public static function boot(): void {
		add_filter( 'bp_notifications_get_registered_components', array( __CLASS__, 'register_component' ) );
		add_filter( 'bp_notifications_get_notifications_for_user', array( __CLASS__, 'format' ), 10, 8 );
		add_action( 'bp_nouveau_notifications_init_filters', array( __CLASS__, 'register_filters' ) );
		add_action( 'wb_gam_notification_created', array( __CLASS__, 'on_created' ) );
		add_action( 'wb_gam_community_notification_removed', array( __CLASS__, 'on_removed' ), 10, 2 );
	}

	/**
	 * Whether this plugin writes BuddyPress rows on this site.
	 *
	 * Off without BuddyPress Notifications, and off when BuddyNext is active: BuddyNext
	 * already shows the same events in its own bell, so a second row would be a duplicate.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		$on = function_exists( 'bp_is_active' ) && bp_is_active( 'notifications' ) && ! defined( 'BUDDYNEXT_VERSION' );

		/**
		 * Whether WB Gamification writes its own BuddyPress notifications.
		 *
		 * @since 1.7.1
		 * @param bool $on Default: BuddyPress Notifications active and BuddyNext not active.
		 */
		return (bool) apply_filters( 'wb_gam_bp_notifications_enabled', $on && \WBGam\Engine\Launch::is_live() );
	}

	/**
	 * Register the component so BuddyPress lists and renders its rows.
	 *
	 * @param array $components Registered component names.
	 * @return array
	 */
	public static function register_component( $components ): array {
		$components   = (array) $components;
		$components[] = self::COMPONENT;
		return array_values( array_unique( $components ) );
	}

	/**
	 * List each row type in the Notifications screen's "filter by" menu (BuddyPress Nouveau).
	 */
	public static function register_filters(): void {
		if ( ! function_exists( 'bp_nouveau_notifications_register_filter' ) ) {
			return;
		}
		$labels                      = wp_list_pluck( CommunityNotifications::filter_types( array() ), 'label' );
		$labels['weekly_rank_nudge'] = __( 'Weekly rank', 'wb-gamification' );
		$labels['retention_nudge']   = __( 'Close to the next level', 'wb-gamification' );
		foreach ( $labels as $action => $label ) {
			bp_nouveau_notifications_register_filter(
				array(
					'id'       => $action,
					'label'    => $label,
					'position' => 200,
				)
			);
		}
	}

	/**
	 * Write one row for a community event payload (see CommunityNotifications::notify()).
	 *
	 * @param array $payload Contract payload.
	 */
	public static function on_created( $payload ): void {
		$payload = (array) $payload;
		self::add(
			(int) ( $payload['recipient_id'] ?? 0 ),
			(string) ( $payload['type'] ?? '' ),
			// One BuddyPress row is one event, so a collected notice is stored under its item: on_removed() looks for that id.
			(int) ( $payload['item_id'] ?? $payload['object_id'] ?? 0 ),
			(int) ( $payload['actor_id'] ?? 0 ),
			(string) ( $payload['message'] ?? '' ),
			(string) ( $payload['url'] ?? '' ),
			! isset( $payload['renotify'] ) || (bool) $payload['renotify']
		);
	}

	/**
	 * A badge definition or a kudos was removed: its rows go too.
	 *
	 * @param string $object_type 'badge' | 'kudos' | ….
	 * @param int    $object_id   Object id as the payload carried it.
	 */
	public static function on_removed( $object_type, $object_id ): void {
		if ( ! function_exists( 'bp_notifications_delete_all_notifications_by_type' ) ) {
			return;
		}
		foreach ( self::REMOVED_WITH[ (string) $object_type ] ?? array() as $action ) {
			bp_notifications_delete_all_notifications_by_type( (int) $object_id, self::COMPONENT, $action );
		}
	}

	/**
	 * Add a bell row for a member, with the words and link it shows.
	 *
	 * @param int    $user_id   Recipient.
	 * @param string $action    Row type (the contract type, or a nudge name).
	 * @param int    $item_id   Object id, 0 when the type has none.
	 * @param int    $secondary Secondary id (the acting member, or a nudge number).
	 * @param string $text      Plain, translated sentence in the member's language.
	 * @param string $link      Where the row links.
	 * @param bool   $renotify  False for a running notice: it replaces the member's unread row of the same kind.
	 * @return int Row id, or 0 when nothing was written.
	 */
	public static function add( int $user_id, string $action, int $item_id, int $secondary, string $text, string $link, bool $renotify = true ): int {
		if ( $user_id <= 0 || '' === $action || '' === $text || ! self::enabled() ) {
			return 0;
		}
		// The member's own choices: excluded members are outside gamification, and "no notifications" means none.
		if ( PointsEngine::is_excluded_user( $user_id ) || 'none' === MemberPrefs::get( $user_id )['notification_mode'] ) {
			return 0;
		}

		if ( ! $renotify ) {
			bp_notifications_delete_notifications_by_item_id( $user_id, $item_id, self::COMPONENT, $action );
		}

		$id = (int) bp_notifications_add_notification(
			array(
				'user_id'           => $user_id,
				'item_id'           => $item_id,
				'secondary_item_id' => $secondary,
				'component_name'    => self::COMPONENT,
				'component_action'  => $action,
				'date_notified'     => bp_core_current_time(),
				'is_new'            => 1,
				'allow_duplicate'   => true, // A second streak milestone or badge is news, not a duplicate.
			)
		);
		if ( $id > 0 ) {
			bp_notifications_update_meta( $id, self::META_TEXT, $text );
			bp_notifications_update_meta( $id, self::META_LINK, '' !== $link ? $link : CommunityNotifications::notification_url( $user_id ) );
		}
		return $id;
	}

	/**
	 * Render a row for BuddyPress (bell, toolbar and the Notifications screen).
	 *
	 * @param mixed  $content   What an earlier filter returned.
	 * @param int    $item_id   Row item id.
	 * @param int    $secondary Row secondary id.
	 * @param int    $total     Rows of this type grouped together.
	 * @param string $format    'string' or 'object'.
	 * @param string $action    Row type.
	 * @param string $component Component name.
	 * @param int    $id        Row id.
	 * @return mixed
	 */
	public static function format( $content, $item_id = 0, $secondary = 0, $total = 1, $format = 'string', $action = '', $component = '', $id = 0 ) {
		if ( self::COMPONENT !== $component ) {
			return $content;
		}

		$total = (int) $total;
		$text  = $total > 1 ? '' : (string) bp_notifications_get_meta( (int) $id, self::META_TEXT );
		$link  = (string) bp_notifications_get_meta( (int) $id, self::META_LINK );
		if ( '' === $text ) {
			$text = self::fallback_text( (string) $action, (int) $item_id, $total );
		}
		if ( '' === $link ) {
			$link = CommunityNotifications::notification_url( bp_loggedin_user_id() );
		}

		if ( 'object' === $format ) {
			return array(
				'text' => $text,
				'link' => $link,
			);
		}
		return '<a href="' . esc_url( $link ) . '">' . esc_html( $text ) . '</a>';
	}

	/**
	 * Words for a grouped row, or a row written before 1.7.1 with no words of its own.
	 *
	 * @param string $action  Row type.
	 * @param int    $item_id Row item id.
	 * @param int    $total   Rows grouped together.
	 * @return string
	 */
	private static function fallback_text( string $action, int $item_id, int $total ): string {
		if ( 'weekly_rank_nudge' === $action && $item_id > 0 && $total <= 1 ) {
			/* translators: %s: the member's rank this week. */
			return sprintf( __( 'You are #%s on this week\'s leaderboard.', 'wb-gamification' ), number_format_i18n( $item_id ) );
		}

		$types = CommunityNotifications::filter_types( array() );
		$label = (string) ( $types[ $action ]['label'] ?? '' );
		if ( '' === $label && str_starts_with( $action, 'personal_record' ) ) {
			$label = (string) ( $types['personal_record']['label'] ?? '' );
		}
		if ( '' === $label ) {
			$label = __( 'Achievements', 'wb-gamification' );
		}

		return $total > 1
			/* translators: 1: number of updates, 2: kind of update, e.g. "Badges earned". */
			? sprintf( _n( '%1$s new update: %2$s', '%1$s new updates: %2$s', $total, 'wb-gamification' ), number_format_i18n( $total ), $label )
			/* translators: %s: kind of update, e.g. "Badges earned". */
			: sprintf( __( 'New update: %s', 'wb-gamification' ), $label );
	}
}
