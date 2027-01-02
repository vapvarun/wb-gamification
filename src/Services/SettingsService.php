<?php
/**
 * The one list of owner settings: what each is, where it lives in the admin, what it accepts,
 * and how it is read and stored.
 *
 * Read by the settings screen when it saves, by /admin/settings and by the get-settings and
 * update-settings abilities, so a limit or a rule exists once. A new option on the screen needs
 * a row here to be saved, and is then reachable by an assistant too.
 *
 * Not listed: the pay of each earning action (POST /actions/{id}/overrides, its own abilities) and
 * the staff permissions matrix, which hands out admin powers and stays a decision made on the screen.
 *
 * @package WB_Gamification
 * @since   1.7.3
 */

namespace WBGam\Services;

use WBGam\Admin\SettingsPage;
use WBGam\API\CohortSettingsController;
use WBGam\API\SSEController;
use WBGam\Engine\Appearance;
use WBGam\Engine\CohortEngine;
use WBGam\Engine\FeatureFlags;
use WBGam\Engine\LeaderboardEngine;
use WBGam\Engine\LoginBonusEngine;
use WBGam\Engine\ModuleToggles;
use WBGam\Engine\NotificationBridge;
use WBGam\Engine\Privacy;
use WBGam\Engine\RankAutomation;
use WBGam\Engine\WeeklyEmailEngine;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Finds, checks and stores the plugin's settings.
 */
final class SettingsService {

	/**
	 * Option holding the league settings.
	 */
	private const COHORT = 'wb_gam_cohort_settings';

	/**
	 * Section id => its name on the settings screen.
	 *
	 * @return array<string, string>
	 */
	private static function section_labels(): array {
		return array(
			'points'     => __( 'Points history and expiry', 'wb-gamification' ),
			'kudos'      => __( 'Kudos', 'wb-gamification' ),
			'engagement' => __( 'Engagement', 'wb-gamification' ),
			'emails'     => __( 'Emails', 'wb-gamification' ),
			'appearance' => __( 'Appearance', 'wb-gamification' ),
			'realtime'   => __( 'Realtime', 'wb-gamification' ),
			'modules'    => __( 'Modules', 'wb-gamification' ),
			'leagues'    => __( 'Cohort leagues', 'wb-gamification' ),
			'rules'      => __( 'Rank automation', 'wb-gamification' ),
			'access'     => __( 'Access', 'wb-gamification' ),
		);
	}

