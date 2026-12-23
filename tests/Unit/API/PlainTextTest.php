<?php
/**
 * Names and titles leave the plugin as they were typed (1.7.3).
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\API;

use Brain\Monkey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WBGam\API\PlainText;

#[CoversClass( PlainText::class )]
class PlainTextTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Monkey\Functions\when( 'wp_specialchars_decode' )->alias( static fn( $t, $q ) => htmlspecialchars_decode( $t, $q ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_text_fields_are_decoded_at_any_depth_and_others_are_not(): void {
		$in  = array(
			'items' => array(
				array(
					'id'    => 5,
					'title' => '5 &lt; 6 &amp; &quot;more&quot;',
					'html'  => '&lt;b&gt;',
				),
			),
			'name'  => 'Tom &amp; Ann',
		);
		$out = PlainText::decode( $in );
		$this->assertSame( '5 < 6 & "more"', $out['items'][0]['title'] );
		$this->assertSame( '&lt;b&gt;', $out['items'][0]['html'] );
		$this->assertSame( 5, $out['items'][0]['id'] );
		$this->assertSame( 'Tom &amp; Ann', $out['name'], 'nothing to undo without a "<"' );
	}
}
