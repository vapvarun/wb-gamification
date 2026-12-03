<?php
/**
 * Deleting a Jetonomy poll, or the topic that holds it, takes back only that poll's vote points
 * (Basecamp 10570384111).
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Integrations;

use Brain\Monkey;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\Registry;

#[CoversNothing]
class JetonomyProPollTakebackTest extends TestCase {

	/**
	 * SQL the manifest ran.
	 *
	 * @var string[]
	 */
	private array $sql = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			define( 'JETONOMY_PRO_VERSION', '1.0.0-test' );
		}
		$log             = &$this->sql;
		$GLOBALS['wpdb'] = new class( $log ) {
			public string $prefix = 'wp_';
			private array $log;
			public function __construct( array &$log ) {
				$this->log = &$log;
			}
			public function prepare( $sql, ...$args ) {
				return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $sql ), $args );
			}
			public function get_col( $sql ) {
				$this->log[] = $sql;
				return array( 7, 9 ); // Voters of poll 42.
			}
			public function get_var( $sql ) {
				$this->log[] = $sql;
				return 42; // The topic's poll.
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * The voted trigger's reverse_on map.
	 *
	 * @return array<string, callable>
	 */
	private function reversals(): array {
		$manifest = include dirname( __DIR__, 3 ) . '/integrations/jetonomy-pro.php';
		foreach ( $manifest['triggers'] as $t ) {
			if ( 'jetonomy_pro_poll_voted' === $t['id'] ) {
				return $t['reverse_on'];
			}
		}
		$this->fail( 'poll_voted trigger missing' );
	}

	#[Test]
	public function deleting_a_poll_reads_only_that_polls_voters(): void {
		$keys = $this->reversals()['jetonomy_pro_poll_deleted']( 42 );

		$this->assertSame( array( Registry::object_key( 7, 42 ), Registry::object_key( 9, 42 ) ), $keys );
		$this->assertStringContainsString( "CONCAT( user_id, ':', 42 )", $this->sql[0], 'the voter read is scoped to the poll' );
	}

	#[Test]
	public function deleting_the_topic_takes_back_its_polls_vote_points(): void {
		$reversals = $this->reversals();
		$this->assertArrayHasKey( 'jetonomy_post_deleted', $reversals );

		$keys = $reversals['jetonomy_post_deleted']( 1001, 3, 1 );
		$this->assertSame( array( Registry::object_key( 7, 42 ), Registry::object_key( 9, 42 ) ), $keys );
		$this->assertStringContainsString( 'jt_pro_polls WHERE post_id = 1001', $this->sql[0] );
	}
}
