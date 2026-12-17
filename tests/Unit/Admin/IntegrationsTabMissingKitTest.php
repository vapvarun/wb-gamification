<?php
/**
 * A missing bundled library never fatals the admin (release install test, 1.7.2).
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Admin\IntegrationsTab;

#[CoversNothing]
class IntegrationsTabMissingKitTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function without_the_bundled_kit_the_tab_says_so_instead_of_failing(): void {
		// Whatever an earlier test booted, this is the state of a site whose kit folder is missing.
		( new \ReflectionProperty( IntegrationsTab::class, 'ready' ) )->setValue( null, false );

		$html = IntegrationsTab::render();

		$this->assertStringContainsString( 'incomplete', $html );
		$this->assertStringContainsString( 'notice', $html );
	}
}
