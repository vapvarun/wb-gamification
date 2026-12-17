<?php
/**
 * A revoked kudos must not use up the giver's daily points slot or start the per-receiver cooldown
 * (1.7.2, Basecamp 10574975538).
 *
 * KudosEngine::revoke() only sets `revoked_at` and appends negative ledger rows; the original positive
 * rows stay. The two guards below counted the revoked kudos anyway, so with a daily limit of 1 the giver
 * lost that day's slot (and the same receiver stayed blocked for the hour) after the points had been
 * returned. The hard spam ceiling (get_daily_sent_count) deliberately keeps counting revoked kudos: a
 * revoke is moderation evidence of abuse, not a reason to allow more sends.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\KudosEngine;

/**
 * Pins the SQL each kudos guard sends, since the count itself comes from the database.
 */
class KudosRevokedLimitTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Every query the engine ran in the current test.
	 *
	 * @var string[]
	 */
	private array $queries = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'current_time' )->alias( static fn( $type, $gmt = 0 ) => 'timestamp' === $type ? strtotime( '2026-09-26 12:00:00 UTC' ) : '2026-09-26 12:00:00' );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		Functions\when( 'get_option' )->returnArg( 2 );
		Functions\when( 'apply_filters' )->returnArg( 2 );

		$this->queries = array();
		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( fn( $q ) => $q );
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			function ( $q ) {
				$this->queries[] = $q;
				return 0;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Whether the last query excludes revoked kudos.
	 */
	private function excludes_revoked(): bool {
		return 1 === preg_match( '/revoked_at\s+IS\s+NULL/i', (string) end( $this->queries ) );
	}

	#[Test]
	public function a_revoked_kudos_does_not_use_the_daily_points_slot(): void {
		KudosEngine::points_kudos_sent_today( 1 );
		$this->assertTrue( $this->excludes_revoked(), 'points_kudos_sent_today() must skip revoked kudos.' );
	}

	#[Test]
	public function a_revoked_kudos_does_not_start_the_receiver_cooldown(): void {
		KudosEngine::has_recent_kudos_to_receiver( 1, 2, 3600 );
		$this->assertTrue( $this->excludes_revoked(), 'has_recent_kudos_to_receiver() must skip revoked kudos.' );
	}

	#[Test]
	public function the_hard_spam_ceiling_still_counts_revoked_kudos(): void {
		KudosEngine::get_daily_sent_count( 1 );
		$this->assertFalse( $this->excludes_revoked(), 'The spam brake keeps counting every kudos sent, revoked or not.' );
	}
}
