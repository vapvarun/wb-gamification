<?php
/**
 * Withdrawing a MediaVerse challenge entry takes back its participation points
 * (Basecamp 10611646008).
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Integrations;

use Brain\Monkey;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
class MediaVerseChallengeWithdrawTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		foreach ( array( 'MVS_VERSION', 'MVS_PRO_VERSION' ) as $constant ) {
			if ( ! defined( $constant ) ) {
				define( $constant, '2.8.1-test' );
			}
		}
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function withdrawing_an_entry_reverses_the_award_for_its_photo(): void {
		$manifest = include dirname( __DIR__, 3 ) . '/integrations/wpmediaverse.php';
		$trigger  = null;
		foreach ( (array) ( $manifest['triggers'] ?? array() ) as $t ) {
			if ( 'mvs_challenge_participate' === $t['id'] ) {
				$trigger = $t;
			}
		}
		$this->assertNotNull( $trigger, 'mvs_challenge_participate trigger missing' );
		$this->assertArrayHasKey( 'mvs_challenge_entry_withdrawn', $trigger['reverse_on'] );

		// Hook args: challenge 35, member 563, photo 677, entry 101. Keyed like once_per_object.
		$this->assertSame( 677, $trigger['reverse_on']['mvs_challenge_entry_withdrawn']( 35, 563, 677, 101 ) );
		$this->assertSame( 677, $trigger['once_per_object']( 35, 563, 677 ) );
	}
}
