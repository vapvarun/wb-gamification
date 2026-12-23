<?php
/**
 * Unit tests for printing text in our blocks as typed.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Blocks;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WBGam\Blocks\BlockOutput;

#[CoversClass( BlockOutput::class )]
class BlockOutputTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		BlockOutput::boot();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_text_in_our_blocks_is_printed_as_typed(): void {
		Functions\when( 'doing_filter' )->justReturn( true );
		$ours  = BlockOutput::mark( '<p>a [b]</p><script>x=["a"]</script>', array( 'blockName' => 'wb-gamification/hub' ) );
		$other = BlockOutput::mark( '<p>[c]</p>', array( 'blockName' => 'core/paragraph' ) );

		$this->assertSame( '<p>a &#x5B;b]</p><script>x=["a"]</script><p>[c]</p>', BlockOutput::clean( $ours . $other ) );
	}

	public function test_only_our_shortcodes_are_cleaned_and_scripts_stay(): void {
		$html = '<p>a [b]</p><script>x["y"]</script>';
		$this->assertSame( '<p>a &#x5B;b]</p><script>x["y"]</script>', BlockOutput::shortcode( $html, 'wb_gam_hub' ) );
		$this->assertSame( $html, BlockOutput::shortcode( $html, 'gallery' ) );
	}

	public function test_typed_block_markup_in_our_shortcodes_stays_text(): void {
		$html = BlockOutput::shortcode( '<p><!-- wp:x /--> <!-- /wp:x --> <!--<!-- wp:y /--> ok</p>', 'wb_gam_hub' );
		$this->assertDoesNotMatchRegularExpression( '#<!--\s*/?wp:#', $html );
		$this->assertStringContainsString( ' ok</p>', $html );
	}

	public function test_a_block_printed_outside_the_page_content_is_unchanged(): void {
		Functions\when( 'doing_filter' )->justReturn( false );
		$this->assertSame( 'a [b]', BlockOutput::mark( 'a [b]', array( 'blockName' => 'wb-gamification/hub' ) ) );
	}
}
