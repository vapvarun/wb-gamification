<?php
namespace WBGam\Admin;

defined( 'ABSPATH' ) || exit;

use Wbcom\Family\Kit;

/**
 * Host adapter: boots the Wbcom Family Kit for wb-gamification and exposes an
 * "Integrations" tab inside the gamification settings screen.
 */
class IntegrationsTab {

	/**
	 * Is the bundled Family Kit present and booted?
	 *
	 * @var bool
	 */
	private static bool $ready = false;

	public static function init(): void {
		// A package missing this folder (a partial upload, a cleaner that removed it) must cost the
		// Integrations tab, never the whole admin.
		if ( ! file_exists( WB_GAM_PATH . 'libs/wbcom-family/bootstrap.php' ) ) {
			return;
		}
		require_once WB_GAM_PATH . 'libs/wbcom-family/bootstrap.php';
		self::$ready = true;
		Kit::boot(
			array(
				'host'           => 'wb-gamification',
				'onboarding_url' => admin_url( 'admin.php?page=wb-gamification-setup' ),
			)
		);
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	public static function render(): string {
		if ( ! self::$ready ) {
			return '<div class="notice notice-warning inline"><p>'
				. esc_html__( 'The Integrations list is unavailable because the plugin package is incomplete. Reinstall WB Gamification from a complete package to restore it. Every other feature works normally.', 'wb-gamification' )
				. '</p></div>';
		}
		return Kit::render();
	}

	public static function enqueue( string $hook ): void {
		if ( false === strpos( $hook, 'wb-gamification' ) ) {
			return;
		}
		wp_enqueue_style( 'wbcom-family', WB_GAM_URL . 'assets/admin/family.css', array(), WB_GAM_VERSION );
		wp_enqueue_script( 'wbcom-family', WB_GAM_URL . 'assets/admin/family.js', array(), WB_GAM_VERSION, true );
		wp_localize_script(
			'wbcom-family',
			'wbcomFamily',
			array(
				'ajax' => admin_url( 'admin-ajax.php' ),
				'i18n' => array(
					'error'      => __( 'Error', 'wb-gamification' ),
					'installing' => __( 'Installing...', 'wb-gamification' ),
					'activated'  => __( 'Activated', 'wb-gamification' ),
					'failed'     => __( 'Failed', 'wb-gamification' ),
				),
			)
		);
	}
}
