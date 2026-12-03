<?php
/**
 * Admin: Manual Point Award
 *
 * Lets admins grant or deduct points from any user directly from the
 * WordPress admin without writing code. Routes through PointsEngine::award()
 * and PointsEngine::debit() so all hooks fire normally.
 *
 * @package WB_Gamification
 * @since   0.5.0
 */

namespace WBGam\Admin;

defined( 'ABSPATH' ) || exit;
// Silencing convention-driven false positives so Plugin Check signal stays clean:
// - WordPress.DB.DirectDatabaseQuery.DirectQuery + .NoCaching + .SchemaChange:
// this file performs custom-table work. .phpcs.xml already excludes these
// for the local WPCS gate; this annotation extends the same intent to
// Plugin Check's internal phpcs invocation.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Manages the Award Points admin page - form, nonce handling, and recent award history.
 *
 * @package WB_Gamification
 */
final class ManualAwardPage {

	/**
	 * Every action id a hand award is recorded under: 'manual_award' (REST award),
	 * 'manual_admin_deduct' (REST deduction), 'manual' (the wb_gam_award_points() helper and the
	 * WP-CLI default), 'manual_admin' (pre-1.0 rows). One list, so no screen counts only some of them.
	 */
	public const ACTION_IDS = array( 'manual_award', 'manual_admin', 'manual_admin_deduct', 'manual' );

	/**
	 * Maximum points grantable or deductible in a single manual award.
	 *
	 * @var int
	 */
	private const MAX_POINTS = \WBGam\Engine\PointsEngine::MAX_MANUAL_POINTS;

