<?php
/**
 * SubmissionService
 *
 * Business logic for the achievement-submission queue. Wraps
 * SubmissionRepository with validation, rate-limiting, and the
 * approval flow that fires a real points award through the standard
 * Engine pipeline.
 *
 * @package WB_Gamification
 * @since   1.0.0
 */

namespace WBGam\Services;

use WBGam\Engine\Log;
use WBGam\Engine\PointsEngine;
use WBGam\Engine\Registry;
use WBGam\Repository\SubmissionRepository;
use WP_Error;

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
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

final class SubmissionService {

	/** Default per-user daily cap for spam protection. */
	public const DAILY_CAP = 5;

	private SubmissionRepository $repo;

	public function __construct( ?SubmissionRepository $repo = null ) {
		$this->repo = $repo ?? new SubmissionRepository();
	}

	/**
	 * Submit a new achievement.
	 *
	 * @param int    $user_id      Submitter.
	 * @param string $action_id    Action slug to award on approval.
	 * @param string $evidence     Free-text evidence.
	 * @param string $evidence_url Optional URL evidence.
	 * @return int|WP_Error  Insert ID on success.
	 */
	public function submit( int $user_id, string $action_id, string $evidence, string $evidence_url = '' ) {
		if ( $user_id <= 0 ) {
			return new WP_Error( 'wb_gam_no_user', __( 'You must be logged in to submit.', 'wb-gamification' ), array( 'status' => 401 ) );
		}
		if ( '' === $action_id || ! Registry::get_action( $action_id ) ) {
			return new WP_Error( 'wb_gam_unknown_action', __( 'Unknown action.', 'wb-gamification' ), array( 'status' => 400 ) );
		}
		// Only what the owner opened to submissions. approve() stays open so a submission already
		// pending when an action is closed can still be reviewed.
		if ( ! Registry::is_submittable( $action_id ) ) {
			return new WP_Error( 'wb_gam_not_submittable', __( 'This activity cannot be submitted for review.', 'wb-gamification' ), array( 'status' => 403 ) );
		}
		if ( '' === trim( $evidence ) && '' === trim( $evidence_url ) ) {
			return new WP_Error( 'wb_gam_no_evidence', __( 'Provide evidence (text or URL).', 'wb-gamification' ), array( 'status' => 400 ) );
		}
		if ( $this->repo->count_today_for_user( $user_id ) >= self::daily_cap() ) {
			return new WP_Error(
				'wb_gam_rate_limit',
				sprintf(
					/* translators: %d: daily cap */
					__( 'Submission limit reached. Try again tomorrow (max %d/day).', 'wb-gamification' ),
					self::daily_cap()
				),
				array( 'status' => 429 )
			);
		}

		// The same evidence sent twice while the first is still waiting would be
		// paid twice on approval (Basecamp 10555933202).
		if ( $this->repo->has_pending_duplicate( $user_id, $action_id, wp_kses_post( $evidence ), esc_url_raw( $evidence_url ) ) ) {
			return new WP_Error( 'wb_gam_duplicate_submission', __( 'You already sent this for review. It is waiting for a decision.', 'wb-gamification' ), array( 'status' => 409 ) );
		}

		$id = $this->repo->insert(
			array(
				'user_id'      => $user_id,
				'action_id'    => $action_id,
				// wp_kses_post() preserves the safe HTML (bold, italic, links,
				// lists, embedded image tags from members with upload_files)
				// emitted by wp_editor() while still stripping scripts,
				// iframes, and dangerous attributes. Stricter than
				// sanitize_textarea_field (which strips ALL HTML and made the
				// rich editor pointless) but safe enough that the reviewer's
				// rendered preview stays trustworthy.
				'evidence'     => wp_kses_post( $evidence ),
				'evidence_url' => esc_url_raw( $evidence_url ),
			)
		);

		if ( ! $id ) {
			return new WP_Error( 'wb_gam_insert_failed', __( 'Could not record submission.', 'wb-gamification' ), array( 'status' => 500 ) );
		}

		/**
		 * Fires immediately after a submission is queued. Use to email
		 * admin reviewers, push to Slack/Discord, etc.
		 *
		 * @since 1.0.0
		 * @param int    $id        Submission ID.
		 * @param int    $user_id   Submitter user ID.
		 * @param string $action_id Action slug.
		 */
		do_action( 'wb_gam_submission_created', $id, $user_id, $action_id );

		return $id;
	}

