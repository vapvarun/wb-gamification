<?php
/**
 * The profile page's JSON-LD: stored names read naturally and can never close the script tag.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\ProfilePage;

#[CoversMethod( \WBGam\Engine\ProfilePage::class, 'jsonld' )]
class ProfilePageJsonLdTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_specialchars_decode' )->alias( fn( $s, $q ) => htmlspecialchars_decode( (string) $s, $q ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function a_stored_ampersand_reads_as_one_and_never_as_an_entity(): void {
		$data = json_decode( ProfilePage::jsonld( 'Tom &amp; Jerry', 'https://x.test/a.png', 'https://x.test/u/tom/', 'Tom &amp; Jerry has earned 5 points.' ), true );

		$this->assertSame( 'Tom & Jerry', $data['name'] );
		$this->assertSame( 'Tom & Jerry has earned 5 points.', $data['description'] );
		$this->assertSame( 'https://x.test/u/tom/', $data['url'] );
	}

	#[Test]
	public function a_name_holding_a_closing_script_tag_cannot_leave_the_tag(): void {
		$json = ProfilePage::jsonld( 'Eve&lt;/script&gt;<script>x</script>', '', 'https://x.test/u/eve/', '' );

		$this->assertStringNotContainsString( '<', $json );
		$this->assertStringNotContainsString( '&', $json );
		$this->assertSame( 'Eve</script><script>x</script>', json_decode( $json, true )['name'] );
	}
}