	/**
	 * Register admin_menu and admin_post action hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_submenu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		// admin_post_wb_gam_manual_award removed in 1.0.0 - page now consumes
		// /wb-gamification/v1/points/award via the generic admin-rest-form driver.
	}

	/**
	 * Enqueue the REST-driven JS bundle on the Award Points page.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return void
	 */
	public static function enqueue_assets( string $hook_suffix ): void {
		if ( get_plugin_page_hookname( 'wb-gamification-award', 'wb-gamification' ) !== $hook_suffix ) {
			return;
		}
		wp_enqueue_script(
			'wb-gam-admin-rest-utils',
			plugins_url( 'assets/js/admin-rest-utils.js', WB_GAM_FILE ),
			array( 'wb-gam-dialog', 'wb-gam-toast-core' ),
			WB_GAM_VERSION,
			true
		);
		wp_enqueue_script(
			'wb-gam-admin-rest-form',
			plugins_url( 'assets/js/admin-rest-form.js', WB_GAM_FILE ),
			array( 'wb-gam-admin-rest-utils' ),
			WB_GAM_VERSION,
			true
		);
		wp_localize_script(
			'wb-gam-admin-rest-form',
			'wbGamManualAwardSettings',
			array(
				'restUrl' => esc_url_raw( rest_url( 'wb-gamification/v1' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'saved'  => __( 'Points updated. The change is in the member\'s history.', 'wb-gamification' ),
					'failed' => __( 'Could not update the points. Nothing was changed.', 'wb-gamification' ),
				),
			)
		);

		// Searchable member picker. Replaces wp_dropdown_users(), which rendered
		// one <option> per member and made this page fatal on a large site.
		wp_enqueue_script(
			'wb-gam-admin-user-picker',
			plugins_url( 'assets/js/admin-user-picker.js', WB_GAM_FILE ),
			array( 'wb-gam-admin-rest-utils' ),
			WB_GAM_VERSION,
			true
		);
		wp_localize_script(
			'wb-gam-admin-user-picker',
			'wbGamUserPicker',
			array(
				'restUrl' => esc_url_raw( rest_url( 'wb-gamification/v1' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'typeToSearch' => __( 'Type at least 2 characters to search', 'wb-gamification' ),
					'searching'    => __( 'Searching…', 'wb-gamification' ),
					'noResults'    => __( 'No members found', 'wb-gamification' ),
					'selectUser'   => __( '- Select a user -', 'wb-gamification' ),
					/* translators: %d: number of matching members found. */
					'resultsFound' => __( '%d members found', 'wb-gamification' ),
				),
			)
		);
	}

	/**
	 * Register the Award Points submenu under WB Gamification.
	 *
	 * @return void
	 */
	public static function add_submenu(): void {
		add_submenu_page(
			'wb-gamification',
			__( 'Award Points', 'wb-gamification' ),
			__( 'Award Points', 'wb-gamification' ),
			'wb_gam_award_manual',
			'wb-gamification-award',
			array( __CLASS__, 'render_page' )
		);
	}

	// ── Page render ──────────────────────────────────────────────────────────

	/**
	 * Render the Award Points admin page with form and recent history table.
	 *
	 * @return void
	 */
	public static function render_page(): void {
		if ( ! \WBGam\Engine\Capabilities::user_can( 'wb_gam_award_manual' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wb-gamification' ) );
		}

		$recent = self::get_recent_manual_awards( 20 );

		?>
		<div class="wrap wbgam-wrap">
			<hr class="wp-header-end" />
			<header class="wbgam-page-header">
				<div class="wbgam-page-header__main">
					<h1 class="wbgam-page-header__title"><?php esc_html_e( 'Award Points', 'wb-gamification' ); ?></h1>
					<p class="wbgam-page-header__desc"><?php esc_html_e( 'Manually grant or deduct points from any user. All awards go through the standard engine so hooks, badges, and streaks fire normally.', 'wb-gamification' ); ?></p>
				</div>
			</header>

			<details class="wbgam-help-panel">
				<summary class="wbgam-help-panel__summary">
					<span class="icon-info" aria-hidden="true"></span>
					<?php esc_html_e( 'When will the leaderboard reflect this award?', 'wb-gamification' ); ?>
				</summary>
				<div class="wbgam-help-panel__body">
					<p>
						<?php esc_html_e( 'Member-facing dashboards (points total, level, badges) update immediately on award. Leaderboards, however, read from a snapshot table that\'s rewritten by a 5-minute cron, with an additional 2-minute object cache on top.', 'wb-gamification' ); ?>
					</p>
					<p>
						<strong><?php esc_html_e( 'Worst-case staleness:', 'wb-gamification' ); ?></strong>
						<?php esc_html_e( 'about 7 minutes from award to leaderboard reflection (5-min snapshot cycle + 2-min cache TTL). For larger sites with persistent object cache enabled, the snapshot is the authoritative source - the live SUM-based fallback is reserved for cache misses.', 'wb-gamification' ); ?>
					</p>
					<p>
						<strong><?php esc_html_e( 'If the leaderboard never updates:', 'wb-gamification' ); ?></strong>
						<?php
						printf(
							wp_kses(
								/* translators: %s: cron hook name */
								__( 'Check that WP-Cron is firing. The %s cron hook should appear in `wp cron event list` and run every 5 minutes. If it\'s missing, deactivate + reactivate the plugin to re-register schedules.', 'wb-gamification' ),
								array( 'code' => array() )
							),
							'<code>wb_gam_leaderboard_snapshot</code>'
						);
						?>
					</p>
				</div>
			</details>


			<!-- Award Form Card -->
			<div class="wbgam-card wbgam-stack-block">
				<div class="wbgam-card-header">
					<h3 class="wbgam-card-title"><?php esc_html_e( 'Award or Deduct Points', 'wb-gamification' ); ?></h3>
				</div>
				<div class="wbgam-card-body">
					<form
						method="post"
						data-wb-gam-rest-form="wbGamManualAwardSettings"
						data-wb-gam-rest-method="POST"
						data-wb-gam-rest-path="/points/award"
						data-wb-gam-rest-success-toast="<?php esc_attr_e( 'Points updated. The change is in the member\'s history.', 'wb-gamification' ); ?>"
						data-wb-gam-rest-error-toast="<?php esc_attr_e( 'Could not update the points. Nothing was changed.', 'wb-gamification' ); ?>"
						data-wb-gam-rest-after="reload"
					>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row">
									<label for="wb_gam_award_user"><?php esc_html_e( 'User', 'wb-gamification' ); ?></label>
								</th>
								<td>
									<?php
									/*
										 * Searchable picker, NOT wp_dropdown_users().
										 *
										 * wp_dropdown_users() takes no `number` in its default form: it
										 * loads EVERY user on the site and renders one <option> each. On a
										 * 100k-member community that is a full scan of wp_users and a
										 * multi-megabyte <select> - the page does not return. And it is
										 * unusable long before it is fatal: nobody finds a person by
										 * scrolling 100,000 options.
										 *
										 * assets/js/admin-user-picker.js queries the already-paginated
										 * GET /members?search=&per_page=20 as the admin types, so the cost
										 * is bounded by what was asked for, not by how many members exist.
										 *
										 * The <select> still carries the `user_id` the form submits, so with
										 * JS unavailable the field is an empty control that blocks submission
										 * - it cannot silently award points to the wrong member.
										 */
									?>
									<div data-wb-gam-user-picker>
										<input
											type="search"
											id="wb_gam_award_user_search"
											class="regular-text"
											autocomplete="off"
											data-picker-search
											placeholder="<?php esc_attr_e( 'Search by name, username or email...', 'wb-gamification' ); ?>"
											aria-describedby="wb_gam_award_user_status"
										/>
										<label for="wb_gam_award_user" class="screen-reader-text">
											<?php esc_html_e( 'Matching members', 'wb-gamification' ); ?>
										</label>
										<?php
										// Members > Award opens this form with ?user_id= so the clicked member is already chosen.
										// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preselect; the award itself is a nonce-gated REST call.
										$wb_gam_preselect = isset( $_GET['user_id'] ) ? get_userdata( absint( wp_unslash( $_GET['user_id'] ) ) ) : false;
										?>
										<select name="user_id" id="wb_gam_award_user" data-picker-select>
											<?php if ( $wb_gam_preselect ) : ?>
												<option value="<?php echo esc_attr( (string) $wb_gam_preselect->ID ); ?>" selected><?php echo esc_html( $wb_gam_preselect->display_name . ' (' . $wb_gam_preselect->user_login . ')' ); ?></option>
											<?php else : ?>
												<option value="0"><?php esc_html_e( 'Type at least 2 characters to search', 'wb-gamification' ); ?></option>
											<?php endif; ?>
										</select>
										<p id="wb_gam_award_user_status" class="description" aria-live="polite" data-picker-status></p>
									</div>
									<p class="description"><?php esc_html_e( 'Select the member who will receive (or lose) points.', 'wb-gamification' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="wb_gam_award_points"><?php esc_html_e( 'Amount', 'wb-gamification' ); ?></label>
								</th>
								<td>
									<input
										type="number"
										id="wb_gam_award_points"
										name="points"
										class="small-text wbgam-input"
										value="0"
										min="-<?php echo esc_attr( (string) self::MAX_POINTS ); ?>"
										max="<?php echo esc_attr( (string) self::MAX_POINTS ); ?>"
										required
									/>
									<p class="description">
										<?php
										printf(
											/* translators: %d = max points per action */
											esc_html__( 'Positive to award, negative to deduct. Max ±%d per action.', 'wb-gamification' ),
											(int) self::MAX_POINTS // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- integer constant, no XSS risk.
										);
										?>
									</p>
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="wb_gam_award_point_type"><?php esc_html_e( 'Currency', 'wb-gamification' ); ?></label>
								</th>
								<td>
									<?php
									$wb_gam_point_types = ( new \WBGam\Services\PointTypeService() )->list();
									$wb_gam_default_pt  = ( new \WBGam\Services\PointTypeService() )->default_slug();
									?>
									<select
										id="wb_gam_award_point_type"
										name="point_type"
										class="wbgam-select"
									>
										<?php foreach ( $wb_gam_point_types as $wb_gam_pt ) : ?>
											<option
												value="<?php echo esc_attr( (string) $wb_gam_pt['slug'] ); ?>"
												<?php selected( (string) $wb_gam_pt['slug'], $wb_gam_default_pt ); ?>
											>
												<?php echo esc_html( (string) $wb_gam_pt['label'] ); ?>
												<?php if ( (int) $wb_gam_pt['is_default'] === 1 ) : ?>
													<?php esc_html_e( '(default)', 'wb-gamification' ); ?>
												<?php endif; ?>
											</option>
										<?php endforeach; ?>
									</select>
									<p class="description">
										<?php
										printf(
											wp_kses(
												/* translators: %s URL of the Point Types admin page. */
												__( 'Which currency to award. <a href="%s">Manage point types</a>.', 'wb-gamification' ),
												array( 'a' => array( 'href' => array() ) )
											),
											esc_url( admin_url( 'admin.php?page=wb-gam-point-types' ) )
										);
										?>
									</p>
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="wb_gam_award_note"><?php esc_html_e( 'Reason / Note', 'wb-gamification' ); ?></label>
								</th>
								<td>
									<input
										type="text"
										id="wb_gam_award_note"
										name="note"
										class="regular-text wbgam-input"
										placeholder="<?php esc_attr_e( 'e.g. Contest winner, Support bonus, Policy violation', 'wb-gamification' ); ?>"
										maxlength="200"
									/>
									<p class="description"><?php esc_html_e( 'Optional. Visible next to this award in the history below.', 'wb-gamification' ); ?></p>
								</td>
							</tr>
						</table>

						<p><button type="submit" class="wbgam-btn"><?php esc_html_e( 'Award Points', 'wb-gamification' ); ?></button></p>
					</form>
				</div>
			</div>

			<!-- Bulk Award Card -->
			<div class="wbgam-card wbgam-stack-block">
				<div class="wbgam-card-header">
					<h3 class="wbgam-card-title"><?php esc_html_e( 'Bulk Award', 'wb-gamification' ); ?></h3>
					<p class="wbgam-card-desc"><?php esc_html_e( 'Award the same points to every member of a role, or to all members at once. Accounts excluded in Settings > Access are skipped automatically. For very large communities, prefer WP-CLI.', 'wb-gamification' ); ?></p>
				</div>
				<div class="wbgam-card-body">
					<form
						method="post"
						data-wb-gam-rest-form="wbGamManualAwardSettings"
						data-wb-gam-rest-method="POST"
						data-wb-gam-rest-path="/points/bulk"
						data-wb-gam-rest-success-toast="<?php esc_attr_e( 'Bulk award queued.', 'wb-gamification' ); ?>"
						data-wb-gam-rest-error-toast="<?php esc_attr_e( 'Bulk award failed.', 'wb-gamification' ); ?>"
						data-wb-gam-rest-after="reload"
					>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row">
									<label for="wb_gam_bulk_target"><?php esc_html_e( 'Award to', 'wb-gamification' ); ?></label>
								</th>
								<td>
									<select id="wb_gam_bulk_target" name="target" class="wbgam-select">
										<option value="all"><?php esc_html_e( 'All members', 'wb-gamification' ); ?></option>
										<?php foreach ( wp_roles()->get_names() as $role_slug => $role_name ) : ?>
											<option value="<?php echo esc_attr( $role_slug ); ?>"><?php echo esc_html( translate_user_role( $role_name ) ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="wb_gam_bulk_points"><?php esc_html_e( 'Points each', 'wb-gamification' ); ?></label>
								</th>
								<td>
									<input type="number" id="wb_gam_bulk_points" name="points" class="wbgam-input" min="1" max="<?php echo esc_attr( (string) self::MAX_POINTS ); ?>" step="1" />
									<p class="description"><?php esc_html_e( 'Positive only. Bulk deduction is not supported here - use the single award above for negative adjustments.', 'wb-gamification' ); ?></p>
								</td>
							</tr>
						</table>
						<p><button type="submit" class="wbgam-btn"><?php esc_html_e( 'Bulk Award Points', 'wb-gamification' ); ?></button></p>
					</form>
				</div>
			</div>

			<!-- Recent Awards History -->
			<?php if ( ! empty( $recent ) ) : ?>
			<div class="wbgam-card">
				<div class="wbgam-card-header">
					<h3 class="wbgam-card-title"><?php esc_html_e( 'Recent Manual Awards', 'wb-gamification' ); ?></h3>
				</div>
				<div class="wbgam-card-body wbgam-card-body--flush">
					<div class="wbgam-table-scroll">
						<table class="wbgam-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'User', 'wb-gamification' ); ?></th>
									<th><?php esc_html_e( 'Amount', 'wb-gamification' ); ?></th>
									<th><?php esc_html_e( 'Currency', 'wb-gamification' ); ?></th>
									<th><?php esc_html_e( 'Note', 'wb-gamification' ); ?></th>
									<th><?php esc_html_e( 'Date', 'wb-gamification' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php
								// Pre-fetch the currency label map so each row can show
								// its own type label without an N+1 lookup.
								$pt_service   = new \WBGam\Services\PointTypeService();
								$pt_label_map = array();
								foreach ( $pt_service->list() as $pt ) {
									$pt_label_map[ (string) $pt['slug'] ] = (string) $pt['label'];
								}
								?>
								<?php foreach ( $recent as $row ) : ?>
									<?php
									$user      = get_userdata( (int) $row['user_id'] );
									$row_slug  = (string) ( $row['point_type'] ?? $pt_service->default_slug() );
									$row_label = $pt_label_map[ $row_slug ] ?? $row_slug;
									?>
								<tr>
									<td><?php echo esc_html( $user ? $user->display_name : '#' . $row['user_id'] ); ?></td>
									<td>
										<span class="wbgam-pill <?php echo (int) $row['points'] >= 0 ? 'wbgam-pill--active' : 'wbgam-pill--danger'; ?>">
											<?php echo esc_html( ( (int) $row['points'] >= 0 ? '+' : '' ) . number_format_i18n( (int) $row['points'] ) ); ?>
										</span>
									</td>
									<td><?php echo esc_html( $row_label ); ?></td>
									<td><?php echo esc_html( (string) ( $row['note'] ?? '' ) ); ?></td>
									<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( (string) $row['created_at'] . ' UTC' ) ) ); ?></td>
								</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</div>
			</div>
			<?php else : ?>
			<div class="wbgam-empty">
				<div class="wbgam-empty-icon"><span class="icon-star wbgam-icon-xl wbgam-icon-xl--muted"></span></div>
				<div class="wbgam-empty-title"><?php esc_html_e( 'No manual awards yet', 'wb-gamification' ); ?></div>
				<p><?php esc_html_e( 'Use the form above to grant or deduct points from any member.', 'wb-gamification' ); ?></p>
			</div>
			<?php endif; ?>
		</div>
		<?php
	}

	// ── Form handler ─────────────────────────────────────────────────────────

	// handle_award() removed in 1.0.0 (Tier 0.C). Manual point awards are now
	// written by PointsController::award (POST /wb-gamification/v1/points/award).
	// The admin form uses the generic admin-rest-form driver via data-* attrs.

	// ── Public helpers (used by tests) ────────────────────────────────────────

	/**
	 * Clamp a raw points value to ±MAX_POINTS.
	 *
	 * @param int $points Raw input value from the form.
	 * @return int Clamped value in the range [-MAX_POINTS, MAX_POINTS].
	 */
	public static function normalize_points( int $points ): int {
		if ( $points > self::MAX_POINTS ) {
			return self::MAX_POINTS;
		}
		if ( $points < -self::MAX_POINTS ) {
			return -self::MAX_POINTS;
		}
		return $points;
	}

	// ── Private helpers ───────────────────────────────────────────────────────

	/**
	 * Fetch recent manual point awards from the ledger.
	 *
	 * Each row's note is read from its own event's metadata (since 1.6.6). Awards
	 * made before 1.6.6 kept only the member's latest note, so they show none.
	 *
	 * @param int $limit Maximum rows to return.
	 * @return array<int, array{user_id: int, points: int, note: string, created_at: string}>
	 */
	private static function get_recent_manual_awards( int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin list view, infrequent, no caching needed.
		// Every hand-award id (self::ACTION_IDS). The previous query omitted 'manual_award' AND 'manual' which is
		// why every positive manual award appeared to vanish from the
		// "Recent Manual Awards" table (Basecamp #9927666545). The browser
		// verification on the live DB showed 32 'manual_award' + 6 'manual'
		// rows that were invisible - collectively the bulk of award traffic.
		$in   = implode( ', ', array_fill( 0, count( self::ACTION_IDS ), '%s' ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a list of %s placeholders, one per id, bound below.
				"SELECT p.user_id, p.points, p.point_type, p.action_id, p.created_at, e.metadata
				   FROM {$wpdb->prefix}wb_gam_points p
				   LEFT JOIN {$wpdb->prefix}wb_gam_events e ON e.id = p.event_id
				  WHERE p.action_id IN ( {$in} )
				  ORDER BY p.created_at DESC, p.id DESC
				  LIMIT %d",
				array_merge( self::ACTION_IDS, array( max( 1, $limit ) ) )
			),
			ARRAY_A
		);

		$result = array();
		foreach ( ( $rows ? $rows : array() ) as $row ) {
			$meta        = json_decode( (string) ( $row['metadata'] ?? '' ), true );
			$row['note'] = is_array( $meta ) ? sanitize_text_field( (string) ( $meta['note'] ?? '' ) ) : '';
			unset( $row['metadata'] );
			$result[] = $row;
		}

		return $result;
	}
}
