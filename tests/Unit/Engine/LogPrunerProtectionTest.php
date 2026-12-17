<?php
/**
 * Pruning the points ledger never deletes the rows other features depend on (1.7.2).
 *
 * An owner who chooses to prune history keeps once-only rewards once-only and badge progress intact:
 * rows of actions that are non-repeatable, earned once per object, or counted by an active
 * `action_count` badge are protected (with their removed / restored variants). Keeping the default
 * "keep everything" is the other half, pinned in the last test here.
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
use WBGam\Engine\LogPruner;
use WBGam\Engine\Registry;

/**
 * Pins which ledger rows the pruner is allowed to delete.
 */
class LogPrunerProtectionTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * The Registry's actions before the test, restored after.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $saved_actions = array();

	/**
	 * Statements the pruner prepared, with their bound values.
	 *
	 * @var array<int, array{sql:string, binds:array<int,mixed>}>
	 */
	private array $statements = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$prop                = ( new ReflectionClass( Registry::class ) )->getProperty( 'actions' );
		$this->saved_actions = $prop->getValue();
		$prop->setValue(
			null,
			array(
				'wp_first_login'   => array(
					'id'         => 'wp_first_login',
					'repeatable' => false,
				),
				'wp_leave_comment' => array(
					'id'              => 'wp_leave_comment',
					'repeatable'      => true,
					'once_per_object' => static fn() => 1,
				),
				'wp_publish_post'  => array(
					'id'         => 'wp_publish_post',
					'repeatable' => true,
				),
				'daily_visit'      => array(
					'id'         => 'daily_visit',
					'repeatable' => true,
				),
			)
		);

		Functions\when( 'get_option' )->alias(
			static fn( $name, $default_value = false ) => 'wb_gam_log_retention_months' === $name ? 6 : $default_value
		);
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'do_action' )->justReturn( null );
		Functions\when( 'wp_cache_get' )->justReturn(
			// BadgeEngine::get_active_rules() cache: one badge counting wp_publish_post.
			array(
				array(
					'badge_id'    => 'b1',
					'rule_config' => json_encode(
						array(
							'conditions' => array(
								array(
									'type'      => 'action_count',
									'action_id' => 'wp_publish_post',
									'count'     => 100,
								),
							),
						)
					),
				),
			)
		);
		Functions\when( 'wp_cache_set' )->justReturn( true );

		$this->statements = array();
		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			function ( $q, ...$args ) {
				$flat = array();
				array_walk_recursive(
					$args,
					static function ( $v ) use ( &$flat ) {
						$flat[] = $v;
					}
				);
				$this->statements[] = array(
					'sql'   => $q,
					'binds' => $flat,
				);
				return $q;
			}
		);
		$wpdb->shouldReceive( 'query' )->andReturn( 0 );
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() );
	}

	protected function tearDown(): void {
		( new ReflectionClass( Registry::class ) )->getProperty( 'actions' )->setValue( null, $this->saved_actions );
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function once_only_and_per_object_actions_are_protected_with_their_variants(): void {
		$ids = LogPruner::protected_action_ids();

		foreach ( array( 'wp_first_login', 'wp_leave_comment' ) as $id ) {
			$this->assertContains( $id, $ids );
			$this->assertContains( $id . '_removed', $ids );
			$this->assertContains( $id . '_restored', $ids );
		}
	}

	#[Test]
	public function actions_an_active_badge_counts_are_protected(): void {
		$this->assertContains( 'wp_publish_post', LogPruner::protected_action_ids() );
	}

	#[Test]
	public function an_ordinary_repeatable_action_is_not_protected(): void {
		$this->assertNotContains( 'daily_visit', LogPruner::protected_action_ids() );
	}

	#[Test]
	public function the_ledger_delete_excludes_the_protected_actions(): void {
		LogPruner::prune();

		$delete = array_values( array_filter( $this->statements, static fn( $s ) => str_contains( $s['sql'], 'DELETE FROM `wp_wb_gam_points`' ) ) );
		$this->assertNotEmpty( $delete, 'The points DELETE did not run.' );
		$this->assertStringContainsString( 'action_id NOT IN (', $delete[0]['sql'] );
		$this->assertContains( 'wp_first_login', $delete[0]['binds'] );
		$this->assertNotContains( 'daily_visit', $delete[0]['binds'] );
	}

	#[Test]
	public function with_no_retention_choice_the_ledger_is_never_pruned(): void {
		Functions\when( 'get_option' )->alias( static fn( $name, $default_value = false ) => $default_value );

		LogPruner::prune();

		$ledger = array_filter( $this->statements, static fn( $s ) => str_contains( $s['sql'], 'wb_gam_points' ) );
		$this->assertSame( array(), array_values( $ledger ), 'An owner who never chose a retention must keep their whole ledger.' );
	}
}
