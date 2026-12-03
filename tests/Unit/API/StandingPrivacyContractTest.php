<?php
/**
 * Every surface that shows another member's level or points honours "Show my level and points",
 * and a member who is not ranked yet is never shown as "#0" (Basecamp 10570384111).
 *
 * The rule itself (Privacy::can_view_standing) is covered elsewhere; this locks that each reader
 * asks it, so a new reader cannot quietly use the weaker public-profile check again.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\API;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
class StandingPrivacyContractTest extends TestCase {

	/**
	 * Source of one plugin file.
	 *
	 * @param string $path Path from the plugin root.
	 * @return string
	 */
	private function src( string $path ): string {
		return (string) file_get_contents( dirname( __DIR__, 3 ) . '/' . $path );
	}

	#[Test]
	public function the_level_route_asks_the_standing_rule(): void {
		$src  = $this->src( 'src/API/MembersController.php' );
		$body = substr( $src, (int) strpos( $src, 'public function get_level(' ), 900 );
		$this->assertStringContainsString( 'Privacy::can_view_standing( $user_id )', $body );
	}

	#[Test]
	public function blocks_that_show_a_members_standing_ask_the_standing_rule(): void {
		foreach ( array( 'member-points', 'level-progress', 'year-recap', 'cohort-rank' ) as $block ) {
			$src = $this->src( "src/Blocks/$block/render.php" );
			$this->assertStringContainsString( 'Privacy::can_view_standing( $wb_gam_user_id )', $src, $block );
			$this->assertStringNotContainsString( 'can_view_public_profile', $src, $block );
		}
	}

	#[Test]
	public function my_rank_answers_null_rather_than_0(): void {
		$this->assertStringContainsString( "'rank'           => (int) \$rank['rank'] > 0 ? (int) \$rank['rank'] : null,", $this->src( 'src/API/LeaderboardController.php' ) );
	}
}
