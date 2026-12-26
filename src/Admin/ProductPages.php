<?php
/**
 * The Add-ons page every Wbcom plugin shares. There is no Pro edition, so no Free vs Pro page.
 *
 * @package WB_Gamification
 */

namespace WBGam\Admin;

use WBGam\Integrations\Companions\CompanionRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Same markup and wording in every plugin; only the prefix and the rows differ.
 */
final class ProductPages {

	/**
	 * The Add-ons page: the Collection card, then what this site already has, then what it can add.
	 *
	 * @param bool $offer Whether to show the Collection card.
	 * @return void
	 */
	public static function render_addons( bool $offer = true ): void {
		$groups = array(
			'here' => array(),
			'add'  => array(),
		);
		foreach ( CompanionRegistry::all() as $slug => $item ) {
			$item['status'] = CompanionRegistry::status( (string) $slug );
			$groups[ 'not_installed' === $item['status'] ? 'add' : 'here' ][ $slug ] = $item;
		}
		$titles = array(
			'here' => __( 'On this site', 'wb-gamification' ),
			'add'  => __( 'Add to your site', 'wb-gamification' ),
		);

		echo '<div class="wbgam-pages">';
		if ( $offer ) {
			CollectionOffer::render_card();
		}
		foreach ( array_filter( $groups ) as $key => $items ) {
			echo '<h2 class="wbgam-pages__group">' . esc_html( $titles[ $key ] ) . '</h2><div class="wbgam-pages__grid">';
			foreach ( $items as $slug => $item ) {
				self::render_addon( (string) $slug, $item );
			}
			echo '</div>';
		}
		if ( $offer ) {
			self::render_themes();
		}
		echo '</div>';
	}

	/**
	 * Our three themes: the one in use, or how to get it.
	 *
	 * @return void
	 */
	private static function render_themes(): void {
		$themes = array(
			'buddyx'      => array( 'BuddyX', __( 'Free community theme. Our plugins follow its colors and its dark mode.', 'wb-gamification' ), 'https://wbcomdesigns.com/downloads/buddyx-theme/' ),
			'buddyx-pro'  => array( 'BuddyX Pro', __( 'Everything in BuddyX, with more header, layout and color choices.', 'wb-gamification' ), 'https://wbcomdesigns.com/downloads/buddyx-pro-theme/' ),
			'reign-theme' => array( 'Reign', __( 'Premium community theme with ready-made designs you can start from.', 'wb-gamification' ), 'https://wbcomdesigns.com/downloads/reign-theme/' ),
		);
		echo '<h2 class="wbgam-pages__group">' . esc_html__( 'Recommended themes', 'wb-gamification' ) . '</h2><div class="wbgam-pages__grid">';
		foreach ( $themes as $slug => list( $name, $why, $store ) ) {
			$active = get_template() === $slug;
			$here   = $active || wp_get_theme( $slug )->exists();
			$badge  = 'buddyx' === $slug ? __( 'Free', 'wb-gamification' ) : __( 'Premium', 'wb-gamification' );
			if ( $here ) {
				$badge = $active ? __( 'Active', 'wb-gamification' ) : __( 'Installed, not active', 'wb-gamification' );
			}
			?>
			<div class="wbgam-pages__card">
				<div class="wbgam-pages__head">
					<img src="<?php echo esc_url( WB_GAM_URL . 'assets/images/companions/' . ( 'reign-theme' === $slug ? $slug : 'buddyx' ) . '.svg' ); ?>" alt="" width="40" height="40" loading="lazy" />
					<h3><?php echo esc_html( $name ); ?></h3>
					<span class="wbgam-pages__badge is-<?php echo $active ? 'active' : ( $here ? 'installed_inactive' : 'not_installed' ); ?>"><?php echo esc_html( $badge ); ?></span>
				</div>
				<p><?php echo esc_html( $why ); ?></p>
				<div class="wbgam-pages__actions">
					<?php if ( $active && current_user_can( 'customize' ) ) : ?>
						<a href="<?php echo esc_url( admin_url( 'customize.php' ) ); ?>"><?php esc_html_e( 'Customize', 'wb-gamification' ); ?></a>
					<?php elseif ( $here && current_user_can( 'switch_themes' ) ) : ?>
						<a class="wbgam-pages__button" href="<?php echo esc_url( admin_url( 'themes.php?theme=' . $slug ) ); ?>"><?php esc_html_e( 'Preview and activate', 'wb-gamification' ); ?></a>
					<?php elseif ( 'buddyx' === $slug && current_user_can( 'install_themes' ) ) : ?>
						<a class="wbgam-pages__button" href="<?php echo esc_url( admin_url( 'theme-install.php?theme=buddyx' ) ); ?>"><?php esc_html_e( 'Install free', 'wb-gamification' ); ?></a>
					<?php endif; ?>
					<a href="<?php echo esc_url( $store ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more', 'wb-gamification' ); ?><span class="screen-reader-text"> <?php echo esc_html( $name ); ?></span></a>
				</div>
			</div>
			<?php
		}
		echo '</div>';
	}

