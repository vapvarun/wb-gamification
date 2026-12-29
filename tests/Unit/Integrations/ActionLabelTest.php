<?php
/**
 * One label per action id on every surface (card 10344406246).
 *
 * Jetonomy's mirrored reputation ids are awarded without being registered actions, so the toast
 * said "Points awarded" and the history showed a title-cased id. Both now read the one resolver.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Integrations;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\Registry;
use WBGam\Integrations\Jetonomy\JetonomyIntegration;

#[CoversClass( \WBGam\Integrations\Jetonomy\JetonomyIntegration::class )]
#[CoversMethod( \WBGam\Integrations\Jetonomy\JetonomyIntegration::class, 'label' )]
#[CoversMethod( \WBGam\Engine\Registry::class, 'label_for' )]
class ActionLabelTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg( 1 );
		// Route the resolver's filter to the integration, as add_filter() would.
		Functions\when( 'apply_filters' )->alias(
			static fn( $hook, $value, ...$args ) => 'wb_gam_action_label' === $hook ? JetonomyIntegration::label( $value, ...$args ) : $value
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function forum_awards_read_as_what_happened(): void {
		$this->assertSame( 'Replied in the forum', Registry::label_for( 'jetonomy_reply_created' ) );
		$this->assertSame( 'Your forum post was upvoted', Registry::label_for( 'jetonomy_reply_upvoted' ) );
		$this->assertSame( 'Your forum post was downvoted (reversed)', Registry::label_for( 'jetonomy_post_downvoted_revoked' ) );
		$this->assertSame( 'Earned a forum badge', Registry::label_for( 'jetonomy_pro_badge_earned' ), 'Pre-1.6.5 double-award rows still read.' );
		$this->assertSame( 'Forum badge removed', Registry::label_for( 'jetonomy_badge_revoked' ), 'A reason Jetonomy named _revoked is not read as a reversal.' );
	}

	#[Test]
	public function other_ids_are_left_to_the_fallback(): void {
		$this->assertSame( '', JetonomyIntegration::label( '', 'jetonomy_something_new' ), 'Unknown forum reasons are not guessed.' );
		$this->assertSame( '', JetonomyIntegration::label( '', 'wp_publish_post' ), 'Other plugins\' ids are not touched.' );
		$this->assertSame( 'Named elsewhere', JetonomyIntegration::label( 'Named elsewhere', 'jetonomy_reply_created' ), 'A label another filter set wins.' );
		$this->assertSame( 'Jetonomy Something New', Registry::label_for( 'jetonomy_something_new' ) );
	}

	#[Test]
	public function engine_awarded_ids_have_translatable_labels(): void {
		// Every id the engine awards itself: none may fall back to the title-cased id, which
		// is not a translatable string ("Login Bonus" stayed English on a Spanish site).
		$ids = array( 'login_bonus', 'streak_milestone', 'challenge_completed', 'community_challenge_completed', 'level_up', 'badge_earned', 'points_redeemed', 'redemption_refund', 'kudos_revoked', 'manual_bulk_award', 'manual_admin_reset', 'points_decay' );
		foreach ( $ids as $id ) {
			$this->assertNotSame( ucwords( str_replace( '_', ' ', $id ) ), Registry::label_for( $id ), "$id must come from a translatable built-in label" );
		}
		$this->assertSame( 'Daily login bonus', Registry::label_for( 'login_bonus' ) );
	}

	#[Test]
	public function a_site_can_rename_any_reason_through_the_filter(): void {
		\Brain\Monkey\Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value, ...$args ) {
				if ( 'wb_gam_action_label' !== $hook ) {
					return $value;
				}
				return 'login_bonus' === $args[0] ? 'Daily check-in' : JetonomyIntegration::label( $value, ...$args );
			}
		);
		$this->assertSame( 'Daily check-in', Registry::label_for( 'login_bonus' ), 'A built-in label can be renamed.' );
		$this->assertSame( 'Streak milestone', Registry::label_for( 'streak_milestone' ), 'Ids the filter does not handle keep their label.' );
		$this->assertSame( 'Replied in the forum', Registry::label_for( 'jetonomy_reply_created' ), 'Integrations still name their ids.' );
	}

	#[Test]
	public function removed_actions_keep_their_names_in_history(): void {
		// Card 10519284489: points from actions removed in 1.6.8 read "Bn Dm Sent" in history.
		$this->assertSame( 'Send a direct message', Registry::label_for( 'bn_dm_sent' ) );
		$this->assertSame( 'Start a Jetonomy conversation', Registry::label_for( 'jetonomy_pro_conversation_created' ) );
		$this->assertSame( 'Upload media (content removed)', Registry::label_for( 'bp_media_upload_removed' ) );
	}

	/**
	 * Starter badges and challenges name actions of integrations that may be inactive.
	 */
	#[Test]
	public function inactive_integration_actions_keep_their_names(): void {
		$this->assertSame( 'Post an activity update', Registry::label_for( 'bp_activity_update' ) );
		$this->assertSame( 'Create a post', Registry::label_for( 'bn_post_created' ) );
	}

	/**
	 * History says what happened, the earning guide says what to do.
	 */
	#[Test]
	public function history_reads_in_the_past_tense(): void {
		$this->assertSame( 'Created a post', Registry::label_for( 'bn_post_created', true ) );
		$this->assertSame( 'Created a post (content removed)', Registry::label_for( 'bn_post_created_removed', true ) );
		$this->assertSame( 'Daily login bonus', Registry::label_for( 'login_bonus', true ), 'Ids already named as events keep their label.' );
		$this->assertSame( 'Replied in the forum', Registry::label_for( 'jetonomy_reply_created', true ) );
	}

	/**
	 * A cancelled registration removed no content, so the row may not say it did.
	 */
	#[Test]
	public function a_reversal_without_content_says_what_happened(): void {
		$this->assertSame( 'Registration cancelled', Registry::label_for( 'evnm_rsvp_going_removed', true ) );
		$this->assertSame( 'Unfollowed an event or organizer', Registry::label_for( 'evnm_follow_removed', true ) );
		$this->assertSame( 'Bookmark removed', Registry::label_for( 'bn_post_bookmarked_removed', true ) );
		$this->assertSame( 'Enrollment ended', Registry::label_for( 'learnomy_student_enrolled_removed' ) );
	}

	/**
	 * Every bundled action has its past form, so a new manifest entry cannot bring the instruction back into history.
	 */
	#[Test]
	public function every_bundled_action_has_a_past_form(): void {
		$done    = ( new \ReflectionMethod( Registry::class, 'done_labels' ) )->invoke( null );
		$root    = dirname( ( new \ReflectionClass( Registry::class ) )->getFileName(), 3 ) . '/integrations';
		$missing = array();
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( preg_match_all( "/'id'\s*=>\s*'([a-z0-9_]+)',\s*'label'/", (string) file_get_contents( (string) $file ), $m ) ) {
				$missing = array_merge( $missing, array_diff( $m[1], array_keys( $done ) ) );
			}
		}
		$this->assertSame( array( 'give_campaign_goal_reached' ), array_values( $missing ), 'Only an action already named as an event may be left out.' );
	}
}
