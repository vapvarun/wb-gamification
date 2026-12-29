<?php
/**
 * Finishing the setup: what is still missing, and saving the owner's answers.
 *
 * The Setup screen and the run-setup ability save through finish(); the plan they save is
 * SetupWizard::plan(), so both launch the same way.
 *
 * @package WB_Gamification
 * @since   1.7.3
 */

namespace WBGam\Services;

use WBGam\Admin\SettingsPage;
use WBGam\Admin\SetupWizard;
use WBGam\Engine\Installer;
use WBGam\Engine\Launch;
use WBGam\Engine\ModuleToggles;
use WBGam\Engine\Privacy;
use WBGam\Engine\Registry;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and finishes the setup.
 */
final class SetupService {

	/**
	 * Whether members can use gamification, and each step. Steps that are not required are advice.
	 *
	 * @return array{complete:bool, steps:array<int, array<string, mixed>>}
	 */
	public static function state(): array {
		global $wpdb;
		$page  = self::hub_page();
		$steps = array(
			self::step( 'answers', __( 'Choose what members earn for', 'wb-gamification' ), true, (bool) get_option( SetupWizard::COMPLETED_OPTION ), __( 'Setup has not been answered or skipped.', 'wb-gamification' ), 'admin.php?page=wb-gamification-setup' ),
			self::step( 'page', __( 'Have a Gamification page', 'wb-gamification' ), true, $page > 0, __( 'The Gamification page is missing or not published.', 'wb-gamification' ), 'edit.php?post_type=page' ),
			self::step( 'live', __( 'Open it to members', 'wb-gamification' ), true, Launch::is_live(), __( 'Members earn and see nothing until you launch.', 'wb-gamification' ), 'admin.php?page=wb-gamification' ),
			self::step( 'menu', __( 'Add the Gamification page to your menu', 'wb-gamification' ), false, $page > 0 && SettingsPage::hub_in_menu( $page ), __( 'No menu links to the page.', 'wb-gamification' ), wp_is_block_theme() ? 'site-editor.php?p=%2Fnavigation' : 'nav-menus.php' ),
		);
		if ( ModuleToggles::enabled( 'challenges' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one row, on an owner's request.
			$has     = (bool) $wpdb->get_var( "SELECT 1 FROM {$wpdb->prefix}wb_gam_challenges LIMIT 1" );
			$steps[] = self::step( 'challenge', __( 'Create a first challenge', 'wb-gamification' ), false, $has, __( 'There is no challenge yet.', 'wb-gamification' ), 'admin.php?page=wb-gam-challenges' );
		}
		return array(
			'complete' => ! array_filter( $steps, static fn( array $step ): bool => $step['required'] && ! $step['done'] ),
			'steps'    => $steps,
		);
	}

	/**
	 * One step of the answer.
	 *
	 * @param string $id       Step id.
	 * @param string $label    What to do.
	 * @param bool   $required Members cannot use gamification without it.
	 * @param bool   $done     Whether it is done.
	 * @param string $missing  What is missing when it is not.
	 * @param string $where    Admin address, without the site.
	 * @return array<string, mixed>
	 */
	private static function step( string $id, string $label, bool $required, bool $done, string $missing, string $where ): array {
		return array(
			'id'       => $id,
			'label'    => $label,
			'required' => $required,
			'done'     => $done,
			'missing'  => $done ? '' : $missing,
			'where'    => admin_url( $where ),
		);
	}

	/**
	 * The published Gamification page, or 0.
	 *
	 * @return int
	 */
	private static function hub_page(): int {
		$id = (int) get_option( 'wb_gam_hub_page_id', 0 );
		return $id && 'publish' === get_post_status( $id ) ? $id : 0;
	}

	/**
	 * Finish the setup with the answers sent. What the owner already chose is kept.
	 *
	 * @param array<string, mixed> $input   See AdminController::setup_args().
	 * @param bool                 $dry_run Say what would happen without doing it.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function run( array $input, bool $dry_run = false ): array|WP_Error {
		$plugins = array_map( 'strval', array_keys( SetupWizard::groups() ) );
		$chosen  = array_map( 'strval', (array) ( $input['plugins'] ?? $plugins ) );
		$unknown = array_diff( $chosen, $plugins );
		if ( $unknown ) {
			/* translators: 1: plugin asked for, 2: comma-separated plugins found on this site. */
			return new WP_Error( 'wb_gam_bad_setup', sprintf( __( '%1$s is not on this site. Plugins to reward: %2$s.', 'wb-gamification' ), (string) reset( $unknown ), implode( ', ', $plugins ) ) . ' ' . __( 'Nothing was changed.', 'wb-gamification' ), array( 'status' => 400 ) );
		}
		$launch = ! empty( $input['launch'] ) && ! Launch::is_live();
		if ( $launch && ! $dry_run && empty( $input['confirm'] ) ) {
			return new WP_Error( 'wb_gam_confirm_launch', __( 'Launching opens gamification to every member and visitor. Ask the site owner first, then send confirm: true.', 'wb-gamification' ) . ' ' . __( 'Nothing was changed.', 'wb-gamification' ), array( 'status' => 400 ) );
		}

