<?php
/**
 * The Add-ons catalog and its stylesheet.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Admin\IntegrationsTab;
use WBGam\Integrations\Companions\CompanionInstaller;
use WBGam\Integrations\Companions\CompanionRegistry;

class IntegrationsTabTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function every_plugin_can_be_installed_and_links_to_its_store_page(): void {
		$all = CompanionRegistry::all();
		$this->assertArrayNotHasKey( 'wb-gamification', $all, 'It never offers itself.' );
		$this->assertCount( 8, $all );
		foreach ( $all as $slug => $item ) {
			$this->assertSame( "$slug/$slug.php", $item['free']['basename'] );
			$this->assertStringStartsWith( 'https://wbcomdesigns.com/downloads/', $item['store_url'] );
			if ( 'wbcom-demo-installer' === $slug ) {
				continue; // No store download yet: its card links to the product page.
			}
			$this->assertGreaterThan( 0, $item['free']['item_id'] );
			$this->assertNotSame( '', $item['free']['key'] );
		}
	}

	#[Test]
	public function an_unknown_plugin_is_refused(): void {
		$this->assertInstanceOf( \WP_Error::class, CompanionInstaller::install( 'akismet' ) );
	}

	#[Test]
	public function the_stylesheet_loads_on_gamification_screens_only(): void {
		Functions\expect( 'wp_enqueue_style' )->once();
		IntegrationsTab::enqueue( 'edit.php' );
		IntegrationsTab::enqueue( 'toplevel_page_wb-gamification' );
		$this->addToAssertionCount( 1 );
	}
}
