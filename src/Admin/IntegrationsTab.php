<?php
/**
 * The Add-ons part of Gamification > Settings > Integrations.
 *
 * @package WB_Gamification
 */

namespace WBGam\Admin;

use WBGam\Integrations\Companions\CompanionInstaller;

defined( 'ABSPATH' ) || exit;

/**
 * Result of the last install, then the shared Add-ons page.
 */
class IntegrationsTab {

	/**
	 * Hook the install action and the stylesheet.
	 */
	public static function init(): void {
		add_action( 'admin_post_wb_gam_install_companion', array( __CLASS__, 'handle_install' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Print the tab.
	 */
	public static function render(): void {
		$error = (string) get_transient( 'wb_gam_addon_error_' . get_current_user_id() );
		if ( '' !== $error ) {
			delete_transient( 'wb_gam_addon_error_' . get_current_user_id() );
			echo '<div class="notice notice-error inline"><p>' . esc_html( $error ) . '</p></div>';
		} elseif ( isset( $_GET['wb_gam_added'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result flag.
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'The plugin is active.', 'wb-gamification' ) . '</p></div>';
		}
		ProductPages::render_addons();
	}

	/**
	 * Install or activate one plugin (admin-post), then return to the tab.
	 */
	public static function handle_install(): void {
		$slug = isset( $_POST['companion'] ) ? sanitize_key( wp_unslash( $_POST['companion'] ) ) : '';
		check_admin_referer( 'wb_gam_install_companion_' . $slug );
		if ( ! current_user_can( 'install_plugins' ) ) {
			wp_die( esc_html__( 'You do not have permission to install plugins.', 'wb-gamification' ), 403 );
		}
		$url    = admin_url( 'admin.php?page=wb-gamification' );
		$result = CompanionInstaller::install( $slug );
		if ( is_wp_error( $result ) ) {
			set_transient( 'wb_gam_addon_error_' . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS );
		} else {
			$url = add_query_arg( 'wb_gam_added', 1, $url );
		}
		wp_safe_redirect( $url . '#integrations' );
		exit;
	}

	/**
	 * Load the stylesheet on Gamification screens.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue( string $hook ): void {
		if ( false !== strpos( $hook, 'wb-gamification' ) ) {
			wp_enqueue_style( 'wb-gam-addons', WB_GAM_URL . 'assets/admin/family.css', array(), WB_GAM_VERSION );
		}
	}
}