		$actions = Registry::get_actions();
		$form    = $input;
		// Every action stays on or off as it is; a plugin left out switches all of its actions off.
		$form['plugins'] = $chosen;
		$form['on']      = array_filter( array_map( static fn( $id ): bool => (bool) get_option( 'wb_gam_enabled_' . $id, true ), array_combine( array_keys( $actions ), array_keys( $actions ) ) ) );
		$form['pace']    = $input['pace'] ?? 'keep';
		$plan            = SetupWizard::plan( $actions, $form, (array) get_option( 'wb_gam_action_overrides', array() ), self::site() );

		$answers = array(
			'plugins'            => array_filter( array_keys( $plan ), static fn( $option ): bool => str_starts_with( (string) $option, 'wb_gam_enabled_' ) ),
			'pace'               => array( 'wb_gam_action_overrides' ),
			'leaderboard'        => array( 'wb_gam_leaderboard_authority' ),
			'profile_public'     => array( 'wb_gam_profile_public_enabled' ),
			'email_level_up'     => array( 'wb_gam_email_level_up' ),
			'email_badge_earned' => array( 'wb_gam_email_badge_earned' ),
			'email_weekly'       => array( 'wb_gam_weekly_email_enabled' ),
		);
		$done    = (bool) get_option( SetupWizard::COMPLETED_OPTION );
		$save    = array();
		$saved   = array();
		$kept    = array();
		foreach ( array_intersect_key( $answers, $input ) as $name => $options ) {
			$options = array_intersect( $options, array_keys( $plan ) );
			$chose   = $done || ! $options || array_filter( $options, static fn( $option ): bool => null !== get_option( $option, null ) );
			if ( $chose ) {
				$kept[] = $name;
				continue;
			}
			$saved[] = $name;
			$save   += array_intersect_key( $plan, array_flip( $options ) );
		}

		$had_page = self::hub_page() > 0;
		if ( ! $dry_run ) {
			Installer::maybe_create_hub_page();
			self::finish( $save, $launch );
		}
		return array(
			'dry_run'  => $dry_run,
			'saved'    => $saved,
			'kept'     => $kept,
			'page'     => ! $had_page && ( $dry_run || self::hub_page() > 0 ),
			'launched' => $launch,
		) + self::state();
	}

	/**
	 * What of the site SetupWizard::plan() needs to know.
	 *
	 * @return array{jetonomy:bool, host_privacy:bool}
	 */
	public static function site(): array {
		return array(
			'jetonomy'     => defined( 'JETONOMY_VERSION' ),
			'host_privacy' => Privacy::host_decides(),
			'host_emails'  => \WBGam\Engine\WeeklyEmailEngine::defers_to_host(),
		);
	}

	/**
	 * Save the plan and mark the setup answered.
	 *
	 * @param array<string, mixed> $plan   Option => value.
	 * @param bool                 $launch Open the community to members.
	 * @return void
	 */
	public static function finish( array $plan, bool $launch ): void {
		foreach ( $plan as $option => $value ) {
			update_option( $option, $value, 'wb_gam_action_overrides' === $option ? false : null );
		}
		if ( $launch ) {
			Launch::set_live( true );
		}
		update_option( SetupWizard::COMPLETED_OPTION, true );
		// Setup is answered: the activation redirect has nothing left to ask. Left behind,
		// SetupWizard::maybe_redirect() sends the owner straight back from Overview.
		delete_option( SetupWizard::PENDING_REDIRECT_OPTION );

		/**
		 * Fires after Setup has been saved.
		 *
		 * @param string $choice 'launch' or 'skip'.
		 */
		do_action( 'wb_gamification_setup_wizard_completed', $launch ? 'launch' : 'skip' );
	}
}
