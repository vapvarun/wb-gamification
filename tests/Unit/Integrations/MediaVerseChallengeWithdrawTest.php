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

	use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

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
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * The challenge entry trigger from the manifest.
	 *
	 * @return array<string, mixed>
	 */
	private function trigger(): array {
		$manifest = include dirname( __DIR__, 3 ) . '/integrations/wpmediaverse.php';
		$trigger  = null;
		foreach ( (array) ( $manifest['triggers'] ?? array() ) as $t ) {
			if ( 'mvs_challenge_participate' === $t['id'] ) {
				$trigger = $t;
			}
		}
		$this->assertNotNull( $trigger, 'mvs_challenge_participate trigger missing' );
		return $trigger;
	}

	/**
	 * Entry rows by media id, as the database holds them after a withdraw.
	 *
	 * @param string[] $live Media ids that still have an entry.
	 */
	private function entries( array $live ): void {
		$GLOBALS['wpdb']         = \Mockery::mock();
		$GLOBALS['wpdb']->prefix = 'wp_';
		$GLOBALS['wpdb']->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql, $id ) => (string) $id );
		$GLOBALS['wpdb']->shouldReceive( 'get_var' )->andReturnUsing( static fn( $id ) => in_array( $id, $live, true ) ? '101' : null );
	}

	#[Test]
	public function withdrawing_an_entry_reverses_the_award_for_its_photo(): void {
		$trigger = $this->trigger();
		$this->entries( array() );
		$this->assertArrayHasKey( 'mvs_challenge_entry_withdrawn', $trigger['reverse_on'] );

		// Hook args: challenge 35, member 563, photo 677, entry 101. Keyed like once_per_object.
		$this->assertSame( 677, $trigger['reverse_on']['mvs_challenge_entry_withdrawn']( 35, 563, 677, 101 ) );
		$this->assertSame( 677, $trigger['once_per_object']( 35, 563, 677 ) );
	}

	#[Test]
	public function restoring_a_photo_pays_back_only_while_it_still_has_an_entry(): void {
		$restore = $this->trigger()['restore_on']['mvs_media_restored'];

		$this->entries( array( '677' ) );

		$this->assertSame( 677, $restore( 677 ), 'A live entry is paid back.' );
		$this->assertSame( 0, $restore( 678 ), 'A withdrawn entry is not paid back by trashing and restoring its photo.' );
	}

	#[Test]
	public function withdrawing_one_of_two_entries_of_a_photo_keeps_the_points(): void {
		$this->entries( array( '677' ) );
		$withdrawn = $this->trigger()['reverse_on']['mvs_challenge_entry_withdrawn'];

		$this->assertSame( 0, $withdrawn( 35, 563, 677, 101 ) );
	}
}
