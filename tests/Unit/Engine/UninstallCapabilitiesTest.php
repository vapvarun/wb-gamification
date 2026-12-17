<?php
/**
 * Uninstall removes every capability the plugin adds (1.7.2 release smoke).
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\Capabilities;

#[CoversNothing]
class UninstallCapabilitiesTest extends TestCase {

	#[Test]
	public function uninstall_lists_every_capability_the_plugin_registers(): void {
		$caps      = ( new \ReflectionClassConstant( Capabilities::class, 'CAPS' ) )->getValue();
		$uninstall = (string) file_get_contents( dirname( __DIR__, 3 ) . '/uninstall.php' );

		foreach ( array_keys( $caps ) as $cap ) {
			$this->assertStringContainsString( "'{$cap}'", $uninstall, "uninstall.php leaves {$cap} on every role" );
		}
	}
}
