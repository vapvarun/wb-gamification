<?php
/**
 * The 1.7.2 upgrade returns accidental "6 months" retention to the keep-everything default.
 *
 * Before 1.7.2 the Points settings form re-saved its displayed default (6) whenever an owner saved the
 * tab, so a stored 6 is usually not a choice. Any other value is.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use WBGam\Engine\DbUpgrader;

/**
 * Pins what the upgrade does with each stored retention.
 */
class LedgerKeepDefaultTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Stored options.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = array();
		Functions\when( 'get_option' )->alias( fn( $k, $d = false ) => array_key_exists( $k, $this->options ) ? $this->options[ $k ] : $d );
		Functions\when( 'update_option' )->alias(
			function ( $k, $v ) {
				$this->options[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $k ) {
				unset( $this->options[ $k ] );
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function run_step(): void {
		( new ReflectionMethod( DbUpgrader::class, 'ensure_ledger_keep_default' ) )->invoke( null );
	}

	#[Test]
	public function a_stored_six_returns_to_keep_everything(): void {
		$this->options['wb_gam_log_retention_months'] = '6';
		$this->run_step();
		$this->assertArrayNotHasKey( 'wb_gam_log_retention_months', $this->options );
	}

	#[Test]
	public function any_other_stored_value_is_a_real_choice_and_is_kept(): void {
		foreach ( array( '1', '5', '7', '12', '24', '0' ) as $months ) {
			$this->options = array( 'wb_gam_log_retention_months' => $months );
			$this->run_step();
			$this->assertSame( $months, $this->options['wb_gam_log_retention_months'], "A stored {$months} is the owner's choice." );
		}
	}

	#[Test]
	public function it_runs_once_so_a_later_deliberate_six_survives(): void {
		$this->run_step(); // First upgrade: marks itself done.
		$this->options['wb_gam_log_retention_months'] = '6'; // The owner later chooses 6 on purpose.
		$this->run_step();
		$this->assertSame( '6', $this->options['wb_gam_log_retention_months'] );
	}
}
