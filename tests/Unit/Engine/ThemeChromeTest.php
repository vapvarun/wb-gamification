<?php
/**
 * The /u/ profile and badge-share pages draw the theme's own chrome: get_header()/get_footer()
 * on a classic theme, the header and footer template parts on a block theme (Basecamp 10570385629).
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\ThemeChrome;

#[CoversClass( ThemeChrome::class )]
class ThemeChromeTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		foreach ( array( 'language_attributes', 'bloginfo', 'wp_head', 'body_class', 'wp_body_open', 'wp_footer', 'add_action', 'remove_action' ) as $fn ) {
			Functions\when( $fn )->justReturn( null );
		}
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function a_classic_theme_uses_its_own_header_and_footer(): void {
		Functions\when( 'wp_is_block_theme' )->justReturn( false );
		Functions\expect( 'get_header' )->once();
		Functions\expect( 'get_footer' )->once();
		Functions\expect( 'do_blocks' )->never();
		ThemeChrome::header();
		ThemeChrome::footer();
		$this->addToAssertionCount( 1 );
	}

	#[Test]
	public function a_block_theme_renders_its_header_and_footer_parts_in_a_full_document(): void {
		Functions\when( 'wp_is_block_theme' )->justReturn( true );
		Functions\expect( 'get_header' )->never();
		Functions\when( 'do_blocks' )->alias( static fn( $markup ) => false !== strpos( $markup, '"slug":"header"' ) ? '<header>H</header>' : '<footer>F</footer>' );
		ob_start();
		ThemeChrome::header();
		ThemeChrome::footer();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<!DOCTYPE html>', $html );
		$this->assertStringContainsString( '<header>H</header>', $html );
		$this->assertStringContainsString( '<footer>F</footer>', $html );
		$this->assertLessThan( strpos( $html, '<footer>F</footer>' ), strpos( $html, '<header>H</header>' ) );
	}
}