	/**
	 * Approve a submission - fires the matching action through Engine.
	 *
	 * @param int    $id          Submission ID.
	 * @param int    $reviewer_id Admin user ID.
	 * @param string $notes       Optional reviewer note.
	 * @return array|WP_Error
	 */
	public function approve( int $id, int $reviewer_id, string $notes = '' ) {
		$row = $this->repo->find( $id );
		if ( ! $row ) {
			return new WP_Error( 'wb_gam_not_found', __( 'Submission not found.', 'wb-gamification' ), array( 'status' => 404 ) );
		}
		if ( 'pending' !== $row['status'] ) {
			return new WP_Error( 'wb_gam_already_reviewed', __( 'Submission already reviewed.', 'wb-gamification' ), array( 'status' => 409 ) );
		}

		// Say why an approval cannot pay, before anything is marked: a "please
		// retry" for something a retry can never fix was all the reviewer got,
		// and an activity removed since the member submitted was approved with
		// no points and no word (Basecamp 10555932987). An excluded member stays
		// excluded (owner, 2026-12-02): the reviewer is told how to proceed.
		$action = Registry::get_action( (string) $row['action_id'] );
		if ( ! $action ) {
			return new WP_Error( 'wb_gam_action_gone', __( 'This activity no longer exists, so approving it cannot award points. Reject it instead.', 'wb-gamification' ), array( 'status' => 409 ) );
		}
		if ( ! PointsEngine::user_can_earn( (int) $row['user_id'] ) ) {
			return new WP_Error( 'wb_gam_member_excluded', __( 'This member is excluded from earning points, so approving cannot award any. Include them under Members first, or reject the submission.', 'wb-gamification' ), array( 'status' => 409 ) );
		}

		// Award via PointsEngine. The award MUST succeed before we mark the
		// submission approved: otherwise the moderator sees "approved" while
		// the member receives zero points, with no retry and no trace.
		$points = Registry::action_points( (string) $row['action_id'] ); // The owner's setting, else the default: what the engine pays.
		if ( $points > 0 && ! PointsEngine::award( (int) $row['user_id'], (string) $row['action_id'], $points ) ) {
			Log::error(
				'SubmissionService::approve - points award failed; submission left pending',
				array(
					'submission_id' => $id,
					'user_id'       => (int) $row['user_id'],
					'action_id'     => (string) $row['action_id'],
					'points'        => $points,
				)
			);
			return new WP_Error(
				'wb_gam_award_failed',
				__( 'Could not award points for this submission. It remains pending - please retry.', 'wb-gamification' ),
				array( 'status' => 500 )
			);
		}

		$this->repo->set_status( $id, 'approved', $reviewer_id, $notes );

		/**
		 * Fires after a submission is approved + points awarded.
		 *
		 * @since 1.0.0
		 * @param int    $id          Submission ID.
		 * @param int    $user_id     Submitter.
		 * @param string $action_id   Action slug.
		 * @param int    $reviewer_id Admin who approved.
		 */
		do_action( 'wb_gam_submission_approved', $id, (int) $row['user_id'], (string) $row['action_id'], $reviewer_id );

		return $this->repo->find( $id );
	}

	/**
	 * Reject a submission with optional reason.
	 *
	 * @param int    $id          Submission ID.
	 * @param int    $reviewer_id Admin user ID.
	 * @param string $notes       Reason shown to the submitter.
	 * @return array|WP_Error
	 */
	public function reject( int $id, int $reviewer_id, string $notes = '' ) {
		$row = $this->repo->find( $id );
		if ( ! $row ) {
			return new WP_Error( 'wb_gam_not_found', __( 'Submission not found.', 'wb-gamification' ), array( 'status' => 404 ) );
		}
		if ( 'pending' !== $row['status'] ) {
			return new WP_Error( 'wb_gam_already_reviewed', __( 'Submission already reviewed.', 'wb-gamification' ), array( 'status' => 409 ) );
		}

		$this->repo->set_status( $id, 'rejected', $reviewer_id, $notes );

		/**
		 * Fires after a submission is rejected. Listeners send the
		 * member a notification with the reason.
		 *
		 * @since 1.0.0
		 * @param int    $id          Submission ID.
		 * @param int    $user_id     Submitter.
		 * @param string $action_id   Action slug.
		 * @param int    $reviewer_id Admin who rejected.
		 * @param string $notes       Reason.
		 */
		do_action( 'wb_gam_submission_rejected', $id, (int) $row['user_id'], (string) $row['action_id'], $reviewer_id, $notes );

		return $this->repo->find( $id );
	}

	/**
	 * Per-user daily submission cap. Filterable so site owners can
	 * relax / tighten the spam gate.
	 */
	public static function daily_cap(): int {
		/**
		 * Filter the per-user daily submission cap.
		 *
		 * @since 1.0.0
		 * @param int $cap Default DAILY_CAP.
		 */
		return (int) apply_filters( 'wb_gam_submission_daily_cap', self::DAILY_CAP );
	}

	/**
	 * Delete a submission that was never paid: pending or rejected (owner,
	 * 2026-12-02; Basecamp 10555933234). An approved one stays as the record
	 * of the award; its points are taken back from the member's history.
	 *
	 * @param int $id Submission ID.
	 * @return true|WP_Error
	 */
	public function delete( int $id ) {
		$row = $this->repo->find( $id );
		if ( ! $row ) {
			return new WP_Error( 'wb_gam_not_found', __( 'Submission not found.', 'wb-gamification' ), array( 'status' => 404 ) );
		}
		$kept = new WP_Error( 'wb_gam_approved_kept', __( 'An approved submission stays as the record of its points. To take the points back, revoke them in the member\'s points history.', 'wb-gamification' ), array( 'status' => 409 ) );
		if ( 'approved' === $row['status'] ) {
			return $kept;
		}
		// Nothing deleted: another moderator approved it a moment ago (kept), or deleted it (done).
		if ( ! $this->repo->delete( $id ) ) {
			return $this->repo->find( $id ) ? $kept : true;
		}
		return true;
	}
}
