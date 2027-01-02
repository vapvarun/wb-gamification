<?php
/**
 * The site admin's email about a reward to hand over: on by default, and a member's own choice never stops it.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\TransactionalEmailEngine;

#[CoversClass( TransactionalEmailEngine::class )]
class ManualRedemptionEmailTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_only_emails_somebody_waits_for_start_switched_on(): void {
		Functions\when( 'get_option' )->alias( static fn( $name, $fallback = false ) => $fallback );

		foreach ( array( TransactionalEmailEngine::ADMIN_SLUG, 'reward_ready', 'credential_expired' ) as $slug ) {
			$this->assertTrue( TransactionalEmailEngine::is_switched_on( $slug ), $slug );
		}
		foreach ( array( 'level_up', 'badge_earned', 'challenge_completed', 'redemption' ) as $slug ) {
			$this->assertFalse( TransactionalEmailEngine::is_switched_on( $slug ), $slug );
		}
	}

	public function test_the_owner_can_switch_it_off(): void {
		Functions\when( 'get_option' )->justReturn( '0' );

		$this->assertFalse( TransactionalEmailEngine::is_enabled( TransactionalEmailEngine::ADMIN_SLUG, 7 ) );
	}

	public function test_the_members_choice_is_not_even_read_for_it(): void {
		Functions\when( 'get_option' )->alias( static fn( $name, $fallback = false ) => $fallback );
		// No $wpdb and no cache here: reading the member's preferences would be a fatal error.
		$this->assertTrue( TransactionalEmailEngine::is_enabled( TransactionalEmailEngine::ADMIN_SLUG, 7 ) );
	}
}
