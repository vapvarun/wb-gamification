<?php
/**
 * Admin: Point Types
 *
 * Adds "Point Types" submenu under WB Gamification.
 * Manages the catalogue of point currencies (Points / XP / Coins / ...).
 *
 * REST-driven via the generic `assets/js/admin-rest-form.js` driver - no
 * per-page JS. Form attributes route through `wbGamPointTypesSettings`
 * (localised below) to `/wb-gamification/v1/point-types`.
 *
 * @package WB_Gamification
 * @since   1.0.0
 */

namespace WBGam\Admin;

use WBGam\Services\PointTypeService;

defined( 'ABSPATH' ) || exit;

/**
 * Admin page for managing the point-types catalogue.
 */
final class PointTypesPage {

	/**
	 * Register admin_menu + admin_enqueue_scripts hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Enqueue the REST-form driver on this page only.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public static function enqueue_assets( string $hook_suffix ): void {
		if ( get_plugin_page_hookname( 'wb-gam-point-types', 'wb-gamification' ) !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'wb-gam-page-point-types',
			plugins_url( 'assets/css/admin/pages/point-types.css', WB_GAM_FILE ),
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
			'wb-gam-admin-rest-form',
			plugins_url( 'assets/js/admin-rest-form.js', WB_GAM_FILE ),
			array( 'wb-gam-admin-rest-utils' ),
			WB_GAM_VERSION,
			true
		);
		wp_localize_script(
			'wb-gam-admin-rest-form',
			'wbGamPointTypesSettings',
			array(
				'restUrl' => esc_url_raw( rest_url( 'wb-gamification/v1' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'saved'  => __( 'Point type saved.', 'wb-gamification' ),
					'failed' => __( 'Failed to save the point type.', 'wb-gamification' ),
				),
			)
		);
	}

	/**
	 * Register the submenu under WB Gamification.
	 */
	public static function register_page(): void {
		add_submenu_page(
			'wb-gamification',
			__( 'Point types', 'wb-gamification' ),
			__( 'Point types', 'wb-gamification' ),
			'manage_options',
			'wb-gam-point-types',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Render the page - list of existing types + create form.
	 */
	public static function render_page(): void {
		$service = new PointTypeService();
		$types   = $service->list();
		?>
		<div class="wrap wbgam-wrap">
			<hr class="wp-header-end" />
			<header class="wbgam-page-header">
				<div class="wbgam-page-header__main">
					<h1 class="wbgam-page-header__title"><?php esc_html_e( 'Point types', 'wb-gamification' ); ?></h1>
					<p class="wbgam-page-header__desc"><?php esc_html_e( 'Define the point currencies your site supports - e.g. Points for general activity, XP for learning, Coins for the redemption store. Each one is counted separately for every member. The default one is used for every action you have not given another.', 'wb-gamification' ); ?></p>
				</div>
			</header>

			<!-- Existing types card -->
			<div class="wbgam-card wbgam-stack-block">
				<div class="wbgam-card-header">
					<h3 class="wbgam-card-title"><?php esc_html_e( 'Existing Types', 'wb-gamification' ); ?></h3>
				</div>
				<div class="wbgam-card-body">
					<?php if ( empty( $types ) ) : ?>
						<div class="wbgam-empty">
							<div class="wbgam-empty-icon"><span class="icon-coins wbgam-icon-xl wbgam-icon-xl--muted"></span></div>
							<div class="wbgam-empty-title"><?php esc_html_e( 'No point types yet', 'wb-gamification' ); ?></div>
							<p><?php esc_html_e( 'Add your first point type above to run multiple currencies (e.g. coins and gems).', 'wb-gamification' ); ?></p>
						</div>
					<?php else : ?>
						<div class="wbgam-table-scroll">
						<table class="wbgam-table">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Short name', 'wb-gamification' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Label', 'wb-gamification' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Description', 'wb-gamification' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Default', 'wb-gamification' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Position', 'wb-gamification' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Actions', 'wb-gamification' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $types as $type ) : ?>
									<?php
									$slug        = (string) $type['slug'];
									$is_default  = (int) $type['is_default'] === 1;
									$delete_path = '/point-types/' . rawurlencode( $slug );
									?>
									<tr>
										<td><code><?php echo esc_html( $slug ); ?></code></td>
										<td>
											<span class="wb-gam-pt-icon icon-<?php echo esc_attr( sanitize_html_class( (string) ( $type['icon'] ?? '' ) ) ?: 'star' ); ?>" aria-hidden="true"></span>
											<?php echo esc_html( (string) $type['label'] ); ?>
											<?php if ( '' !== (string) ( $type['label_singular'] ?? '' ) ) : ?>
												<span class="description">
													<?php
													/* translators: %s: the point type's singular name, e.g. "Point". */
													echo esc_html( sprintf( __( '(1 %s)', 'wb-gamification' ), (string) $type['label_singular'] ) );
													?>
												</span>
											<?php endif; ?>
										</td>
										<td><?php echo esc_html( str_replace( '`', '', (string) ( $type['description'] ?? '' ) ) ); ?></td>
										<td>
											<?php if ( $is_default ) : ?>
												<span class="wbgam-badge wbgam-badge--success"><?php esc_html_e( 'Default', 'wb-gamification' ); ?></span>
											<?php else : ?>
												<button type="button"
													class="button button-link"
													data-wb-gam-rest-action="wbGamPointTypesSettings"
													data-wb-gam-rest-method="PUT"
													data-wb-gam-rest-path="/point-types/<?php echo esc_attr( $slug ); ?>"
													data-wb-gam-rest-body='{"is_default":true}'
													data-wb-gam-rest-confirm="
													<?php
													/* translators: %s: candidate point-type label about to be promoted to default. */
													echo esc_attr( sprintf( __( 'Make %s the default currency? Actions without an explicit currency will start awarding this type going forward. Existing balances are NOT migrated - every row keeps its original ledger.', 'wb-gamification' ), (string) $type['label'] ) );
													?>
													"
													data-wb-gam-rest-success-toast="<?php esc_attr_e( 'Default point type updated.', 'wb-gamification' ); ?>"
													data-wb-gam-rest-after="reload">
													<?php esc_html_e( 'Make default', 'wb-gamification' ); ?>
												</button>
											<?php endif; ?>
										</td>
										<td><?php echo (int) $type['position']; ?></td>
										<td><div class="wb-gam-pt-actions">
											<details class="wb-gam-pt-rename">
												<summary class="button button-small"><?php esc_html_e( 'Edit', 'wb-gamification' ); ?></summary>
												<form method="post" class="wb-gam-pt-rename__form"
													data-wb-gam-rest-form="wbGamPointTypesSettings"
													data-wb-gam-rest-method="PUT"
													data-wb-gam-rest-path="/point-types/<?php echo esc_attr( $slug ); ?>"
													data-wb-gam-rest-success-toast="<?php esc_attr_e( 'Point type saved.', 'wb-gamification' ); ?>"
													data-wb-gam-rest-error-toast="<?php esc_attr_e( 'Could not save the point type.', 'wb-gamification' ); ?>"
													data-wb-gam-rest-after="reload">
													<label for="wb-gam-pt-label-<?php echo esc_attr( $slug ); ?>"><?php esc_html_e( 'Label', 'wb-gamification' ); ?></label>
													<input type="text" id="wb-gam-pt-label-<?php echo esc_attr( $slug ); ?>" name="label" class="wbgam-input" required maxlength="100" value="<?php echo esc_attr( (string) $type['label'] ); ?>">
													<label for="wb-gam-pt-singular-<?php echo esc_attr( $slug ); ?>"><?php esc_html_e( 'Label for one', 'wb-gamification' ); ?></label>
													<input type="text" id="wb-gam-pt-singular-<?php echo esc_attr( $slug ); ?>" name="label_singular" class="wbgam-input" maxlength="100" value="<?php echo esc_attr( (string) ( $type['label_singular'] ?? '' ) ); ?>">
													<label for="wb-gam-pt-desc-<?php echo esc_attr( $slug ); ?>"><?php esc_html_e( 'Description', 'wb-gamification' ); ?></label>
													<input type="text" id="wb-gam-pt-desc-<?php echo esc_attr( $slug ); ?>" name="description" class="wbgam-input" maxlength="255" value="<?php echo esc_attr( str_replace( '`', '', (string) ( $type['description'] ?? '' ) ) ); ?>">
													<label for="wb-gam-pt-icon-<?php echo esc_attr( $slug ); ?>"><?php esc_html_e( 'Icon (Lucide name)', 'wb-gamification' ); ?></label>
													<input type="text" id="wb-gam-pt-icon-<?php echo esc_attr( $slug ); ?>" name="icon" class="wbgam-input" maxlength="60" placeholder="star" value="<?php echo esc_attr( (string) ( $type['icon'] ?? '' ) ); ?>">
													<button type="submit" class="button button-primary button-small"><?php esc_html_e( 'Save', 'wb-gamification' ); ?></button>
												</form>
											</details>
											<?php if ( ! $is_default ) : ?>
												<button type="button"
													class="button button-small button-link-delete"
													data-wb-gam-rest-action="wbGamPointTypesSettings"
													data-wb-gam-rest-method="DELETE"
													data-wb-gam-rest-path="<?php echo esc_attr( $delete_path ); ?>"
													data-wb-gam-rest-confirm="<?php esc_attr_e( 'Delete this point type? Amounts members already earned stay in the history under this short name.', 'wb-gamification' ); ?>"
													data-wb-gam-rest-success-toast="<?php esc_attr_e( 'Point type deleted.', 'wb-gamification' ); ?>"
													data-wb-gam-rest-after="remove-row">
													<?php esc_html_e( 'Delete', 'wb-gamification' ); ?>
												</button>
											<?php else : ?>
												<span class="description"><?php esc_html_e( 'Default - protected', 'wb-gamification' ); ?></span>
											<?php endif; ?>
										</div></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
						</div>
					<?php endif; ?>
				</div>
			</div>

			<!-- Create new type card -->
			<div class="wbgam-card">
				<div class="wbgam-card-header">
					<h3 class="wbgam-card-title"><?php esc_html_e( 'Add New Point Type', 'wb-gamification' ); ?></h3>
				</div>
				<div class="wbgam-card-body">
					<form method="post" data-wb-gam-rest-form="wbGamPointTypesSettings"
						data-wb-gam-rest-method="POST"
						data-wb-gam-rest-path="/point-types"
						data-wb-gam-rest-success-toast="<?php esc_attr_e( 'Point type created.', 'wb-gamification' ); ?>"
						data-wb-gam-rest-error-toast="<?php esc_attr_e( 'Could not create the point type.', 'wb-gamification' ); ?>"
						data-wb-gam-rest-after="reload">

						<table class="form-table">
							<tr>
								<th><label for="wb-gam-pt-slug"><?php esc_html_e( 'Short name', 'wb-gamification' ); ?> <span class="required">*</span></label></th>
								<td>
									<input type="text" id="wb-gam-pt-slug" name="slug" class="wbgam-input regular-text" required pattern="[a-z0-9_\-]+" maxlength="60" placeholder="xp">
									<p class="description"><?php esc_html_e( 'Small letters, numbers, dashes and underscores. You cannot change it later.', 'wb-gamification' ); ?></p>
								</td>
							</tr>
							<tr>
								<th><label for="wb-gam-pt-label"><?php esc_html_e( 'Label', 'wb-gamification' ); ?> <span class="required">*</span></label></th>
								<td>
									<input type="text" id="wb-gam-pt-label" name="label" class="wbgam-input regular-text" required maxlength="100" placeholder="<?php esc_attr_e( 'XP', 'wb-gamification' ); ?>">
									<p class="description"><?php esc_html_e( 'Human-readable name shown to members.', 'wb-gamification' ); ?></p>
								</td>
							</tr>
							<tr>
								<th><label for="wb-gam-pt-label-singular"><?php esc_html_e( 'Label for one', 'wb-gamification' ); ?></label></th>
								<td>
									<input type="text" id="wb-gam-pt-label-singular" name="label_singular" class="wbgam-input regular-text" maxlength="100" placeholder="<?php esc_attr_e( 'Coin', 'wb-gamification' ); ?>">
									<p class="description"><?php esc_html_e( 'Shown for an amount of one ("1 Coin"). Leave blank when the name reads the same for any amount, like XP or Karma.', 'wb-gamification' ); ?></p>
								</td>
							</tr>
							<tr>
								<th><label for="wb-gam-pt-description"><?php esc_html_e( 'Description', 'wb-gamification' ); ?></label></th>
								<td>
									<textarea id="wb-gam-pt-description" name="description" class="wbgam-textarea large-text" rows="2"></textarea>
								</td>
							</tr>
							<tr>
								<th><label for="wb-gam-pt-icon"><?php esc_html_e( 'Icon', 'wb-gamification' ); ?></label></th>
								<td>
									<input type="text" id="wb-gam-pt-icon" name="icon" class="wbgam-input regular-text" placeholder="star">
									<p class="description">
										<?php
										printf(
											wp_kses(
												/* translators: %s: link to the Lucide icons site. */
												__( 'Lucide icon name (e.g. <code>star</code>, <code>coins</code>, <code>flame</code>). Browse all icons at <a href="%s" target="_blank" rel="noopener">lucide.dev/icons</a>.', 'wb-gamification' ),
												array(
													'code' => array(),
													'a'    => array(
														'href'   => array(),
														'target' => array(),
														'rel'    => array(),
													),
												)
											),
											'https://lucide.dev/icons/'
										);
										?>
									</p>
								</td>
							</tr>
							<tr>
								<th><label for="wb-gam-pt-position"><?php esc_html_e( 'Position', 'wb-gamification' ); ?></label></th>
								<td>
									<input type="number" id="wb-gam-pt-position" name="position" class="wbgam-input small-text" value="0" min="0" step="1">
									<p class="description"><?php esc_html_e( 'Display order in lists. Lower numbers appear first.', 'wb-gamification' ); ?></p>
								</td>
							</tr>
						</table>

						<p class="submit">
							<button type="submit" class="button button-primary"><?php esc_html_e( 'Create Point Type', 'wb-gamification' ); ?></button>
						</p>
					</form>
				</div>
			</div>
		</div>
		<?php
	}
}
