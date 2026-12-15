<?php
/**
 * The staff note on a hand award or deduction reaches the member's points history (1.7.2,
 * Basecamp 10574957791).
 *
 * 1.7.1 stored the note in `wb_gam_events.metadata` and the points-history block already reads
 * `$row['message']`, but get_history() never joined the event, so no history surface (block, shortcode,
 * REST) ever showed it. Only hand awards and deductions carry a note: other events' metadata is never
 * read, so nothing else can leak into a member's history.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\PointsEngine;

/**
 * Pins the query shape and the note decoding.
 */
class PointsHistoryNoteTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * The SQL get_history() sent.
	 *
	 * @var string
	 */
	private string $sql = '';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Run get_history() against a fake ledger and keep the SQL it sent.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows the database returns.
	 * @return array<int, array<string, mixed>>
	 */
	private function history( array $rows ): array {
		global $wpdb;
		$wpdb         = Mockery::mock();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( fn( $q ) => $q );
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( $q ) use ( $rows ) {
				$this->sql = $q;
				return $rows;
			}
		);
		return PointsEngine::get_history( 7, 20 );
	}

	#[Test]
	public function the_query_joins_the_event_so_the_note_can_be_read(): void {
		$this->history( array() );
		$this->assertMatchesRegularExpression( '/LEFT\s+JOIN\s+wp_wb_gam_events\s+e\s+ON\s+e\.id\s*=\s*p\.event_id/i', $this->sql );
	}

	#[Test]
	public function metadata_is_only_selected_for_hand_awards_and_deductions(): void {
		$this->history( array() );
		$this->assertStringContainsString( "'manual_award'", $this->sql );
		$this->assertStringContainsString( "'manual_admin_deduct'", $this->sql );
	}

	#[Test]
	public function a_hand_award_note_becomes_the_row_message(): void {
		$rows = $this->history(
			array(
				array(
					'action_id'     => 'manual_award',
					'points'        => '500',
					'note_metadata' => '{"note":"Helped at the meetup","reason":"Event"}',
				),
			)
		);
		$this->assertSame( 'Helped at the meetup', $rows[0]['message'] );
	}

	#[Test]
	public function the_reason_is_used_when_there_is_no_note(): void {
		$rows = $this->history(
			array(
				array(
					'action_id'     => 'manual_admin_deduct',
					'points'        => '-200',
					'note_metadata' => '{"note":"  ","reason":"Chargeback"}',
				),
			)
		);
		$this->assertSame( 'Chargeback', $rows[0]['message'] );
	}

	#[Test]
	public function rows_without_a_note_get_an_empty_message_and_no_raw_metadata(): void {
		$rows = $this->history(
			array(
				array( 'action_id' => 'wp_publish_post', 'points' => '10', 'note_metadata' => null ),
				array( 'action_id' => 'manual_award', 'points' => '5', 'note_metadata' => 'not json' ),
			)
		);
		$this->assertSame( '', $rows[0]['message'] );
		$this->assertSame( '', $rows[1]['message'] );
		$this->assertArrayNotHasKey( 'note_metadata', $rows[0], 'Raw event metadata must never reach a history surface.' );
		$this->assertArrayNotHasKey( 'note_metadata', $rows[1] );
	}

	#[Test]
	public function a_note_is_kept_as_text_and_capped(): void {
		$long = str_repeat( 'a', 800 );
		$rows = $this->history(
			array(
				array( 'action_id' => 'manual_award', 'points' => '1', 'note_metadata' => json_encode( array( 'note' => '<b>x</b>' . $long ) ) ),
			)
		);
		$this->assertStringStartsWith( '<b>x</b>', $rows[0]['message'], 'Stored as text; the surface escapes it on output.' );
		$this->assertSame( 500, mb_strlen( $rows[0]['message'] ) );
	}
}
