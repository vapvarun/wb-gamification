<?php
/**
 * Installs or activates one free plugin from the Add-ons page.
 *
 * The store returns the download link (EDD Software Licensing), WordPress installs it.
 *
 * @package WB_Gamification
 */

namespace WBGam\Integrations\Companions;

defined( 'ABSPATH' ) || exit;

/**
 * Add-ons installer.
 */
final class CompanionInstaller {

	/**
	 * Install when missing, then activate.
	 *
	 * @param string $slug Plugin slug from CompanionRegistry.
	 * @return true|\WP_Error
	 */
	public static function install( string $slug ) {
		$free = CompanionRegistry::all()[ $slug ]['free'] ?? null;
		if ( ! is_array( $free ) ) {
			return new \WP_Error( 'wb_gam_unknown_addon', __( 'This plugin is not on the Add-ons page.', 'wb-gamification' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( 'not_installed' === CompanionRegistry::status( $slug ) ) {
			$installed = self::download( $free );
			if ( is_wp_error( $installed ) ) {
				return $installed;
			}
		}
		$activated = activate_plugin( $free['basename'] );
		return is_wp_error( $activated ) ? $activated : true;
	}

	/**
	 * Get the download link from the store and install the package.
	 *
	 * @param array<string, mixed> $free Registry 'free' entry.
	 * @return true|\WP_Error
	 */
	private static function download( array $free ) {
		$params = array(
			'item_id' => $free['item_id'],
			'license' => $free['key'],
		);
		// The store only hands out a download once the key is activated for this site.
		self::licence_request( array( 'edd_action' => 'activate_license' ) + $params );
		$reply   = self::licence_request( array( 'edd_action' => 'get_version' ) + $params );
		$package = is_object( $reply ) ? (string) ( $reply->download_link ?? $reply->package ?? '' ) : '';
		if ( '' === $package ) {
			return new \WP_Error( 'wb_gam_addon_no_package', __( 'The store did not answer with a download. Please try again, or use Learn more to download it.', 'wb-gamification' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$skin   = new \WP_Ajax_Upgrader_Skin();
		$result = ( new \Plugin_Upgrader( $skin ) )->install( $package );
		if ( true === $result ) {
			return true;
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $skin->get_errors()->has_errors() ? $skin->get_errors() : new \WP_Error( 'wb_gam_addon_failed', __( 'WordPress could not write the plugin folder. Download it with Learn more and upload it under Plugins > Add Plugin.', 'wb-gamification' ) );
	}

	/**
	 * One licence-server request through the bundled SDK, with its fallback host.
	 *
	 * @param array<string, mixed> $params EDD Software Licensing parameters.
	 * @return object|false
	 */
	private static function licence_request( array $params ) {
		$api = '\\EasyDigitalDownloads\\Updater\\Requests\\API';
		if ( ! class_exists( $api ) ) {
			return false;
		}
		$api::set_fallback( WB_GAM_LICENCE_HOST, 'https://wbcomdesigns.com' );
		return ( new $api( WB_GAM_LICENCE_HOST ) )->make_request( $params );
	}
}
