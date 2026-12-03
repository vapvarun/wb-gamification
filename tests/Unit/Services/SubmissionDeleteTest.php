<?php
/**
 * Deleting a submission never removes the record of an approved one, even when a moderator
 * approves it at the same moment (Basecamp 10555933234, 10570384111).
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Services;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Repository\SubmissionRepository;
use WBGam\Services\SubmissionService;

#[CoversClass( SubmissionService::class )]
class SubmissionDeleteTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		require_once dirname( __DIR__ ) . '/Engine/Stubs/WPErrorStub.php';
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A service over a table holding one submission with the given status.
	 *
	 * @param string $status      Status when the moderator opens it.
	 * @param string $status_then Status by the time the delete runs (another moderator acted).
	 * @return array{0: SubmissionService, 1: object} Service and the fake database.
	 */
	private function service( string $status, string $status_then ): array {
		$GLOBALS['wpdb'] = new class( $status, $status_then ) {
			public string $prefix = 'wp_';
			public bool $exists   = true;
			private int $reads    = 0;
			public function __construct( private string $status, private string $then ) {}
			public function prepare( $sql, ...$args ) {
				return $sql;
			}
			public function get_row( $sql, $output = null ) {
				++$this->reads;
				return $this->exists ? array( 'id' => 5, 'status' => 1 === $this->reads ? $this->status : $this->then ) : null;
			}
			public function query( $sql ) {
				// The DELETE only matches a row that is not approved by now.
				if ( $this->exists && 'approved' !== $this->then && str_contains( $sql, "status <> 'approved'" ) ) {
					$this->exists = false;
					return 1;
				}
				return 0;
			}
		};
		return array( new SubmissionService( new SubmissionRepository() ), $GLOBALS['wpdb'] );
	}

	#[Test]
	public function a_pending_submission_is_deleted(): void {
		[ $svc, $db ] = $this->service( 'pending', 'pending' );
		$this->assertTrue( $svc->delete( 5 ) );
		$this->assertFalse( $db->exists );
	}

	#[Test]
	public function an_approved_submission_is_kept(): void {
		[ $svc ] = $this->service( 'approved', 'approved' );
		$this->assertSame( 'wb_gam_approved_kept', $svc->delete( 5 )->get_error_code() );
	}

	#[Test]
	public function one_approved_while_it_was_being_deleted_is_kept(): void {
		[ $svc, $db ] = $this->service( 'pending', 'approved' );
		$this->assertSame( 'wb_gam_approved_kept', $svc->delete( 5 )->get_error_code() );
		$this->assertTrue( $db->exists );
	}
}
