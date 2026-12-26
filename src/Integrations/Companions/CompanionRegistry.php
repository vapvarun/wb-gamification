<?php
/**
 * The Wbcom plugins offered on the Add-ons page.
 *
 * @package WB_Gamification
 */

namespace WBGam\Integrations\Companions;

defined( 'ABSPATH' ) || exit;

/**
 * Catalog and status of each plugin.
 */
final class CompanionRegistry {

	/**
	 * Every plugin on the Add-ons page: label, why, detect, free (item_id, key, basename), store_url.
	 *
	 * The keys are the public free-download keys, the same for every site.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		/**
		 * Filter the plugins on the Add-ons page.
		 *
		 * @param array<string, array<string, mixed>> $companions Slug => entry.
		 */
		return (array) apply_filters(
			'wb_gam_companions',
			array(
				'buddynext'            => array(
					'label'     => 'BuddyNext',
					'why'       => __( 'Profiles, an activity feed and spaces for your members.', 'wb-gamification' ),
					'detect'    => static fn(): bool => defined( 'BUDDYNEXT_VERSION' ),
					'free'      => array(
						'item_id'  => 1664401,
						'key'      => 'buddynext9a3c7e1d5f2b8a4c6e0d9b7f1a2c8e55',
						'basename' => 'buddynext/buddynext.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/buddynext/',
					'unlocks'   => __( 'Points for posts, comments, followers and joining spaces.', 'wb-gamification' ),
				),
				'wpmediaverse'         => array(
					'label'     => 'MediaVerse',
					'why'       => __( 'Photo and video albums, and private messages.', 'wb-gamification' ),
					'detect'    => static fn(): bool => defined( 'MVS_VERSION' ),
					'free'      => array(
						'item_id'  => 1660826,
						'key'      => 'wbcomfree7a9c2e5d1f8b4c6a3e0d9b2f7c1a8e44',
						'basename' => 'wpmediaverse/wpmediaverse.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/mediaverse/',
					'unlocks'   => __( 'Points for uploads, likes, comments and new followers.', 'wb-gamification' ),
				),
				'jetonomy'             => array(
					'label'     => 'Jetonomy',
					'why'       => __( 'Discussions and questions with voted answers.', 'wb-gamification' ),
					'detect'    => static fn(): bool => defined( 'JETONOMY_VERSION' ),
					'free'      => array(
						'item_id'  => 1660320,
						'key'      => 'wbcomfreec7e2a9b45d8f1c3e6a0b9d2f7c4e8a11',
						'basename' => 'jetonomy/jetonomy.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/jetonomy/',
					'unlocks'   => __( 'Points for topics, replies, accepted answers and joining spaces.', 'wb-gamification' ),
				),
				'eventonomy'           => array(
					'label'     => 'Eventonomy',
					'why'       => __( 'Events, RSVPs and calendars.', 'wb-gamification' ),
					'detect'    => static fn(): bool => defined( 'EVENTONOMY_VERSION' ),
					'free'      => array(
						'item_id'  => 1666307,
						'key'      => 'eventonomyfree7a9c2e5d1f8b4c6a3e0d9b2f7c1a8e44',
						'basename' => 'eventonomy/eventonomy.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/eventonomy/',
					'unlocks'   => __( 'Points for submitting an event and booking a place.', 'wb-gamification' ),
				),
				'learnomy'             => array(
					'label'     => 'Learnomy',
					'why'       => __( 'Courses, quizzes and certificates.', 'wb-gamification' ),
					'detect'    => static fn(): bool => defined( 'LEARNOMY_VERSION' ),
					'free'      => array(
						'item_id'  => 1662698,
						'key'      => 'wbcomfree5d8a1f3c7b2e9a4c6f0d1e8b3c9a7f25',
						'basename' => 'learnomy/learnomy.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/learnomy/',
					'unlocks'   => __( 'Points for finished lessons, passed quizzes and certificates.', 'wb-gamification' ),
				),
				'wb-listora'           => array(
					'label'     => 'Listora',
					'why'       => __( 'A directory where members add their own listings.', 'wb-gamification' ),
					'detect'    => static fn(): bool => defined( 'WB_LISTORA_VERSION' ),
					'free'      => array(
						'item_id'  => 1662779,
						'key'      => 'wbcomfree8a5d1c7e3f2b9a4c6e0d1b7f9c2a6e55',
						'basename' => 'wb-listora/wb-listora.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/listora/',
					'unlocks'   => __( 'Points for listings, reviews and claims.', 'wb-gamification' ),
				),
				'wp-career-board'      => array(
					'label'     => 'WP Career Board',
					'why'       => __( 'A job board with applications and company profiles.', 'wb-gamification' ),
					'detect'    => static fn(): bool => defined( 'WCB_VERSION' ),
					'free'      => array(
						'item_id'  => 1659888,
						'key'      => 'wbcomfree5b8c1e7a9d3f2a4c6e0d1b7f9c2a6e00',
						'basename' => 'wp-career-board/wp-career-board.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/wp-career-board/',
					'unlocks'   => __( 'Points for posting a job, applying and getting hired.', 'wb-gamification' ),
				),
				'wbcom-demo-installer' => array(
					'label'     => 'Wbcom Assistant',
					'why'       => __( 'Sets up your site and fills it with sample people and content, then removes the samples in one click.', 'wb-gamification' ),
					'detect'    => static fn(): bool => defined( 'WBCOM_DEMO_DIR' ),
					'free'      => array(
						'item_id'  => 1635604,
						'key'      => 'wbcomassistantfree9f2c8a4e7d1b6c3f0a5e8d2b4c7f1a69',
						'basename' => 'wbcom-demo-installer/wbcom-demo-installer.php',
					),
					'store_url' => 'https://wbcomdesigns.com/downloads/wbcom-demo-installer/',
					'screen'    => 'wbcom-demo',
					'logo'      => 'wbcom',
				),
			)
		);
	}

	/**
	 * Whether a plugin is 'active', 'installed_inactive' or 'not_installed'.
	 *
	 * @param string $slug Plugin slug.
	 * @return string
	 */
	public static function status( string $slug ): string {
		$entry = self::all()[ $slug ] ?? array();
		if ( is_callable( $entry['detect'] ?? null ) && $entry['detect']() ) {
			return 'active';
		}
		$basename = (string) ( $entry['free']['basename'] ?? '' );
		return '' !== $basename && file_exists( WP_PLUGIN_DIR . '/' . $basename ) ? 'installed_inactive' : 'not_installed';
	}
}
