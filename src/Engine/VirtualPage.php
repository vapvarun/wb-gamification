<?php
/**
 * WB Gamification - make a page this plugin renders itself look like a real page.
 *
 * The member profile (/u/name/) and the badge share page have no post of their own, so WordPress
 * treats the request as the blog home, and page builders, theme per-page settings and SEO plugins
 * all look up "the page being viewed" and find the wrong one. Both pages now identify as the Hub
 * page (a real post, kept in wb_gam_hub_page_id) while the plugin still renders its own content.
 * Their own title and address are handed to Yoast and Rank Math, which would otherwise print the
 * Hub page's.
 *
 * @package WB_Gamification
 * @since   1.7.2
 */

namespace WBGam\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Gives a plugin-rendered request a real post identity and its own SEO title and address.
 */
final class VirtualPage {

	/**
	 * WordPress still thinks a plugin-rendered request is the blog home, so SEO plugins would print
	 * the blog's title and address. Set first thing, for every outcome (profile, private, redirect).
	 *
	 * @return void
	 */
	public static function not_the_blog_home(): void {
		global $wp_query;
		$wp_query->is_home = false;
	}

	/**
	 * Identify the current request as the Hub page, if there is one, and set its title and address.
	 *
	 * @param string $title     Title of this page.
	 * @param string $canonical Address of this page.
	 * @return void
	 */
	public static function adopt( string $title, string $canonical ): void {
		global $wp_query, $post;

		self::not_the_blog_home();

		$hub = (int) get_option( 'wb_gam_hub_page_id', 0 );
		$hub = $hub > 0 ? get_post( $hub ) : null;
		if ( $hub instanceof \WP_Post && 'publish' === $hub->post_status && 'page' === $hub->post_type ) {
			$wp_query->is_page           = true;
			$wp_query->is_singular       = true;
			$wp_query->queried_object    = $hub;
			$wp_query->queried_object_id = $hub->ID;
			$wp_query->post              = $hub;
			$wp_query->posts             = array( $hub );
			$wp_query->post_count        = 1;
			$wp_query->found_posts       = 1;
			$post                        = $hub; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the request's identity is the point.
			setup_postdata( $hub );
		}

		// Core's canonical and short link would now name the Hub page; the page prints its own address.
		remove_action( 'wp_head', 'rel_canonical' );
		remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );

		// Yoast and Rank Math would print the Hub page's title and address: give them ours.
		$value = static fn() => $title;
		$url   = static fn() => $canonical;
		foreach ( array( 'wpseo_title', 'wpseo_opengraph_title', 'wpseo_twitter_title', 'rank_math/frontend/title', 'rank_math/opengraph/facebook/og_title' ) as $hook ) {
			add_filter( $hook, $value, PHP_INT_MAX );
		}
		foreach ( array( 'wpseo_canonical', 'wpseo_opengraph_url' ) as $hook ) {
			add_filter( $hook, $url, PHP_INT_MAX );
		}
		// Rank Math prints nothing for these pages and would print the Hub page's if it did: the page prints its own.
		foreach ( array( 'rank_math/frontend/canonical', 'rank_math/opengraph/facebook/og_url' ) as $hook ) {
			add_filter( $hook, '__return_false', PHP_INT_MAX );
		}
	}

	/**
	 * Does Yoast print this page's canonical and og:url (from the filters above)? Rank Math does not.
	 *
	 * @return bool
	 */
	public static function seo_prints_address(): bool {
		return defined( 'WPSEO_VERSION' );
	}
}
