<?php
/**
 * Members read an action's description under How to earn, so it never names code.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Integrations;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
class ManifestDescriptionsTest extends TestCase {

	#[Test]
	public function no_description_names_code(): void {
		$found = array();
		$read  = 0;
		foreach ( glob( dirname( __DIR__, 3 ) . '/integrations/{,contrib/}*.php', GLOB_BRACE ) as $file ) {
			preg_match_all( "/'description'\s*=>.*?__\(\s*'((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents( $file ), $m );
			$read += count( $m[1] );
			foreach ( $m[1] as $text ) {
				// A class or method, a hook or function name, or a word only developers and owners use. Limits are sent as their own fields.
				if ( preg_match( '/[a-z]+_[a-z]+|::|\(\)|\w+(Service|Controller|Engine)\b|\b(upstream|callback|hook|transition|fires|this event)\b|farming|\b(spam|TL\d|actor|cooldown|daily cap)\b/i', $text ) ) {
					$found[] = basename( $file ) . ': ' . $text;
				}
			}
		}

		$this->assertGreaterThan( 90, $read, 'The pattern must still find the descriptions.' );
		$this->assertSame( array(), $found );
	}
}