	/**
	 * Every setting, keyed by id. An id is the option it is stored in, or option.key.
	 *
	 * A row: section, label, type (boolean, integer, choice, text, color, slug, list, users, tiers,
	 * rules), default, and where they apply description, min, max, choices (value => label), locked
	 * (why it cannot be changed here), get and set (when it is more than one plain option), filled
	 * (may not be empty), confirm (callable( old, new ): bool, the change needs the owner's word).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function rows(): array {
		$shorter  = static fn( $old, $new ): bool => $new > 0 && ( 0 === $old || $new < $old );
		$expiring = static fn(): bool => (bool) get_option( 'wb_gam_points_decay_enabled', false );

		$rows = array(
			'wb_gam_log_retention_months'    => array(
				'section'     => 'points',
				'label'       => __( 'Keep points history for (months)', 'wb-gamification' ),
				'description' => __( '0 keeps everything. A shorter time deletes older history for good; balances stay.', 'wb-gamification' ),
				'type'        => 'integer',
				'default'     => 0,
				'min'         => 0,
				'max'         => 24,
				'confirm'     => $shorter,
			),
			'wb_gam_events_retention_months' => array(
				'section'     => 'points',
				'label'       => __( 'Keep the activity log for (months)', 'wb-gamification' ),
				'description' => __( 'A shorter time deletes older entries for good.', 'wb-gamification' ),
				'type'        => 'integer',
				'default'     => 12,
				'min'         => 1,
				'max'         => 60,
				'confirm'     => $shorter,
			),
			'wb_gam_points_decay_enabled'    => array(
				'section'     => 'points',
				'label'       => __( 'Points expire when a member is inactive', 'wb-gamification' ),
				'description' => __( 'Takes points away from members who stop taking part.', 'wb-gamification' ),
				'type'        => 'boolean',
				'default'     => false,
				'confirm'     => static fn( $old, $new ): bool => (bool) $new,
			),
			'wb_gam_points_decay_days'       => array(
				'section' => 'points',
				'label'   => __( 'Points expire after (days inactive)', 'wb-gamification' ),
				'type'    => 'integer',
				'default' => 90,
				'min'     => 1,
				'max'     => 3650,
				'confirm' => static fn( $old, $new ): bool => $new < $old && $expiring(),
			),
			'wb_gam_points_decay_percent'    => array(
				'section' => 'points',
				'label'   => __( 'How much of the balance expires (percent)', 'wb-gamification' ),
				'type'    => 'integer',
				'default' => 100,
				'min'     => 1,
				'max'     => 100,
				'confirm' => static fn( $old, $new ): bool => $new > $old && $expiring(),
			),
			'wb_gam_kudos_daily_limit'       => array(
				'section'     => 'kudos',
				'label'       => __( 'Kudos that earn points, per member and day', 'wb-gamification' ),
				'description' => __( 'Members can send more; those earn no points.', 'wb-gamification' ),
				'type'        => 'integer',
				'default'     => 5,
				'min'         => 1,
				'max'         => 999,
			),
			'wb_gam_kudos_receiver_points'   => array(
				'section' => 'kudos',
				'label'   => __( 'Points for receiving kudos', 'wb-gamification' ),
				'type'    => 'integer',
				'default' => 5,
				'min'     => 0,
				'max'     => 9999,
			),
			'wb_gam_kudos_giver_points'      => array(
				'section' => 'kudos',
				'label'   => __( 'Points for giving kudos', 'wb-gamification' ),
				'type'    => 'integer',
				'default' => 2,
				'min'     => 0,
				'max'     => 9999,
			),
			'wb_gam_hub_anon_leaderboard'    => array(
				'section'     => 'engagement',
				'label'       => __( 'Show logged-out visitors a top-3 leaderboard on the hub', 'wb-gamification' ),
				'description' => __( 'Members who opt out of the leaderboard never appear.', 'wb-gamification' ),
				'type'        => 'boolean',
				'default'     => true,
			),
			'wb_gam_login_bonus_enabled'     => array(
				'section' => 'engagement',
				'label'   => __( 'Award a daily login bonus', 'wb-gamification' ),
				'type'    => 'boolean',
				'default' => true,
			),
			'wb_gam_login_bonus_tiers'       => array(
				'section'     => 'engagement',
				'label'       => __( 'Login bonus ladder', 'wb-gamification' ),
				'description' => __( 'One step per line as day:points, for example 7:50. Empty restores the default ladder.', 'wb-gamification' ),
				'type'        => 'tiers',
				'default'     => '',
				'get'         => static function (): string {
					$lines = array();
					foreach ( LoginBonusEngine::get_tiers() as $day => $points ) {
						$lines[] = $day . ':' . $points;
					}
					return implode( "\n", $lines );
				},
				'set'         => static function ( $value ): void {
					$tiers = self::parse_tiers( (string) $value );
					if ( $tiers ) {
						update_option( 'wb_gam_login_bonus_tiers', (string) wp_json_encode( $tiers ) );
					} else {
						delete_option( 'wb_gam_login_bonus_tiers' );
					}
				},
			),
			'wb_gam_streak_grace_days'       => array(
				'section' => 'engagement',
				'label'   => __( 'Days a member can miss before a streak breaks', 'wb-gamification' ),
				'type'    => 'integer',
				'default' => 1,
				'min'     => 0,
				'max'     => 30,
			),
			'wb_gam_streak_milestone_bonus'  => array(
				'section'     => 'engagement',
				'label'       => __( 'Streak milestone bonus points', 'wb-gamification' ),
				'description' => __( 'Awarded at 7, 30, 100 and 365 days.', 'wb-gamification' ),
				'type'        => 'integer',
				'default'     => 10,
				'min'         => 0,
				'max'         => 100000,
			),
			'wb_gam_weekly_email_enabled'    => array(
				'section' => 'engagement',
				'label'   => __( 'Send the weekly recap email', 'wb-gamification' ),
				'type'    => 'boolean',
				'default' => true,
				'locked'  => WeeklyEmailEngine::defers_to_host() ? __( 'BuddyNext handles member emails on this site.', 'wb-gamification' ) : '',
				'get'     => static fn(): bool => (bool) (int) get_option( 'wb_gam_weekly_email_enabled', 1 ) && FeatureFlags::is_enabled( 'weekly_emails' ),
				'set'     => static function ( $value ): void {
					// One switch: the send option and the engine flag together.
					update_option( 'wb_gam_weekly_email_enabled', $value ? 1 : 0 );
					self::set_feature( 'weekly_emails', (bool) $value );
				},
			),
			'wb_gam_weekly_email_subject'    => array(
				'section'     => 'engagement',
				'label'       => __( 'Weekly recap subject line', 'wb-gamification' ),
				'description' => __( 'Empty restores the default subject.', 'wb-gamification' ),
				'type'        => 'text',
				/* translators: %s = site name */
				'default'     => sprintf( __( 'Your week in %s', 'wb-gamification' ), get_bloginfo( 'name' ) ),
				'set'         => static function ( $value ): void {
					if ( '' === $value ) {
						delete_option( 'wb_gam_weekly_email_subject' );
					} else {
						update_option( 'wb_gam_weekly_email_subject', $value );
					}
				},
			),
			'wb_gam_nudge_email'             => array(
				'section'     => 'engagement',
				'label'       => __( 'Also send the leaderboard nudge by email', 'wb-gamification' ),
				'description' => __( 'Once a week, to a member close to overtaking someone.', 'wb-gamification' ),
				'type'        => 'boolean',
				'default'     => false,
			),
		);

		$streams = array(
			'wb_gam_bp_stream_badge_earned'        => __( 'Post earned badges to the BuddyPress activity feed', 'wb-gamification' ),
			'wb_gam_bp_stream_challenge_completed' => __( 'Post completed challenges to the BuddyPress activity feed', 'wb-gamification' ),
			'wb_gam_bp_stream_kudos_given'         => __( 'Post kudos to the BuddyPress activity feed', 'wb-gamification' ),
			'wb_gam_bp_stream_level_changed'       => __( 'Post level changes to the BuddyPress activity feed', 'wb-gamification' ),
			'wb_gam_bp_profile_rank'               => __( 'Show level, points and progress in the BuddyPress profile header', 'wb-gamification' ),
		);
		foreach ( $streams as $id => $label ) {
			$rows[ $id ] = array(
				'section' => 'engagement',
				'label'   => $label,
				'type'    => 'boolean',
				'default' => true,
				'locked'  => function_exists( 'buddypress' ) ? '' : __( 'Needs BuddyPress.', 'wb-gamification' ),
			);
		}

		$rows += array(
			'wb_gam_profile_public_enabled' => array(
				'section'     => 'engagement',
				'label'       => __( 'Show members\' points, badges and rank to other people', 'wb-gamification' ),
				'description' => __( 'Each member can still hide their own.', 'wb-gamification' ),
				'type'        => 'boolean',
				'default'     => true,
				'locked'      => Privacy::host_decides() ? __( 'Your community plugin\'s profile privacy decides this.', 'wb-gamification' ) : '',
			),
			'wb_gam_profile_slug_base'      => array(
				'section'     => 'engagement',
				'label'       => __( 'Public profile address', 'wb-gamification' ),
				'description' => __( 'The word before the member name, for example u in /u/maya. Old profile links stop working.', 'wb-gamification' ),
				'type'        => 'slug',
				'default'     => 'u',
				'set'         => static function ( $value ): void {
					if ( update_option( 'wb_gam_profile_slug_base', $value ) ) {
						// WordPress rebuilds its address rules on the next request, when the new one is registered.
						delete_option( 'rewrite_rules' );
					}
				},
			),
		);

		$emails = array(
			'level_up'            => __( 'Email a member who reaches a new level', 'wb-gamification' ),
			'badge_earned'        => __( 'Email a member who earns a badge', 'wb-gamification' ),
			'challenge_completed' => __( 'Email a member who completes a challenge', 'wb-gamification' ),
			'redemption'          => __( 'Email a member who redeems a reward', 'wb-gamification' ),
			'reward_ready'        => __( 'Email a member whose reward is ready', 'wb-gamification' ),
			'credential_expired'  => __( 'Email a member whose credential has expired', 'wb-gamification' ),
			'redemption_admin'    => __( 'Email the site admin about a reward to hand over', 'wb-gamification' ),
		);
		foreach ( $emails as $slug => $label ) {
			$rows[ 'wb_gam_email_' . $slug ] = array(
				'section' => 'emails',
				'label'   => $label,
				'type'    => 'boolean',
				'default' => \WBGam\Engine\TransactionalEmailEngine::starts_on( $slug ),
				'set'     => static function ( $value ) use ( $slug ): void {
					update_option( 'wb_gam_email_' . $slug, $value ? '1' : '0' );
				},
			);
		}

		$rows += array(
			'wb_gam_accent_color'                     => array(
				'section'     => 'appearance',
				'label'       => __( 'Accent colour', 'wb-gamification' ),
				'description' => __( 'For example #0f766e. Empty follows the theme.', 'wb-gamification' ),
				'type'        => 'color',
				'default'     => '',
				'get'         => array( Appearance::class, 'get_accent' ),
				'set'         => array( Appearance::class, 'set_accent' ),
			),
			'wb_gam_leaderboard_authority'            => array(
				'section'     => 'appearance',
				'label'       => __( 'Whose leaderboard members see', 'wb-gamification' ),
				'description' => __( 'Only matters when Jetonomy is active.', 'wb-gamification' ),
				'type'        => 'choice',
				'default'     => 'gamification',
				'choices'     => array(
					'gamification' => __( 'Gamification', 'wb-gamification' ),
					'jetonomy'     => 'Jetonomy',
				),
			),
			SSEController::TRANSPORT_OPTION           => array(
				'section' => 'realtime',
				'label'   => __( 'How fast rewards appear', 'wb-gamification' ),
				'type'    => 'choice',
				'default' => SSEController::TRANSPORT_HEARTBEAT,
				'choices' => array(
					SSEController::TRANSPORT_HEARTBEAT => __( 'Normal (recommended)', 'wb-gamification' ),
					SSEController::TRANSPORT_SSE       => __( 'Instant (SSE)', 'wb-gamification' ),
					SSEController::TRANSPORT_AUTO      => __( 'Instant when the server allows it', 'wb-gamification' ),
				),
			),
			NotificationBridge::TOAST_POSITION_OPTION => array(
				'section' => 'realtime',
				'label'   => __( 'Where reward messages appear', 'wb-gamification' ),
				'type'    => 'choice',
				'default' => NotificationBridge::TOAST_POSITION_DEFAULT,
				'choices' => array_combine( NotificationBridge::TOAST_POSITIONS, NotificationBridge::TOAST_POSITIONS ),
				'get'     => array( NotificationBridge::class, 'get_toast_position' ),
			),
		);

		foreach ( ModuleToggles::modules() as $slug => $module ) {
			$rows[ 'wb_gam_modules.' . $slug ] = array(
				'section' => 'modules',
				'label'   => $module['label'],
				'type'    => 'boolean',
				'default' => true,
				'get'     => static fn(): bool => ModuleToggles::stored_enabled( $slug ),
				'set'     => static function ( $value ) use ( $slug ): void {
					// Only a real change: switching a module on starts things (the first league week).
					if ( (bool) $value !== ModuleToggles::stored_enabled( $slug ) ) {
						ModuleToggles::set( $slug, (bool) $value );
					}
				},
			);
		}
		foreach ( SettingsPage::feature_labels() as $flag => $label ) {
			$rows[ 'wb_gam_features.' . $flag ] = array(
				'section' => 'modules',
				'label'   => $label,
				'type'    => 'boolean',
				'default' => true,
				'get'     => static fn(): bool => ! empty( FeatureFlags::get_all()[ $flag ] ),
				'set'     => static function ( $value ) use ( $flag ): void {
					self::set_feature( $flag, (bool) $value );
				},
			);
		}

		$league = static fn( string $key ): callable => static fn() => CohortSettingsController::current_state()[ $key ];
		foreach ( range( 1, 5 ) as $tier ) {
			$rows[ self::COHORT . '.tier_' . $tier ] = array(
				'section' => 'leagues',
				/* translators: %d: league number, 1 is the lowest. */
				'label'   => sprintf( __( 'Name of league %d', 'wb-gamification' ), $tier ),
				'type'    => 'text',
				'default' => CohortEngine::default_tier_name( $tier - 1 ),
				'filled'  => true,
				'get'     => $league( 'tier_' . $tier ),
			);
		}
		$rows += array(
			self::COHORT . '.promote_pct'  => array(
				'section' => 'leagues',
				'label'   => __( 'Members moving up each round (percent)', 'wb-gamification' ),
				'type'    => 'integer',
				'default' => 20,
				'min'     => 1,
				'max'     => 50,
				'get'     => $league( 'promote_pct' ),
			),
			self::COHORT . '.demote_pct'   => array(
				'section' => 'leagues',
				'label'   => __( 'Members moving down each round (percent)', 'wb-gamification' ),
				'type'    => 'integer',
				'default' => 20,
				'min'     => 1,
				'max'     => 50,
				'get'     => $league( 'demote_pct' ),
			),
			self::COHORT . '.duration'     => array(
				'section' => 'leagues',
				'label'   => __( 'Length of a league round', 'wb-gamification' ),
				'type'    => 'choice',
				'default' => 'weekly',
				'choices' => array(
					'weekly'  => __( 'Weekly', 'wb-gamification' ),
					'monthly' => __( 'Monthly', 'wb-gamification' ),
				),
				'get'     => $league( 'duration' ),
			),
			'wb_gam_rank_automation_rules' => array(
				'section'     => 'rules',
				'label'       => __( 'What happens when a member reaches a level', 'wb-gamification' ),
				'description' => __( 'The whole list, each { trigger_level_id, action_type } plus role (change_wp_role), group_id (add_bp_group), or sender_id, subject and content (send_bp_message). Rules left out are removed.', 'wb-gamification' ),
				'type'        => 'rules',
				'default'     => array(),
				'get'         => array( self::class, 'rules' ),
				'set'         => static function ( $value ): void {
					update_option( 'wb_gam_rank_automation_rules', wp_json_encode( array_map( array( SettingsPage::class, 'normalize_automation_rule' ), wp_slash( $value ) ) ) );
				},
				'confirm'     => static fn( $old, $new ): bool => (bool) array_filter( $new, static fn( $rule ): bool => 'change_wp_role' === $rule['action_type'] && ! in_array( $rule, $old, false ) ), // phpcs:ignore WordPress.PHP.StrictInArray.FoundNonStrictFalse -- compares arrays by value, whatever their key order.
			),
			'wb_gam_excluded_roles'        => array(
				'section'     => 'access',
				'label'       => __( 'Roles that do not earn', 'wb-gamification' ),
				'description' => __( 'The whole list: a role left out earns again.', 'wb-gamification' ),
				'type'        => 'list',
				'default'     => array(),
				'choices'     => wp_roles()->get_names(),
				'set'         => static function ( $value ): void {
					update_option( 'wb_gam_excluded_roles', $value );
					LeaderboardEngine::invalidate_cache();
				},
			),
			'wb_gam_excluded_users'        => array(
				'section'     => 'access',
				'label'       => __( 'People who do not earn', 'wb-gamification' ),
				'description' => __( 'The whole list of user ids: a person left out earns again.', 'wb-gamification' ),
				'type'        => 'users',
				'default'     => array(),
				'set'         => static function ( $value ): void {
					update_option( 'wb_gam_excluded_users', $value );
					LeaderboardEngine::invalidate_cache();
				},
			),
		);

		return $rows;
	}

	/**
	 * The setting groups.
	 *
	 * @return array<int, array{id:string, label:string, count:int}>
	 */
	public static function sections(): array {
		$counts = array_count_values( array_column( self::rows(), 'section' ) );
		$out    = array();
		foreach ( self::section_labels() as $id => $label ) {
			$out[] = array(
				'id'    => $id,
				'label' => $label,
				'count' => $counts[ $id ] ?? 0,
			);
		}
		return $out;
	}

	/**
	 * Settings that match, one page at a time.
	 *
	 * @param string $search   Words that must all appear in the label, description, id, group or choices.
	 * @param string $section  Only this group.
	 * @param int    $page     Page number.
	 * @param int    $per_page Settings per page.
	 * @return array{settings:array<int, array<string,mixed>>, total:int, pages:int, has_more:bool}
	 */
	public static function find( string $search = '', string $section = '', int $page = 1, int $per_page = 100 ): array {
		$words  = preg_split( '/\s+/', strtolower( trim( $search ) ), -1, PREG_SPLIT_NO_EMPTY );
		$labels = self::section_labels();
		$found  = array();
		foreach ( self::rows() as $id => $row ) {
			if ( '' !== $section && $section !== $row['section'] ) {
				continue;
			}
			$hay = strtolower( implode( ' ', array( $id, $row['label'], $row['description'] ?? '', $row['section'], $labels[ $row['section'] ], implode( ' ', $row['choices'] ?? array() ) ) ) );
			foreach ( (array) $words as $word ) {
				if ( ! str_contains( $hay, $word ) ) {
					continue 2;
				}
			}
			$found[ $id ] = $row;
		}

		$items = array();
		foreach ( array_slice( $found, ( $page - 1 ) * $per_page, $per_page, true ) as $id => $row ) {
			$items[] = self::present( (string) $id, $row );
		}
		return array(
			'settings' => $items,
			'total'    => count( $found ),
			'pages'    => (int) ceil( count( $found ) / $per_page ),
			'has_more' => $page * $per_page < count( $found ),
		);
	}

	/**
	 * Change settings: all of them, or none when any value is wrong.
	 *
	 * @param array<string, mixed> $values  Setting id => new value.
	 * @param bool                 $dry_run Check and report without writing.
	 * @param bool                 $confirm The owner agreed to the changes that need it.
	 * @return array{dry_run:bool, changed:int, settings:array<int, array<string,mixed>>}|WP_Error
	 */
	public static function update( array $values, bool $dry_run = false, bool $confirm = false ): array|WP_Error {
		$known  = self::rows();
		$errors = array();
		$out    = array();
		$writes = array();

		if ( ! $values ) {
			return self::refuse( array( 'settings' => __( 'Name at least one setting to change.', 'wb-gamification' ) ) );
		}
		foreach ( $values as $id => $value ) {
			$id = (string) $id;
			if ( ! isset( $known[ $id ] ) ) {
				/* translators: %s: setting id. */
				$errors[ $id ] = sprintf( __( 'There is no setting called %s. Use get-settings to find its id.', 'wb-gamification' ), $id );
				continue;
			}
			$row   = $known[ $id ];
			$clean = self::check( $row, $value );
			if ( is_wp_error( $clean ) ) {
				$errors[ $id ] = $clean->get_error_message();
				continue;
			}
			$old     = self::value( $id, $row );
			$changed = $old !== $clean;
			if ( $changed && ! empty( $row['locked'] ) ) {
				/* translators: %s: setting name. */
				$errors[ $id ] = sprintf( __( '"%s" cannot be changed here.', 'wb-gamification' ), $row['label'] ) . ' ' . $row['locked'];
				continue;
			}
			$out[ $id ] = array(
				'id'      => $id,
				'label'   => $row['label'],
				'old'     => $old,
				'new'     => $clean,
				'changed' => $changed,
				'confirm' => $changed && isset( $row['confirm'] ) && $row['confirm']( $old, $clean ),
			);
			if ( $changed ) {
				$writes[ $id ] = $clean;
			}
		}
		if ( $errors ) {
			return self::refuse( $errors );
		}
		$ask = array_column( array_filter( $out, static fn( array $row ): bool => $row['confirm'] ), 'label', 'id' );
		if ( $ask && ! $dry_run && ! $confirm ) {
			return self::refuse(
				array_map( static fn(): string => __( 'Needs confirm: true.', 'wb-gamification' ), $ask ),
				/* translators: %s: comma-separated setting names. */
				sprintf( __( 'Ask the site owner first, then send confirm: true. These delete history, take points away or change people\'s roles: %s.', 'wb-gamification' ), implode( ', ', $ask ) )
			);
		}
		if ( ! $dry_run && $writes ) {
			$saved = self::save( $writes );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			foreach ( array_keys( $writes ) as $id ) {
				$out[ $id ]['new'] = self::value( $id, $known[ $id ] );
			}
		}
		return array(
			'dry_run'  => $dry_run,
			'changed'  => count( $writes ),
			'settings' => array_values( $out ),
		);
	}

	/**
	 * Save a settings form: only the named rows, with the browser's rules. An unticked box is not
	 * in the form at all, so a switch is off when absent; anything else absent is left alone. A
	 * number past its limits is moved to the limit, a value the row refuses keeps the stored one.
	 *
	 * @param string               $section The section the form shows.
	 * @param array<string, mixed> $form The submitted form, unslashed. An option.key id is read from $form[option][] as a ticked key.
	 * @return string[] Ids of the fields that were refused.
	 */
	public static function save_form( string $section, array $form ): array {
		$rows    = array_filter( self::rows(), static fn( array $row ): bool => $section === $row['section'] );
		$writes  = array();
		$refused = array();
		foreach ( $rows as $id => $row ) {
			if ( ! empty( $row['locked'] ) ) {
				continue; // Not on the form, so its absence is not an answer.
			}
			if ( 'boolean' === $row['type'] ) {
				list( $option, $key ) = array_pad( explode( '.', $id, 2 ), 2, null );
				$writes[ $id ]        = null === $key ? isset( $form[ $option ] ) : in_array( $key, (array) ( $form[ $option ] ?? array() ), true );
				continue;
			}
			if ( ! isset( $form[ $id ] ) || ! is_scalar( $form[ $id ] ) ) {
				continue;
			}
			if ( 'integer' === $row['type'] ) {
				$writes[ $id ] = max( $row['min'], min( $row['max'], absint( $form[ $id ] ) ) );
				continue;
			}
			$clean = self::check( $row, 'slug' === $row['type'] ? sanitize_title( (string) $form[ $id ] ) : (string) $form[ $id ], true );
			if ( is_wp_error( $clean ) ) {
				$refused[] = $id;
			} else {
				$writes[ $id ] = $clean;
			}
		}
		self::save( $writes );
		return $refused;
	}

	/**
	 * Store clean values.
	 *
	 * @param array<string, mixed> $writes Setting id => clean value.
	 * @return true|WP_Error
	 */
	private static function save( array $writes ): bool|WP_Error {
		$rows   = self::rows();
		$league = array();
		foreach ( $writes as $id => $value ) {
			if ( str_starts_with( $id, self::COHORT . '.' ) ) {
				$league[ substr( $id, strlen( self::COHORT ) + 1 ) ] = $value;
				unset( $writes[ $id ] );
			}
		}
		// First, because a site's own filter may refuse it, and then nothing must have changed.
		if ( $league ) {
			$request = new \WP_REST_Request( 'POST', '/wb-gamification/v1/cohort-settings' );
			$request->set_body_params( array_diff_key( $league + CohortSettingsController::current_state(), array( 'enabled' => true ) ) );
			$response = rest_do_request( $request );
			if ( $response->is_error() ) {
				return $response->as_error();
			}
		}
		foreach ( $writes as $id => $value ) {
			if ( isset( $rows[ $id ]['set'] ) ) {
				$rows[ $id ]['set']( $value );
			} else {
				update_option( $id, is_bool( $value ) ? (int) $value : $value );
			}
		}
		return true;
	}

	/**
	 * Turn one background feature on or off.
	 *
	 * @param string $flag Feature flag.
	 * @param bool   $on   On or off.
	 * @return void
	 */
	private static function set_feature( string $flag, bool $on ): void {
		$flags          = FeatureFlags::get_all();
		$flags[ $flag ] = $on;
		FeatureFlags::update( $flags );
	}

	/**
	 * A setting's current value, in the type it answers with.
	 *
	 * @param string               $id  Setting id.
	 * @param array<string, mixed> $row Its row.
	 * @return bool|int|string|array<int, mixed>
	 */
	private static function value( string $id, array $row ) {
		$value = isset( $row['get'] ) ? $row['get']() : get_option( $id, $row['default'] );
		return match ( $row['type'] ) {
			'boolean' => (bool) $value,
			'integer' => (int) $value,
			'list'    => array_values( array_map( 'strval', (array) $value ) ),
			'users'   => array_values( array_map( 'intval', (array) $value ) ),
			'rules'   => (array) $value,
			default   => (string) $value,
		};
	}

	/**
	 * Check one value and clean it.
	 *
	 * @param array<string, mixed> $row    Row.
	 * @param mixed                $value  Value asked for.
	 * @param bool                 $lenient From the screen's form: bad ladder lines are skipped, as it always did.
	 * @return mixed|WP_Error
	 */
	private static function check( array $row, $value, bool $lenient = false ) {
		$bad  = static fn( string $message ): WP_Error => new WP_Error( 'wb_gam_bad_setting', $message, array( 'status' => 400 ) );
		$name = (string) $row['label'];

		switch ( $row['type'] ) {
			case 'boolean':
				/* translators: %s: setting name. */
				return rest_is_boolean( $value ) ? rest_sanitize_boolean( $value ) : $bad( sprintf( __( '"%s" is a switch: use true or false.', 'wb-gamification' ), $name ) );

			case 'integer':
				return rest_is_integer( $value ) && (int) $value >= $row['min'] && (int) $value <= $row['max']
					? (int) $value
					/* translators: 1: setting name, 2: lowest number, 3: highest number. */
					: $bad( sprintf( __( '"%1$s" must be a whole number from %2$d to %3$d.', 'wb-gamification' ), $name, $row['min'], $row['max'] ) );

			case 'choice':
				return is_scalar( $value ) && isset( $row['choices'][ (string) $value ] )
					? (string) $value
					/* translators: 1: setting name, 2: comma-separated values. */
					: $bad( sprintf( __( '"%1$s" must be one of: %2$s.', 'wb-gamification' ), $name, implode( ', ', array_keys( $row['choices'] ) ) ) );

			case 'list':
				return is_array( $value ) && ! array_filter( $value, static fn( $item ): bool => ! is_string( $item ) || ! isset( $row['choices'][ $item ] ) )
					? array_values( array_unique( $value ) )
					/* translators: 1: setting name, 2: comma-separated values. */
					: $bad( sprintf( __( '"%1$s" takes a list of: %2$s.', 'wb-gamification' ), $name, implode( ', ', array_keys( $row['choices'] ) ) ) );

			case 'users':
				$ids = is_array( $value ) ? array_values( array_unique( array_map( 'intval', array_filter( $value, 'rest_is_integer' ) ) ) ) : array();
				if ( ! is_array( $value ) || count( $ids ) !== count( array_unique( $value, SORT_REGULAR ) ) ) {
					/* translators: %s: setting name. */
					return $bad( sprintf( __( '"%s" takes a list of user ids of this site.', 'wb-gamification' ), $name ) );
				}
				$gone = array_filter( $ids, static fn( int $id ): bool => ! get_userdata( $id ) );
				if ( $gone ) {
					/* translators: 1: setting name, 2: comma-separated user ids. */
					return $bad( sprintf( __( '"%1$s" names users this site does not have: %2$s. Leave them out and save again.', 'wb-gamification' ), $name, implode( ', ', $gone ) ) );
				}
				return $ids;

			case 'rules':
				return self::check_rules( $value );
		}

		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			/* translators: %s: setting name. */
			return $bad( sprintf( __( '"%s" must be text.', 'wb-gamification' ), $name ) );
		}
		$value = trim( (string) $value );
		$clean = match ( $row['type'] ) {
			'color' => strtolower( (string) sanitize_hex_color( $value ) ),
			'slug'  => sanitize_title( $value ) === $value ? $value : '',
			'tiers' => sanitize_textarea_field( $value ),
			default => sanitize_text_field( $value ),
		};
		if ( 'tiers' === $row['type'] ) {
			$tiers = self::parse_tiers( $clean );
			$lines = count( (array) preg_split( '/\R+/', $clean, -1, PREG_SPLIT_NO_EMPTY ) );
			if ( ! $lenient && count( $tiers ) !== $lines ) {
				/* translators: %s: setting name. */
				return $bad( sprintf( __( '"%s" takes one day:points per line, each day once, for example 7:50.', 'wb-gamification' ), $name ) );
			}
			return implode( "\n", array_map( static fn( int $day, int $points ): string => $day . ':' . $points, array_keys( $tiers ), $tiers ) );
		}
		if ( '' === $clean && ( '' !== $value || 'slug' === $row['type'] || ! empty( $row['filled'] ) ) ) {
			/* translators: 1: value, 2: setting name. */
			return $bad( sprintf( __( '"%1$s" is not a valid value for "%2$s".', 'wb-gamification' ), wp_html_excerpt( $value, 60, '...' ), $name ) );
		}
		return $clean;
	}

	/**
	 * Check the whole rank rule list with the screen's own rule.
	 *
	 * @param mixed $value Rules as the setting takes them.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private static function check_rules( $value ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a handful of rows, on an owner's save.
		$levels = array_map( 'intval', $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}wb_gam_levels" ) );
		$clean  = array();
		foreach ( is_array( $value ) && array_is_list( $value ) ? $value : array( null ) as $rule ) {
			$rule   = is_object( $rule ) ? (array) $rule : $rule;
			$normal = is_array( $rule ) && ! array_filter( $rule, static fn( $part ): bool => ! is_scalar( $part ) ) ? SettingsPage::normalize_automation_rule( wp_slash( $rule ) ) : null;
			if ( null === $normal || ! in_array( $normal['trigger_level_id'], $levels, true ) ) {
				return new WP_Error(
					'wb_gam_bad_setting',
					sprintf(
						/* translators: %s: comma-separated roles. */
						__( 'Each rank rule needs trigger_level_id (see read-levels), action_type and its target. Roles a rule may give: %s.', 'wb-gamification' ),
						implode( ', ', array_keys( RankAutomation::automation_roles() ) )
					),
					array( 'status' => 400 )
				);
			}
			array_push( $clean, ...self::flat_rule( $normal ) );
		}
		return $clean;
	}

	/**
	 * The stored rank rules, one entry per action.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function rules(): array {
		$stored = json_decode( (string) get_option( 'wb_gam_rank_automation_rules', '' ), true );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $rule ) {
			array_push( $out, ...self::flat_rule( (array) $rule ) );
		}
		return $out;
	}

	/**
	 * One stored rule as the setting shows it.
	 *
	 * @param array<string, mixed> $rule Stored rule.
	 * @return array<int, array<string, mixed>>
	 */
	private static function flat_rule( array $rule ): array {
		$out = array();
		foreach ( (array) ( $rule['actions'] ?? array() ) as $action ) {
			$action = (array) $action;
			$out[]  = array(
				'trigger_level_id' => (int) ( $rule['trigger_level_id'] ?? 0 ),
				'action_type'      => (string) ( $action['type'] ?? '' ),
			) + array_diff_key( $action, array( 'type' => true ) );
		}
		return $out;
	}

	/**
	 * "day:points" lines as day => points, in day order; anything else is skipped.
	 *
	 * @param string $raw Lines.
	 * @return array<int, int>
	 */
	public static function parse_tiers( string $raw ): array {
		$tiers = array();
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$parts = array_map( 'trim', explode( ':', trim( (string) $line ), 2 ) );
			if ( 2 !== count( $parts ) ) {
				continue;
			}
			$day    = absint( $parts[0] );
			$points = absint( $parts[1] );
			if ( $day > 0 && $points > 0 ) {
				$tiers[ $day ] = $points;
			}
		}
		ksort( $tiers );
		return $tiers;
	}

	/**
	 * One setting as an answer.
	 *
	 * @param string               $id  Setting id.
	 * @param array<string, mixed> $row Its row.
	 * @return array<string, mixed>
	 */
	private static function present( string $id, array $row ): array {
		$out = array(
			'id'          => $id,
			'label'       => $row['label'],
			'description' => trim( ( $row['description'] ?? '' ) . ' ' . ( $row['locked'] ?? '' ) ),
			'section'     => $row['section'],
			'where'       => admin_url( 'leagues' === $row['section'] ? 'admin.php?page=wb-gam-cohort' : 'admin.php?page=wb-gamification#' . $row['section'] ),
			'type'        => $row['type'],
			'value'       => self::value( $id, $row ),
			'default'     => $row['default'],
			'editable'    => empty( $row['locked'] ),
		);
		foreach ( $row['choices'] ?? array() as $value => $label ) {
			$out['choices'][] = array(
				'value' => (string) $value,
				'label' => (string) $label,
			);
		}
		foreach ( array( 'min', 'max' ) as $limit ) {
			if ( isset( $row[ $limit ] ) ) {
				$out[ $limit ] = $row[ $limit ];
			}
		}
		return $out;
	}

	/**
	 * The 400 for one or more wrong values.
	 *
	 * @param array<string, string> $errors  Setting id => what is wrong.
	 * @param string                $message One message for all of them.
	 * @return WP_Error
	 */
	private static function refuse( array $errors, string $message = '' ): WP_Error {
		return new WP_Error(
			'wb_gam_bad_settings',
			( '' !== $message ? $message : implode( ' ', $errors ) ) . ' ' . __( 'Nothing was changed.', 'wb-gamification' ),
			array(
				'status' => 400,
				'errors' => $errors,
			)
		);
	}
}
