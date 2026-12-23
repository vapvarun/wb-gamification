<?php
/**
 * SubmissionRepository
 *
 * SQL-only data access for `wb_gam_submissions`. Per the canonical
 * 7-layer architecture, this class owns every read and write to the
 * submissions table and exposes nothing else.
 *
 * @package WB_Gamification
 * @since   1.0.0
 */

namespace WBGam\Repository;

use WBGam\Engine\Clock;

defined( 'ABSPATH' ) || exit;
// Silencing convention-driven false positives so Plugin Check signal stays clean:
// - PrefixAllGlobals.NonPrefixedHooknameFound - plugin uses `wb_gam_*` as its
// established hook prefix (documented in CLAUDE.md, declared in .phpcs.xml).
// Plugin Check auto-detects `wb_gamification` from the text-domain header
// and doesn't share the .phpcs.xml prefix list; hooks like
// `wb_gam_points_redeemed` are part of the public 1.0 API and can't rename.
// - PrefixAllGlobals.NonPrefixedFunctionFound - same convention. Helper
// functions exported under `wb_gam_*` are documented in `src/Extensions/`.
// - PluginCheck.Security.DirectDB.UnescapedDBParameter +
// WordPress.DB.PreparedSQL.InterpolatedNotPrepared - this file does custom-
// table work. Table names are interpolated from `{$wpdb->prefix}` plus
// literal constants (no user input); user-supplied values pass through
// `$wpdb->prepare()`. MySQL doesn't allow placeholder table names, so the
// interpolation is unavoidable.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

/**
 * Data-access layer for the achievement-submission queue.
 */
final class SubmissionRepository {

	/**
	 * Insert a pending submission.
	 *
	 * @param array $row Submission fields (user_id, action_id, evidence, evidence_url).
	 * @return int Insert ID, or 0 on failure.
	 */
	public function insert( array $row ): int {
		global $wpdb;
		$ok = $wpdb->insert(
			$wpdb->prefix . 'wb_gam_submissions',
			array(
				'user_id'      => (int) ( $row['user_id'] ?? 0 ),
				'action_id'    => (string) ( $row['action_id'] ?? '' ),
				'evidence'     => isset( $row['evidence'] ) ? (string) $row['evidence'] : null,
				'evidence_url' => isset( $row['evidence_url'] ) ? (string) $row['evidence_url'] : null,
				'status'       => 'pending',
				'created_at'   => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Read a single submission row.
	 *
	 * @param int $id Submission ID.
	 * @return array<string,mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wb_gam_submissions WHERE id = %d",
				$id
			),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * List submissions filtered by status.
	 *
	 * @param string $status   'pending' | 'approved' | 'rejected' | '' (all).
	 * @param int    $limit    Page size.
	 * @param int    $offset   Pagination offset.
	 * @return array<int, array<string,mixed>>
	 */
	public function list( string $status = '', int $limit = 50, int $offset = 0 ): array {
		global $wpdb;
		$where  = '';
		$values = array();
		if ( '' !== $status ) {
			$where    = 'WHERE status = %s';
			$values[] = $status;
		}
		$values[] = $limit;
		$values[] = $offset;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wb_gam_submissions $where ORDER BY created_at DESC LIMIT %d OFFSET %d",
				$values
			),
			ARRAY_A
		);
		return $rows ?: array();
	}

	/**
	 * Update status + reviewer fields after admin decides.
	 *
	 * @param int    $id          Submission ID.
	 * @param string $status      New status (approved | rejected).
	 * @param int    $reviewer_id Admin user ID.
	 * @param string $notes       Optional reviewer note.
	 * @return bool
	 */
	public function set_status( int $id, string $status, int $reviewer_id, string $notes = '' ): bool {
		global $wpdb;
		$ok = $wpdb->update(
			$wpdb->prefix . 'wb_gam_submissions',
			array(
				'status'      => $status,
				'reviewer_id' => $reviewer_id,
				'notes'       => $notes ?: null,
				'reviewed_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $id ),
			array( '%s', '%d', '%s', '%s' ),
			array( '%d' )
		);
		return false !== $ok;
	}

	/**
	 * Is the same submission already waiting for review? Same member, activity,
	 * evidence and link, still pending (Basecamp 10555933202). Uses
	 * idx_user_status.
	 *
	 * @param int    $user_id      Member.
	 * @param string $action_id    Activity.
	 * @param string $evidence     Evidence, as stored.
	 * @param string $evidence_url Link, as stored.
	 */
	public function has_pending_duplicate( int $user_id, string $action_id, string $evidence, string $evidence_url ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- write-path guard, must read live rows.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->prefix}wb_gam_submissions WHERE user_id = %d AND status = 'pending' AND action_id = %s AND COALESCE( evidence, '' ) = %s AND COALESCE( evidence_url, '' ) = %s LIMIT 1",
				$user_id,
				$action_id,
				$evidence,
				$evidence_url
			)
		);
	}

	/**
	 * Delete one submission that was never approved. An approved one is the record of an award, and a
	 * moderator approving it while another deletes it must not lose that record (Basecamp 10570384111).
	 *
	 * @param int $id Submission ID.
	 * @return bool False when nothing was deleted (gone, or approved in the meantime).
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wb_gam_submissions WHERE id = %d AND status <> 'approved'", $id ) );
	}

	/**
	 * Count submissions a user has filed today (for rate-limiting).
	 *
	 * @param int $user_id User ID.
	 */
	public function count_today_for_user( int $user_id ): int {
		global $wpdb;
		// created_at is UTC; "today" is the site's calendar day, as a UTC range.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_submissions WHERE user_id = %d AND created_at >= %s AND created_at < %s",
				$user_id,
				Clock::site_day_start( 'today' ),
				Clock::site_day_start( 'tomorrow' )
			)
		);
	}

	/**
	 * Count submissions in the pending queue. Used by the admin
	 * sidebar badge.
	 */
	public function count_pending(): int {
		return $this->count( 'pending' );
	}

	/**
	 * Count submissions.
	 *
	 * @since 1.7.3
	 *
	 * @param string $status Status to count, or '' for all.
	 */
	public function count( string $status = '' ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_submissions WHERE %s = '' OR status = %s", $status, $status )
		);
	}
}
