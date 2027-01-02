<?php
/**
 * A comment approved from moderation is still a comment (card 10570384309).
 *
 * On stock WordPress a member's first comment is held, so it fires wp_comment_approved, never
 * wp_leave_comment. The First Comment and Engaged Reader badges count wp_leave_comment, so they
 * came only on the second comment. wp_comment_approved now declares `counts_as` wp_leave_comment,
 * and the count reads both, each comment once.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WBGam\Engine\PointsEngine;
use WBGam\Engine\Registry;

class CountsAsActionTest extends TestCase {

	/** @var array */
	private array $saved_actions = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'wp_parse_args' )->alias( fn( $args, $defaults = array() ) => array_merge( $defaults, $args ) );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );

		$actions             = ( new ReflectionClass( Registry::class ) )->getProperty( 'actions' );
		$this->saved_actions = $actions->getValue();
		$actions->setValue( null, array() );

		$manifest = require dirname( __DIR__, 3 ) . '/integrations/wordpress.php';
		foreach ( $manifest['triggers'] ?? $manifest['actions'] ?? array() as $action ) {
			if ( in_array( $action['id'], array( 'wp_leave_comment', 'wp_comment_approved' ), true ) ) {
				Registry::register_action( $action );
			}
		}
	}

	protected function tearDown(): void {
		( new ReflectionClass( Registry::class ) )->getProperty( 'actions' )->setValue( null, $this->saved_actions );
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_moderated_comment_action_counts_as_a_comment(): void {
		$this->assertSame( 'wp_leave_comment', Registry::get_action( 'wp_comment_approved' )['counts_as'] ?? null );
	}

	public function test_approving_again_does_not_pay_a_comment_already_paid_when_posted(): void {
		require_once __DIR__ . '/Stubs/WPCommentStub.php';
		Functions\when( 'get_post' )->justReturn( null );
		$comment                  = new \WP_Comment();
		$comment->comment_ID      = '300';
		$comment->comment_post_ID = '9';
		$comment->user_id         = '7';
		global $wpdb;
		$wpdb         = \Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql ) => $sql );
		$wpdb->shouldReceive( 'get_var' )->andReturn( '1', null );
		$who = Registry::get_action( 'wp_comment_approved' )['user_callback'];

		$this->assertSame( 0, $who( 'approved', 'unapproved', $comment ), 'Its first award is given back instead.' );
		$this->assertSame( 7, $who( 'approved', 'unapproved', $comment ), 'Never paid: approval pays.' );
	}

	public function test_comment_count_reads_both_actions_each_comment_once(): void {
		global $wpdb;
		$wpdb         = \Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$seen         = array();
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) use ( &$seen ) {
				$seen = array( 'sql' => $sql, 'args' => $args );
				return $sql;
			}
		);
		$wpdb->shouldReceive( 'get_var' )->andReturn( 1 );

		PointsEngine::get_action_count( 7, 'wp_leave_comment' );

		$this->assertStringContainsString( 'action_id IN (%s,%s)', $seen['sql'] );
		$this->assertStringContainsString( 'COUNT(DISTINCT object_id)', $seen['sql'] );
		$this->assertSame( array( 7, 'wp_leave_comment', 'wp_comment_approved' ), $seen['args'] );
	}
}