	/**
	 * One plugin card: what it is, whether it is here, and the one thing to do next.
	 *
	 * @param string               $slug Plugin slug.
	 * @param array<string, mixed> $item Registry entry plus its 'status'.
	 * @return void
	 */
	private static function render_addon( string $slug, array $item ): void {
		$badges  = array(
			// Only an entry that says what it adds is really connected; the others just run on the same site.
			'active'             => empty( $item['unlocks'] ) ? __( 'Active', 'wb-gamification' ) : __( 'Connected', 'wb-gamification' ),
			'installed_inactive' => __( 'Installed, not active', 'wb-gamification' ),
			'not_installed'      => __( 'Not installed', 'wb-gamification' ),
		);
		$status  = (string) $item['status'];
		$label   = (string) ( $item['label'] ?? $slug );
		$store   = (string) ( $item['store_url'] ?? '' );
		$unlocks = (string) ( $item['unlocks'] ?? '' );
		$adds    = '' !== $unlocks ? $unlocks : (string) ( $item['with_pro'] ?? '' );
		// Each of our plugins opens on the page named after its folder; Listora drops the prefix.
		$screen = 'active' === $status ? menu_page_url( (string) ( $item['screen'] ?? ( 'wb-listora' === $slug ? 'listora' : $slug ) ), false ) : '';
		// Without a store key there is nothing to install from: the store page has the free download.
		$get_it = 'not_installed' === $status && empty( $item['free']['key'] );
		?>
		<div class="wbgam-pages__card">
			<div class="wbgam-pages__head">
				<img src="<?php echo esc_url( WB_GAM_URL . 'assets/images/companions/' . sanitize_file_name( (string) ( $item['logo'] ?? $slug ) ) . '.svg' ); ?>" alt="" width="40" height="40" loading="lazy" />
				<h3><?php echo esc_html( $label ); ?></h3>
				<span class="wbgam-pages__badge is-<?php echo esc_attr( $status ); ?>"><?php echo esc_html( $badges[ $status ] ); ?></span>
			</div>
			<p><?php echo esc_html( (string) ( $item['why'] ?? '' ) ); ?></p>
			<?php if ( '' !== $adds ) : ?>
				<p class="wbgam-pages__unlocks<?php echo 'active' === $status && '' !== $unlocks ? ' is-active' : ''; ?>"><?php echo esc_html( $adds ); ?></p>
			<?php endif; ?>
			<div class="wbgam-pages__actions">
				<?php if ( 'active' !== $status && ! $get_it && current_user_can( 'install_plugins' ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="wb_gam_install_companion">
						<input type="hidden" name="companion" value="<?php echo esc_attr( $slug ); ?>">
						<?php wp_nonce_field( 'wb_gam_install_companion_' . $slug, '_wpnonce', true ); ?>
						<button type="submit" class="wbgam-pages__button"><?php echo 'installed_inactive' === $status ? esc_html__( 'Activate', 'wb-gamification' ) : esc_html__( 'Install free', 'wb-gamification' ); ?><span class="screen-reader-text"> <?php echo esc_html( $label ); ?></span></button>
					</form>
				<?php endif; ?>
				<?php if ( '' !== $screen ) : ?>
					<a href="<?php echo esc_url( $screen ); ?>"><?php esc_html_e( 'Open', 'wb-gamification' ); ?><span class="screen-reader-text"> <?php echo esc_html( $label ); ?></span></a>
				<?php endif; ?>
				<?php if ( '' !== $store ) : ?>
					<a<?php echo $get_it ? ' class="wbgam-pages__button"' : ''; ?> href="<?php echo esc_url( $store ); ?>" target="_blank" rel="noopener noreferrer"><?php echo $get_it ? esc_html__( 'Get it free', 'wb-gamification' ) : esc_html__( 'Learn more', 'wb-gamification' ); ?><span class="screen-reader-text"> <?php echo esc_html( $label ); ?></span></a>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
