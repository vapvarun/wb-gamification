<?php
/**
 * Admin: API Keys Management
 *
 * Lets admins create, view, revoke, and delete API keys for remote
 * sites connecting to this gamification center.
 *
 * @package WB_Gamification
 * @since   1.0.0
 */

namespace WBGam\Admin;

use WBGam\API\ApiKeyAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Manages the API Keys admin page - form, nonce handling, and key listing.
 *
 * @package WB_Gamification
 */
final class ApiKeysPage {

	/**
	 * Register admin_menu and admin_post action hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		// admin_post_wb_gam_{create,revoke,delete}_api_key removed in 1.0.0:
		// page now consumes /wb-gamification/v1/api-keys (POST/PATCH/DELETE)
		// directly via assets/js/admin-api-keys.js. See Tier 0.C migration.
	}

	/**
	 * Enqueue REST-driven JS bundle on the API Keys admin page only.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return void
	 */
	public static function enqueue_assets( string $hook_suffix ): void {
		if ( get_plugin_page_hookname( 'wb-gam-api-keys', 'wb-gamification' ) !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'wb-gam-page-api-keys',
			plugins_url( 'assets/css/admin/pages/api-keys.css', WB_GAM_FILE ),
			array( 'wb-gam-admin-utilities' ),
			WB_GAM_VERSION
		);

		wp_enqueue_script(
			'wb-gam-admin-rest-utils',
			plugins_url( 'assets/js/admin-rest-utils.js', WB_GAM_FILE ),
			array( 'wb-gam-dialog', 'wb-gam-toast-core' ),
			WB_GAM_VERSION,
			true
		);
		wp_enqueue_script(
			'wb-gam-admin-api-keys',
			plugins_url( 'assets/js/admin-api-keys.js', WB_GAM_FILE ),
			array( 'wb-gam-admin-rest-utils' ),
			WB_GAM_VERSION,
			true
		);

		wp_localize_script(
			'wb-gam-admin-api-keys',
			'wbGamApiKeysSettings',
			array(
				'restUrl' => esc_url_raw( rest_url( 'wb-gamification/v1' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'active'         => __( 'Active', 'wb-gamification' ),
					'revoked'        => __( 'Revoked', 'wb-gamification' ),
					'revoke'         => __( 'Revoke', 'wb-gamification' ),
					'delete'         => __( 'Delete', 'wb-gamification' ),
					'created'        => __( 'API key generated.', 'wb-gamification' ),
					'create_failed'  => __( 'Failed to generate API key.', 'wb-gamification' ),
					'label_required' => __( 'Label is required.', 'wb-gamification' ),
					'revoked_msg'    => __( 'API key revoked.', 'wb-gamification' ),
					'revoke_failed'  => __( 'Failed to revoke key.', 'wb-gamification' ),
					'deleted'        => __( 'API key deleted.', 'wb-gamification' ),
					'delete_failed'  => __( 'Failed to delete key.', 'wb-gamification' ),
					'confirm_delete' => __( 'Delete this key permanently?', 'wb-gamification' ),
					'confirm_revoke' => __( 'Revoke this key? Anything using it stops working at once.', 'wb-gamification' ),
					'refresh_failed' => __( 'Failed to load API keys.', 'wb-gamification' ),
					'row_no_key'     => __( 'Reload the page and try again.', 'wb-gamification' ),
				),
			)
		);
	}

	/**
	 * Register the API Keys submenu under WB Gamification.
	 *
	 * @return void
	 */
	public static function register_page(): void {
		add_submenu_page(
			'wb-gamification',
			__( 'API Keys', 'wb-gamification' ),
			__( 'API Keys', 'wb-gamification' ),
			'manage_options',
			'wb-gam-api-keys',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Render the API Keys admin page with creation form and key listing.
	 *
	 * @return void
	 */
	public static function render_page(): void {
		$keys = ApiKeyAuth::get_keys();
		?>
		<div class="wrap wbgam-wrap" data-wb-gam-api-keys-root>
			<hr class="wp-header-end" />
			<header class="wbgam-page-header">
				<div class="wbgam-page-header__main">
					<h1 class="wbgam-page-header__title"><?php esc_html_e( 'API Keys', 'wb-gamification' ); ?></h1>
					<p class="wbgam-page-header__desc"><?php esc_html_e( 'Generate API keys for remote sites to connect to this gamification center. Keys authenticate via the X-WB-Gam-Key header.', 'wb-gamification' ); ?></p>
				</div>
			</header>

			<details class="wbgam-help-panel">
				<summary class="wbgam-help-panel__summary">
					<span class="icon-info" aria-hidden="true"></span>
					<?php esc_html_e( 'How API keys work + when to use them', 'wb-gamification' ); ?>
				</summary>
				<div class="wbgam-help-panel__body">
					<p>
						<strong><?php esc_html_e( 'When you need a key:', 'wb-gamification' ); ?></strong>
						<?php esc_html_e( 'Use API keys when a remote server (different domain, no logged-in user) needs to fire gamification events or read member data. Examples: a mobile app backend, a separate WordPress site funneling activity into this hub, an external CRM. If the consumer is a logged-in WordPress user (browser, admin), use cookie + nonce auth instead - no key needed.', 'wb-gamification' ); ?>
					</p>
					<p>
						<strong><?php esc_html_e( 'How authentication works:', 'wb-gamification' ); ?></strong>
						<?php
						printf(
							wp_kses(
								/* translators: %s: header name wrapped in code */
								__( 'Send the key in the %s request header on every API call. The middleware looks up the key, sets the request as authenticated for that site, and updates the last-used timestamp. Failed lookups return 401.', 'wb-gamification' ),
								array( 'code' => array() )
							),
							'<code>X-WB-Gam-Key</code>'
						);
						?>
					</p>
					<p>
						<strong><?php esc_html_e( 'Storage + display:', 'wb-gamification' ); ?></strong>
						<?php esc_html_e( 'The full key is shown ONCE on creation - copy it before navigating away. After that, only the prefix + last-4 are visible. The full key is hashed in the database; even an admin with full DB access cannot recover it. If lost, generate a new one and revoke the old.', 'wb-gamification' ); ?>
					</p>
					<p>
						<strong><?php esc_html_e( 'Revoke vs Delete:', 'wb-gamification' ); ?></strong>
						<?php esc_html_e( 'Revoke disables the key but keeps the audit trail (created_at, last_used, label). Use this when a remote site is decommissioned or the key may be compromised. Delete removes the key entirely - only use for keys created in error or for testing. Once deleted, requests using the key will 401 immediately.', 'wb-gamification' ); ?>
					</p>
					<p>
						<strong><?php esc_html_e( 'Production hygiene:', 'wb-gamification' ); ?></strong>
						<?php esc_html_e( 'One key per remote site (never share). Rotate annually or whenever staff turnover happens. Store on the receiving side in a secrets manager - never commit to git or paste into ticket comments.', 'wb-gamification' ); ?>
					</p>
				</div>
			</details>

			<div class="wbgam-banner wbgam-banner--success wbgam-stack-block wbgam-is-hidden" data-wb-gam-api-keys-fresh role="status" aria-live="polite">
				<span class="wbgam-banner__icon icon-circle-check" aria-hidden="true"></span>
				<div class="wbgam-banner__body">
					<strong class="wbgam-banner__title"><?php esc_html_e( 'New API key generated', 'wb-gamification' ); ?></strong>
					<p class="wbgam-banner__desc"><?php esc_html_e( 'Copy it now - it will not be shown again.', 'wb-gamification' ); ?></p>
					<code class="wbgam-key-display" data-wb-gam-api-keys-fresh-code></code>
					<button type="button" class="wbgam-btn wbgam-btn--secondary wbgam-btn--sm" data-wb-gam-copy><?php esc_html_e( 'Copy', 'wb-gamification' ); ?></button>
				</div>
				<button type="button" class="wbgam-banner__dismiss" data-wb-gam-banner-dismiss aria-label="<?php esc_attr_e( 'Dismiss', 'wb-gamification' ); ?>">
					<span class="icon-x" aria-hidden="true"></span>
				</button>
			</div>

			<!-- Generate Key Form -->
			<div class="wbgam-card wbgam-stack-block">
				<div class="wbgam-card-header">
					<h3 class="wbgam-card-title"><?php esc_html_e( 'Generate New Key', 'wb-gamification' ); ?></h3>
				</div>
				<div class="wbgam-card-body">
					<form data-wb-gam-api-keys-create-form>
						<table class="form-table">
							<tr>
								<th><label for="key_label"><?php esc_html_e( 'Label', 'wb-gamification' ); ?></label></th>
								<td>
									<input type="text" id="key_label" name="key_label" class="regular-text wbgam-input" placeholder="<?php echo esc_attr__( 'e.g. MediaVerse Production', 'wb-gamification' ); ?>" required>
									<p class="description"><?php esc_html_e( 'A human-readable name to identify this key, e.g. the site or application it belongs to.', 'wb-gamification' ); ?></p>
								</td>
							</tr>
							<tr>
								<th><label for="site_id"><?php esc_html_e( 'Site ID', 'wb-gamification' ); ?></label></th>
								<td>
									<input type="text" id="site_id" name="site_id" class="regular-text wbgam-input" placeholder="<?php echo esc_attr__( 'e.g. mediaverse-prod', 'wb-gamification' ); ?>">
									<p class="description"><?php esc_html_e( 'Unique identifier for the remote site. Used for per-site reporting.', 'wb-gamification' ); ?></p>
								</td>
							</tr>
						</table>
						<p><button type="submit" class="wbgam-btn" data-wb-gam-api-keys-create><?php esc_html_e( 'Generate Key', 'wb-gamification' ); ?></button></p>
					</form>
				</div>
			</div>

			<!-- Active Keys List (server-rendered for first paint; JS rerenders on every mutation) -->
			<div class="wbgam-card<?php echo empty( $keys ) ? ' wbgam-is-hidden' : ''; ?>" data-wb-gam-api-keys-card>
				<div class="wbgam-card-header">
					<h3 class="wbgam-card-title"><?php esc_html_e( 'Active Keys', 'wb-gamification' ); ?></h3>
				</div>
				<div class="wbgam-card-body wbgam-card-body--flush">
					<div class="wbgam-table-scroll">
						<table class="wbgam-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Label', 'wb-gamification' ); ?></th>
									<th><?php esc_html_e( 'Site ID', 'wb-gamification' ); ?></th>
									<th><?php esc_html_e( 'Key (prefix)', 'wb-gamification' ); ?></th>
									<th><?php esc_html_e( 'Created', 'wb-gamification' ); ?></th>
									<th><?php esc_html_e( 'Last Used', 'wb-gamification' ); ?></th>
									<th><?php esc_html_e( 'Status', 'wb-gamification' ); ?></th>
									<th><?php esc_html_e( 'Actions', 'wb-gamification' ); ?></th>
								</tr>
							</thead>
							<tbody data-wb-gam-api-keys-tbody>
								<?php
								foreach ( $keys as $row ) :
									$preview = $row['key_prefix'] . '…' . $row['key_suffix'];
									?>
									<tr data-key-preview="<?php echo esc_attr( $preview ); ?>" data-key-id="<?php echo esc_attr( (string) $row['id'] ); ?>">
										<td><strong><?php echo esc_html( $row['label'] ); ?></strong></td>
										<td><code><?php echo esc_html( '' !== $row['site_id'] ? $row['site_id'] : '-' ); ?></code></td>
										<td><code><?php echo esc_html( $preview ); ?></code></td>
										<td><?php echo esc_html( get_date_from_gmt( (string) $row['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?></td>
										<td><?php echo esc_html( $row['last_used'] ? get_date_from_gmt( (string) $row['last_used'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) : '-' ); ?></td>
										<td>
											<?php if ( 1 === (int) $row['is_active'] ) : ?>
												<span class="wbgam-pill wbgam-pill--active"><?php esc_html_e( 'Active', 'wb-gamification' ); ?></span>
											<?php else : ?>
												<span class="wbgam-pill wbgam-pill--danger"><?php esc_html_e( 'Revoked', 'wb-gamification' ); ?></span>
											<?php endif; ?>
										</td>
										<td>
											<?php if ( 1 === (int) $row['is_active'] ) : ?>
												<button type="button" class="wbgam-btn wbgam-btn--sm wbgam-btn--secondary" data-wb-gam-api-key-action="revoke"><?php esc_html_e( 'Revoke', 'wb-gamification' ); ?></button>
											<?php endif; ?>
											<button type="button" class="wbgam-btn wbgam-btn--sm wbgam-btn--danger wbgam-ms-xs" data-wb-gam-api-key-action="delete"><?php esc_html_e( 'Delete', 'wb-gamification' ); ?></button>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</div>
			</div>

			<div class="wbgam-empty<?php echo empty( $keys ) ? '' : ' wbgam-is-hidden'; ?>" data-wb-gam-api-keys-empty>
				<div class="wbgam-empty-icon"><span class="icon-network wbgam-icon-xl wbgam-icon-xl--muted"></span></div>
				<div class="wbgam-empty-title"><?php esc_html_e( 'No API keys yet', 'wb-gamification' ); ?></div>
				<p><?php esc_html_e( 'Generate your first API key above to connect remote sites.', 'wb-gamification' ); ?></p>
			</div>
		</div>
		<?php
	}
}
