<?php
/**
 * Feature migrations run in one request at a time (1.7.3).
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use WBGam\Engine\DbUpgrader;

/**
 * Pins who may run the pending steps, and that each step is listed with its own flag.
 */
class FeatureMigrationsLockTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Options that are not set.
	 *
	 * @var string[]
	 */
	private array $missing = array();

	/**
	 * Queries sent to the database.
	 *
	 * @var string[]
	 */
	private array $queries = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->alias( fn( $k, $d = false ) => in_array( $k, $this->missing, true ) ? $d : '1' );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'add_action' )->justReturn( true );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	private function run_with_lock( string $answer ): void {
		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( fn( $sql, ...$args ) => vsprintf( str_replace( '%d', '%s', $sql ), $args ) );
		$wpdb->shouldReceive( 'get_col' )->andReturn( array( 'PRIMARY' ) );
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			function ( $sql ) use ( $answer ) {
				$this->queries[] = $sql;
				return str_contains( $sql, 'GET_LOCK' ) ? $answer : str_replace( 'SHOW TABLES LIKE ', '', $sql );
			}
		);
		$wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( $sql ) {
				$this->queries[] = $sql;
				return 1;
			}
		);
		$GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		( new ReflectionMethod( DbUpgrader::class, 'ensure_feature_migrations' ) )->invoke( null );
	}

	private function count_queries( string $part ): int {
		return count( array_filter( $this->queries, fn( $q ) => str_contains( $q, $part ) ) );
	}

	#[Test]
	public function a_request_that_finds_the_lock_taken_changes_no_table(): void {
		$this->missing = array( 'wb_gam_feature_scale_indexes_v2' );
		$this->run_with_lock( '0' );
		self::assertSame( 0, $this->count_queries( 'ALTER TABLE' ) );
	}

	#[Test]
	public function the_request_with_the_lock_adds_the_indexes_and_releases_it(): void {
		$this->missing = array( 'wb_gam_feature_scale_indexes_v2' );
		$this->run_with_lock( '1' );
		self::assertSame( 6, $this->count_queries( 'ALTER TABLE' ) );
		self::assertSame( 1, $this->count_queries( 'RELEASE_LOCK' ) );
	}

	#[Test]
	public function an_up_to_date_site_asks_for_no_lock(): void {
		$this->run_with_lock( '1' );
		self::assertSame( array(), $this->queries );
	}

	#[Test]
	public function every_step_is_listed_with_the_flag_it_checks(): void {
		$class = new ReflectionClass( DbUpgrader::class );
		$lines = (array) file( (string) $class->getFileName() );
		$steps = $class->getConstant( 'FEATURE_STEPS' );
		$found = array();
		foreach ( $class->getMethods() as $method ) {
			if ( ! str_starts_with( $method->getName(), 'ensure_' ) || 'ensure_feature_migrations' === $method->getName() ) {
				continue;
			}
			$body = implode( '', array_slice( $lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1 ) );
			self::assertArrayHasKey( $method->getName(), $steps, 'A step nobody runs.' );
			self::assertStringContainsString( "'" . $steps[ $method->getName() ] . "'", $body );
			$found[] = $method->getName();
		}
		self::assertCount( count( $steps ), $found );
	}
}
