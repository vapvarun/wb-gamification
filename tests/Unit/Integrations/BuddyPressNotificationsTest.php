<?php
/**
 * BuddyPress bell rows: every community event writes one row with its own words,
 * and BuddyPress can render it (Basecamp 10572468946).
 *
 * Before 1.7.1 badge, level, challenge, kudos and streak events wrote no row, and the
 * rows four engines did write had no registered component, so BuddyPress showed nothing.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Integrations;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\CommunityNotifications;
use WBGam\Integrations\BuddyPressNotifications;

#[CoversClass( BuddyPressNotifications::class )]
class BuddyPressNotificationsTest extends TestCase {

	/** @var array<int, array> Rows written, by id. */
	private array $rows = array();

	/** @var array<int, array<string, string>> Row meta, by id. */
	private array $meta = array();

	/** @var string|null The member's saved notification mode, null for no saved row. */
	private ?string $mode = null;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		if ( ! defined( 'ARRAY_A' ) ) {
			define( 'ARRAY_A', 'ARRAY_A' );
		}
		$this->rows = array();
		$this->meta = array();
		$this->mode = null;

		Functions\when( 'bp_is_active' )->alias( static fn( $c ) => 'notifications' === $c );
		// Other tests define BUDDYNEXT_VERSION for the whole run, so switch the bridge on through its filter.
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'wb_gam_bp_notifications_enabled' === $hook ? true : $value );
		Functions\when( 'bp_core_current_time' )->justReturn( '2026-12-03 10:00:00' );
		Functions\when( 'bp_notifications_add_notification' )->alias(
			function ( array $args ) {
				$id                = count( $this->rows ) + 1;
				$this->rows[ $id ] = $args;
				return $id;
			}
		);
		Functions\when( 'bp_notifications_update_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ $id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'bp_notifications_get_meta' )->alias( fn( $id, $key ) => $this->meta[ $id ][ $key ] ?? '' );
		Functions\when( 'bp_notifications_delete_notifications_by_item_id' )->alias(
			function ( $user, $item, $component, $action ) {
				foreach ( $this->rows as $id => $row ) {
					if ( $row['user_id'] === $user && $row['item_id'] === $item && $row['component_action'] === $action ) {
						unset( $this->rows[ $id ] );
					}
				}
				return true;
			}
		);
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();

		global $wpdb;
		$wpdb         = \Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( fn( $q ) => $q );
		$wpdb->shouldReceive( 'get_row' )->andReturnUsing(
			fn() => null === $this->mode ? null : array( 'leaderboard_opt_out' => 0, 'show_rank' => 1, 'notification_mode' => $this->mode )
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		\Mockery::close();
		parent::tearDown();
	}

	private function badge_payload( array $over = array() ): array {
		return array_merge(
			array(
				'recipient_id' => 7,
				'type'         => 'badge_awarded',
				'actor_id'     => 0,
				'object_type'  => 'badge',
				'object_id'    => 123,
				'message'      => 'You earned a new badge: Newcomer.',
				'url'          => 'https://example.test/members/seven/',
				'group_key'    => 'badge_awarded_newcomer',
				'renotify'     => true,
			),
			$over
		);
	}

	#[Test]
	public function a_badge_event_writes_one_row_that_renders_its_own_words_and_link(): void {
		BuddyPressNotifications::on_created( $this->badge_payload() );

		$this->assertCount( 1, $this->rows );
		$row = $this->rows[1];
		$this->assertSame( 'wb_gamification', $row['component_name'] );
		$this->assertSame( 'badge_awarded', $row['component_action'] );
		$this->assertSame( 7, $row['user_id'] );

		$object = BuddyPressNotifications::format( 'badge_awarded', 123, 0, 1, 'object', 'badge_awarded', 'wb_gamification', 1 );
		$this->assertSame( 'You earned a new badge: Newcomer.', $object['text'] );
		$this->assertSame( 'https://example.test/members/seven/', $object['link'] );

		$this->assertSame(
			'<a href="https://example.test/members/seven/">You earned a new badge: Newcomer.</a>',
			BuddyPressNotifications::format( 'badge_awarded', 123, 0, 1, 'string', 'badge_awarded', 'wb_gamification', 1 )
		);
	}

	#[Test]
	public function a_revoked_kudos_takes_its_own_row_and_nobody_elses(): void {
		Functions\when( 'bp_notifications_delete_all_notifications_by_type' )->alias(
			function ( $item, $component, $action ) {
				$this->rows = array_filter( $this->rows, static fn( $row ) => $row['item_id'] !== $item || $row['component_action'] !== $action );
			}
		);
		Functions\stubTranslationFunctions();
		Functions\when( 'get_userdata' )->justReturn( false );
		Functions\when( 'home_url' )->justReturn( 'https://example.test/' );
		Functions\when( 'bp_members_get_user_url' )->justReturn( 'https://example.test/' );
		Functions\when( 'do_action' )->alias(
			static function ( $hook, ...$args ) {
				if ( 'wb_gam_notification_created' === $hook ) {
					BuddyPressNotifications::on_created( ...$args );
				} elseif ( 'wb_gam_community_notification_removed' === $hook ) {
					BuddyPressNotifications::on_removed( ...$args );
				}
			}
		);

		// Kudos 9 goes to member 7, kudos 10 to member 9: the id of the first is the other member's id.
		CommunityNotifications::on_kudos_given( 3, 7, '', 9 );
		CommunityNotifications::on_kudos_given( 3, 9, '', 10 );
		$this->assertCount( 2, $this->rows );
		CommunityNotifications::on_kudos_revoked( 9 );

		$this->assertSame( array( 9 ), array_column( $this->rows, 'user_id' ) );
	}

	#[Test]
	public function the_component_is_registered_so_buddypress_lists_the_rows(): void {
		$this->assertContains( 'wb_gamification', BuddyPressNotifications::register_component( array( 'activity' ) ) );
	}

	#[Test]
	public function other_components_are_left_alone(): void {
		$this->assertSame( 'kept', BuddyPressNotifications::format( 'kept', 1, 0, 1, 'string', 'new_at_mention', 'activity', 9 ) );
	}

	#[Test]
	public function a_member_who_chose_no_notifications_gets_no_row(): void {
		$this->mode = 'none';
		BuddyPressNotifications::on_created( $this->badge_payload() );
		$this->assertCount( 0, $this->rows );
	}

	#[Test]
	public function an_excluded_member_gets_no_row(): void {
		Functions\when( 'get_user_meta' )->justReturn( '1' );
		BuddyPressNotifications::on_created( $this->badge_payload() );
		$this->assertCount( 0, $this->rows );
	}

	#[Test]
	public function no_row_when_buddynext_shows_these_events_itself(): void {
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'wb_gam_bp_notifications_enabled' === $hook ? false : $value );
		BuddyPressNotifications::on_created( $this->badge_payload() );
		$this->assertCount( 0, $this->rows );
	}

	#[Test]
	public function a_running_notice_replaces_its_unread_row(): void {
		$record = array(
			'type'      => 'personal_record',
			'object_id' => 0,
			'message'   => 'New personal best this week: 40 points.',
			'renotify'  => false,
		);
		BuddyPressNotifications::on_created( $this->badge_payload( $record ) );
		BuddyPressNotifications::on_created( $this->badge_payload( array( 'message' => 'New personal best this week: 55 points.' ) + $record ) );

		$this->assertCount( 1, $this->rows, 'One row per running notice, not one per fire.' );
	}

	#[Test]
	public function grouped_rows_and_old_rows_without_words_still_read_as_sentences(): void {
		Functions\stubTranslationFunctions();
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => (string) $n );
		Functions\when( 'bp_loggedin_user_id' )->justReturn( 7 );
		Functions\when( 'home_url' )->justReturn( 'https://example.test/' );
		Functions\when( 'bp_members_get_user_url' )->justReturn( 'https://example.test/members/seven/' );
		$this->assertSame( '3 new updates: Badges earned', BuddyPressNotifications::format( '', 0, 0, 3, 'object', 'badge_awarded', 'wb_gamification', 99 )['text'] );
		$this->assertSame( 'You are #4 on this week\'s leaderboard.', BuddyPressNotifications::format( '', 4, 20, 1, 'object', 'weekly_rank_nudge', 'wb_gamification', 98 )['text'] );
	}
}
