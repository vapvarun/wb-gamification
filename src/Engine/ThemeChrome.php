<?php
/**
 * The active theme's header and footer around a page this plugin renders itself
 * (the public profile and the badge share page).
 *
 * Classic themes: get_header() / get_footer(). Block themes have no header.php, so
 * get_header() falls back to WordPress's bare theme-compat chrome and logs a
 * deprecation notice (card 10570385629); they get the theme's own header and footer
 * template parts inside the block-theme document instead.
 *
 * @package WB_Gamification
 */

namespace WBGam\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Opens and closes a plugin-rendered page in the theme's chrome.
 */
final class ThemeChrome {

	/**
	 * Footer markup rendered with the header, so both parts' block styles print in <head>.
	 *
	 * @var string
	 */
	private static string $footer = '';

	/**
	 * Print the document start and the theme's header.
	 */
	public static function header(): void {
		if ( ! wp_is_block_theme() ) {
			get_header();
			return;
		}
		// What core's block-template canvas adds: the viewport meta tag and an unconditional title tag.
		// Both are core-private functions, so each is used only while core still has it.
		if ( function_exists( '_block_template_viewport_meta_tag' ) ) {
			add_action( 'wp_head', '_block_template_viewport_meta_tag', 0 );
		}
		if ( function_exists( '_block_template_render_title_tag' ) ) {
			remove_action( 'wp_head', '_wp_render_title_tag', 1 );
			add_action( 'wp_head', '_block_template_render_title_tag', 1 );
		}
		// Render the parts before wp_head() so their block styles are enqueued in time.
		$header       = do_blocks( '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->' );
		self::$footer = do_blocks( '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
		<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
		<?php wp_body_open(); ?>
<div class="wp-site-blocks">
		<?php
		echo $header; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core-rendered template part.
		echo '<main class="wp-block-group">';
	}

	/**
	 * Print the theme's footer and the document end.
	 */
	public static function footer(): void {
		if ( ! wp_is_block_theme() ) {
			get_footer();
			return;
		}
		echo '</main>';
		echo self::$footer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core-rendered template part.
		?>
</div>
		<?php wp_footer(); ?>
</body>
</html>
		<?php
	}
}
