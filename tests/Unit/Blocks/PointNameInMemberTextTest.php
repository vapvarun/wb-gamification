<?php
/**
 * Member-facing block text uses the site's own name for points (1.7.1, Basecamp 10571469903).
 *
 * An owner who renames points to "Stars" saw "ways to earn points" and "Your recent point
 * activity" on the hub. Every block render template now takes the name from PointTypeService,
 * so no translatable string in a render.php may spell the word out.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Blocks;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class PointNameInMemberTextTest extends TestCase {

	#[Test]
	public function no_block_render_template_spells_out_points(): void {
		$root  = dirname( __DIR__, 3 ) . '/src/Blocks';
		$found = array();
		foreach ( glob( $root . '/*/render.php' ) as $file ) {
			$code = (string) file_get_contents( $file );
			if ( preg_match_all( "/\\b(?:__|_e|_x|_n|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\\(\\s*'([^']*\\b[Pp]oints?\\b[^']*)'/", $code, $m ) ) {
				foreach ( $m[1] as $text ) {
					$found[] = basename( dirname( $file ) ) . ': ' . $text;
				}
			}
		}
		$this->assertSame( array(), $found, 'Use PointTypeService::name_for()/name_in_sentence() for the site\'s point name' );
	}
}
