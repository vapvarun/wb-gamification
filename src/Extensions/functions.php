<?php
/**
 * WB Gamification - Public Extension API
 *
 * These functions are the developer-facing API for registering custom
 * gamification triggers, badge conditions, and challenge types.
 *
 * Usage:
 *   wb_gam_register_action( [ 'id' => '...', 'hook' => '...', ... ] );
 *
 * @package WB_Gamification
 */

use WBGam\Engine\Registry;
use WBGam\Engine\Engine;
use WBGam\Engine\Event;
use WBGam\Engine\PointsEngine;
use WBGam\Engine\LevelEngine;
use WBGam\Engine\ChallengeEngine;

// The canonical guard, and nothing clever.
//
// It used to read `defined( 'ABSPATH' ) || 'cli' === PHP_SAPI || defined( 'WP_CLI' ) || exit;`,
// because Composer's `files` autoload EXECUTED this file under PHPStan and PHPUnit -- where ABSPATH
// is not defined -- so a bare guard terminated the run and turned those gates into no-ops. The
// escape hatch was a real fix for a real problem.
//
// But it is not a form the WP.org Plugin Check recognises (it accepts exactly two shapes), so the
// plugin failed the submission bar with "PHP file should prevent direct access" on a file that was,
// in fact, guarded.
//
// The cause was the `files` entry, not the guard: wb-gamification.php already require_once's this
// file at boot, so that entry was redundant at runtime and existed only to make CLI tooling execute
// it. It has been removed. Nothing autoloads this file now, the hatch is unnecessary, and the guard
// is the one every other file uses.
defined( 'ABSPATH' ) || exit;
// Silencing convention-driven false positives so Plugin Check signal stays clean:
// - PrefixAllGlobals.NonPrefixedHooknameFound - plugin uses `wb_gam_*` as its
// established hook prefix (documented in CLAUDE.md, declared in .phpcs.xml).
// Plugin Check auto-detects `wb_gamification` from the text-domain header
// and doesn't share the .phpcs.xml prefix list; hooks like
// `wb_gam_points_redeemed` are part of the public 1.0 API and can't rename.
// - PrefixAllGlobals.NonPrefixedFunctionFound - same convention. Helper
// functions exported under `wb_gam_*` are documented in `src/Extensions/`.
// - PluginCheck.Security.DirectDB.UnescapedDBParameter +
// WordPress.DB.PreparedSQL.InterpolatedNotPrepared - this file does custom-
// table work. Table names are interpolated from `{$wpdb->prefix}` plus
// literal constants (no user input); user-supplied values pass through
// `$wpdb->prepare()`. MySQL doesn't allow placeholder table names, so the
// interpolation is unavoidable.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound

/**
 * Register a custom action that awards points.
 *
 * @param array $args {
 *   Action definition array.
 *
 *   @type string   $id             Unique action identifier.
 *   @type string   $label          Human-readable label.
 *   @type string   $description    Optional description.
 *   @type string   $hook           WordPress hook name to listen on.
 *   @type callable $user_callback  Callback that returns the user ID from hook args.
 *   @type int      $default_points Default points awarded.
 *   @type string   $category       Optional category slug.
 *   @type string   $icon           Optional dashicon class.
 *   @type bool     $repeatable     Whether the action can be awarded multiple times.
 *   @type int      $cooldown       Seconds between repeated awards. 0 = no cooldown.
 *   @type int      $daily_cap      Max awards per day. 0 = unlimited.
 *   @type int      $weekly_cap     Max awards per week. 0 = unlimited.
 * }
 *
 * @since 1.0.0
 */
function wb_gam_register_action( array $args ): void {
	Registry::register_action( $args );
}

/**
 * Register a custom badge trigger.
 *
 * @param array $args {
 *   Badge trigger definition array.
 *
 *   @type string   $id          Unique trigger identifier.
 *   @type string   $label       Human-readable label.
 *   @type string   $description Optional description.
 *   @type string   $hook        WordPress hook name to listen on.
 *   @type callable $condition   Callback returning true when the badge should be awarded.
 * }
 *
 * @since 1.0.0
 */
function wb_gam_register_badge_trigger( array $args ): void {
	Registry::register_badge_trigger( $args );
}

/**
 * Register a custom challenge type.
 *
 * @param array $args {
 *   Challenge type definition array.
 *
 *   @type string $id          Unique challenge type identifier.
 *   @type string $label       Human-readable label.
 *   @type string $description Optional description.
 *   @type string $action_id   Action ID that this challenge tracks.
 *   @type bool   $countable   Whether progress is tracked by count.
 * }
 *
 * @since 1.0.0
 */
function wb_gam_register_challenge_type( array $args ): void {
	Registry::register_challenge_type( $args );
}

/**
 * Whether the current viewer may see a member's level, points and rank (the member's
 * "Show my level and points" choice, the site's profile privacy). Hosts that show standing
 * (BuddyNext's Achievements tab) ask this instead of reading preferences themselves.
 *
 * @since 1.7.1
 *
 * @param int $user_id Member whose standing would be shown.
 * @return bool
 */
function wb_gam_can_view_standing( int $user_id ): bool {
	return \WBGam\Engine\Privacy::can_view_standing( $user_id );
}

/**
 * Is the community open to members?
 *
 * False while the owner has not launched it yet (new installs start that way): members earn nothing
 * and see nothing, administrators test. Other plugins that show gamification data should check this
 * instead of re-implementing the rule.
 *
 * @since 1.7.2
 *
 * @return bool
 */
function wb_gam_is_live(): bool {
	return \WBGam\Engine\Launch::is_live();
}

/**
 * Get total points for a user.
 *
 * @since 1.0.0
 *
 * @param int $user_id WordPress user ID.
 * @return int Total accumulated points.
 */
function wb_gam_get_user_points( int $user_id ): int {
	return PointsEngine::get_total( $user_id );
}

/**
 * Get how many times a user has performed a specific action.
 *
 * @since 1.0.0
 *
 * @param int    $user_id   WordPress user ID.
 * @param string $action_id Action identifier to query.
 * @return int Number of times the action has been awarded to the user.
 */
function wb_gam_get_user_action_count( int $user_id, string $action_id ): int {
	return PointsEngine::get_action_count( $user_id, $action_id );
}

/**
 * Get current level for a user.
 *
 * @since 1.0.0
 *
 * @param int $user_id WordPress user ID.
 * @return array{id: int, name: string, min_points: int}|null Level data or null if no level matched.
 */
function wb_gam_get_user_level( int $user_id ): ?array {
	return LevelEngine::get_level_for_user( $user_id );
}

/**
 * Award points to a user manually.
 *
 * Bypasses cooldown/cap checks. Routes through Engine::process() so the event
 * is persisted to wb_gam_events and all hooks/webhooks fire normally.
 *
 * @since 1.0.0
 *
 * @param int    $user_id   WordPress user ID to award points to.
 * @param int    $points    Number of points to award. Must be greater than zero.
 * @param string $action_id Action identifier to log against. Defaults to 'manual'.
 * @param int    $object_id Optional related object ID (e.g. post ID). Defaults to 0.
 * @return bool True on success, false if validation fails.
 */
function wb_gam_award_points( int $user_id, int $points, string $action_id = 'manual', int $object_id = 0 ): bool {
	if ( $points <= 0 || $user_id <= 0 ) {
		return false;
	}

	return Engine::process(
		new Event(
			array(
				'action_id' => $action_id,
				'user_id'   => $user_id,
				'object_id' => $object_id,
				'metadata'  => array(
					'points' => $points,
					'manual' => true,
				),
			)
		)
	);
}

/**
 * Whether a user can afford a points cost.
 *
 * A cheap pre-check before {@see wb_gam_spend_points()} so callers can show a
 * "not enough points" state without attempting (and rolling back) a debit.
 *
 * @since 1.6.1
 *
 * @param int         $user_id WordPress user ID.
 * @param int         $amount  Points cost (positive integer).
 * @param string|null $type    Optional point-type slug. Null = primary type.
 * @return bool True when the user's balance covers the cost.
 */
function wb_gam_can_afford( int $user_id, int $amount, ?string $type = null ): bool {
	if ( $user_id <= 0 || $amount <= 0 ) {
		return false;
	}

	return PointsEngine::get_total( $user_id, $type ) >= $amount;
}

/**
 * Spend (debit) points from a user's balance for an external redemption - e.g.
 * redeeming a BuddyNext membership tier or a marketplace purchase.
 *
 * A stable public seam over the audited, atomic {@see PointsEngine::debit()} so
 * consumers (BuddyNext, etc.) depend on this signature rather than the engine
 * internals. Every spend writes a matching wb_gam_events + wb_gam_points row
 * inside one locked transaction (SELECT … FOR UPDATE), so concurrent spends can
 * never overdraw the balance. Mirrors the debit composition that
 * RedemptionEngine::redeem() uses for store items.
 *
 * On success, fires `wb_gam_points_spent` so other features can react.
 *
 * @since 1.6.1
 *
 * @param int                 $user_id WordPress user ID.
 * @param int                 $amount  Points to spend (positive integer).
 * @param string              $context Short action label for the audit log
 *                                     (e.g. 'bn_membership'). Defaults to 'redemption'.
 * @param array<string,mixed> $meta    Optional metadata stored on the event
 *                                     (e.g. ['item_id' => 12, 'item_label' => 'Gold']).
 * @param string|null         $type    Optional point-type slug. Null = primary type.
 * @return array{success: bool, reason?: string, event_id?: string, new_balance?: int}
 *               On failure, `reason` is one of: 'invalid_args' | 'insufficient_balance'
 *               | 'event_persist_failed' | 'ledger_write_failed'.
 */
function wb_gam_spend_points( int $user_id, int $amount, string $context = 'redemption', array $meta = array(), ?string $type = null ): array {
	if ( $user_id <= 0 || $amount <= 0 ) {
		return array(
			'success' => false,
			'reason'  => 'invalid_args',
		);
	}

	$context       = '' !== $context ? sanitize_key( $context ) : 'redemption';
	$resolved_type = PointsEngine::resolve_type( $type );

	// Build the canonical spend event so debit() audit-logs it (every
	// wb_gam_points row gets a matching wb_gam_events row), mirroring
	// RedemptionEngine::redeem().
	$event = new Event(
		array(
			'action_id' => $context,
			'user_id'   => $user_id,
			'metadata'  => array_merge(
				$meta,
				array(
					'points_cost' => -abs( $amount ),
					'point_type'  => $resolved_type,
				)
			),
		)
	);

	$result = PointsEngine::debit( $user_id, $amount, $context, $event, $resolved_type, true );

	if ( ! empty( $result['success'] ) ) {
		/**
		 * Fires after points are successfully spent via wb_gam_spend_points().
		 *
		 * @since 1.6.1
		 *
		 * @param int                 $user_id WordPress user ID.
		 * @param int                 $amount  Points spent (positive integer).
		 * @param string              $context Action label passed by the caller.
		 * @param array<string,mixed> $result  Debit result (event_id, new_balance).
		 */
		do_action( 'wb_gam_points_spent', $user_id, $amount, $context, $result );
	}

	return $result;
}

/**
 * Check if a user has earned a specific badge.
 *
 * @since 1.0.0
 *
 * @param int    $user_id  WordPress user ID.
 * @param string $badge_id Badge identifier.
 * @return bool True if the user currently holds the badge.
 */
function wb_gam_has_badge( int $user_id, string $badge_id ): bool {
	return \WBGam\Engine\BadgeEngine::has_badge( $user_id, $badge_id );
}

/**
 * Get all badges earned by a user, in display (ladder) order.
 *
 * @since 1.0.0
 * @since 1.6.5 Returns display order (category, then threshold), matching the admin
 *              badge list; it was most-recent first. Sort by `earned_at` for recency.
 *
 * @param int $user_id WordPress user ID.
 * @return array List of earned badge data.
 */
function wb_gam_get_user_badges( int $user_id ): array {
	return \WBGam\Engine\BadgeEngine::get_user_badges( $user_id );
}

/**
 * Get a user's current streak data.
 *
 * @since 1.0.0
 *
 * @param int $user_id WordPress user ID.
 * @return array{current_streak: int, longest_streak: int, last_active: string}
 */
function wb_gam_get_user_streak( int $user_id ): array {
	return \WBGam\Engine\StreakEngine::get_streak( $user_id );
}

/**
 * Get the leaderboard for a given period.
 *
 * @since 1.0.0
 *
 * @param string $period 'all'|'week'|'month'|'day'.
 * @param int    $limit  Number of entries to return.
 * @return array List of leaderboard entries.
 */
function wb_gam_get_leaderboard( string $period = 'all', int $limit = 10 ): array {
	return \WBGam\Engine\LeaderboardEngine::get_leaderboard( $period, $limit );
}

/**
 * Get one page of the leaderboard, to browse past the first screen.
 *
 * Paging is forward-only and keyset-based: pass back `next_cursor` from the previous page. There is
 * no page number or offset input, on purpose. Ranks are absolute, so page two starts where page one
 * ended, and members tied on points keep one rank across the break. Day, week and month boards end
 * at 500 ranks; the all-time board does not.
 *
 * A cursor that is malformed or belongs to another board (a different period or currency) returns an
 * empty page with `invalid_cursor` set, never stale data.
 *
 * @since 1.6.5
 *
 * @param string $period     'all'|'week'|'month'|'day'.
 * @param int    $limit      Page size, 1-100.
 * @param string $cursor     `next_cursor` from the previous page, empty for the first page.
 * @param string $point_type Currency slug, empty for the primary currency.
 * @return array{rows: array, has_more: bool, next_cursor: string, offset: int, total: int, invalid_cursor?: bool}
 */
function wb_gam_get_leaderboard_page( string $period = 'all', int $limit = 25, string $cursor = '', string $point_type = '' ): array {
	return \WBGam\Engine\LeaderboardEngine::get_leaderboard_page( $period, $limit, '', 0, $point_type, $cursor );
}

/**
 * How many members a leaderboard holds (cached for five minutes), for a "page X of Y" pager.
 *
 * @since 1.6.5
 *
 * @param string $period     'all'|'week'|'month'|'day'.
 * @param string $point_type Currency slug, empty for the primary currency.
 * @return int Members ranked on that board (at most 500 for day, week and month).
 */
function wb_gam_get_leaderboard_total( string $period = 'all', string $point_type = '' ): int {
	return \WBGam\Engine\LeaderboardEngine::get_total( $period, '', 0, $point_type );
}

/**
 * Check if a feature flag is enabled.
 *
 * @since 1.0.0
 *
 * @param string $feature Feature flag key (e.g. 'cohort_leagues').
 * @return bool True if the feature is enabled.
 */
function wb_gam_is_feature_enabled( string $feature ): bool {
	return \WBGam\Engine\FeatureFlags::is_enabled( $feature );
}

/**
 * Get active challenges for a user.
 *
 * Returns all challenges that are currently active and available
 * for the given user, including progress data.
 *
 * @since 1.0.0
 *
 * @param int $user_id WordPress user ID.
 * @return array List of active challenge data for the user.
 */
function wb_gam_get_user_challenges( int $user_id ): array {
	return ChallengeEngine::get_active_challenges( $user_id );
}

/**
 * Submit a gamification event for processing.
 *
 * Creates an Event and routes it through Engine::process() so the full
 * pipeline runs (points, badges, streaks, webhooks, etc.).
 *
 * @since 1.0.0
 *
 * @param int    $user_id   WordPress user ID who triggered the event.
 * @param string $action_id Registered action identifier to fire.
 * @param array  $meta      Optional metadata to attach to the event.
 * @return bool True on success, false if validation fails.
 */
function wb_gam_submit_event( int $user_id, string $action_id, array $meta = array() ): bool {
	if ( $user_id <= 0 || '' === $action_id ) {
		return false;
	}

	return Engine::process(
		new Event(
			array(
				'action_id' => $action_id,
				'user_id'   => $user_id,
				'object_id' => (int) ( $meta['object_id'] ?? 0 ),
				'metadata'  => $meta,
			)
		)
	);
}

/**
 * Get all registered gamification actions.
 *
 * Returns the full list of actions that have been registered
 * via manifests or the wb_gam_register_action() API.
 *
 * @since 1.0.0
 *
 * @return array Associative array of action definitions keyed by action ID.
 */
function wb_gam_get_actions(): array {
	return Registry::get_actions();
}

/**
 * The display label for an action id, as every WB Gamification surface shows it.
 *
 * Covers registered actions, engine ids (kudos, manual awards) and ids an integration names
 * through the `wb_gam_action_label` filter (e.g. Jetonomy forum reputation), with a readable
 * fallback. Use this instead of building a label map, so a partner's points history reads the
 * same as the toast and the plugin's own history.
 *
 * @since 1.6.5
 *
 * @param string $action_id Action identifier from the points ledger.
 * @param bool   $done      True where it already happened ("Published a blog post"). Since 1.7.3.
 * @return string Translated label; '' only for an empty id.
 */
function wb_gam_get_action_label( string $action_id, bool $done = false ): string {
	return Registry::label_for( $action_id, $done );
}

// ── Read and act on a member's gamification data ────────────────────────────
//
// Partner plugins (BuddyNext, Jetonomy, themes) call these instead of the internal engine
// classes, so a refactor inside WB Gamification never breaks them. Each is a thin, stable
// wrapper; the engine class it names is the implementation, not the contract.

/**
 * Whether the site owner has this action switched on (Settings > Points).
 *
 * @since 1.6.5
 *
 * @param string $action_id Action identifier.
 * @return bool
 */
function wb_gam_is_action_enabled( string $action_id ): bool {
	return Engine::is_action_enabled( $action_id );
}

/**
 * The points an action awards: the owner's setting, else the action's default.
 *
 * @since 1.6.5
 *
 * @param string $action_id Action identifier.
 * @return int 0 for an unregistered action.
 */
function wb_gam_get_action_points( string $action_id ): int {
	return Registry::action_points( $action_id );
}

/**
 * The display name of a point type ("Points", "Coins"), as the owner named it.
 *
 * @since 1.6.5
 *
 * @param string $slug Point-type slug; '' for the site's default type.
 * @return string Never empty.
 */
function wb_gam_get_point_type_label( string $slug = '' ): string {
	$types  = new \WBGam\Services\PointTypeService();
	$record = $types->get( $types->resolve( '' === $slug ? null : $slug ) );
	$label  = is_array( $record ) ? trim( (string) ( $record['label'] ?? '' ) ) : '';
	return '' !== $label ? $label : __( 'Points', 'wb-gamification' );
}

/**
 * An amount with the site's name for it, singular for exactly one: "1 Point", "+10 Karma".
 *
 * Use this wherever a number of points is shown, so every surface follows the owner's naming.
 *
 * @since 1.6.5
 *
 * @param int    $amount Amount.
 * @param string $slug   Point-type slug; '' for the site's default type.
 * @param bool   $signed Prefix a positive amount with "+" (an award).
 * @return string Plain text; escape on output.
 */
function wb_gam_format_points( int $amount, string $slug = '', bool $signed = false ): string {
	return ( new \WBGam\Services\PointTypeService() )->format( $amount, $slug, $signed );
}

/**
 * The display label of an action category slug ("member-blog" reads "Member Blog").
 *
 * @since 1.6.5
 *
 * @param string $slug Category slug.
 * @return string
 */
function wb_gam_get_category_label( string $slug ): string {
	return Registry::category_label( $slug );
}

/**
 * Whether a gamification module (kudos, badges, challenges, ...) is switched on.
 *
 * @since 1.6.5
 *
 * @param string $slug Module slug, as listed on Settings > Modules.
 * @return bool
 */
function wb_gam_is_module_enabled( string $slug ): bool {
	return \WBGam\Engine\ModuleToggles::enabled( $slug );
}

/**
 * A member's recent point transactions, newest first. `created_at` is UTC.
 *
 * @since 1.6.5
 *
 * @param int         $user_id    Member.
 * @param int         $limit      Rows to return (1-100).
 * @param string|null $point_type Point-type slug; null for every type.
 * @return array<int, array{action_id: string, points: int, point_type: string, created_at: string}>
 */
function wb_gam_get_points_history( int $user_id, int $limit = 20, ?string $point_type = null ): array {
	return PointsEngine::get_history( $user_id, $limit, $point_type );
}

/**
 * A member's rank on the leaderboard.
 *
 * @since 1.6.5
 *
 * @param int    $user_id    Member.
 * @param string $period     'all', 'month', 'week' or 'day'.
 * @param string $point_type Point-type slug; '' for the default type.
 * @return array{rank: int, points: int, points_to_next: int|null}
 */
function wb_gam_get_user_rank( int $user_id, string $period = 'all', string $point_type = '' ): array {
	return \WBGam\Engine\LeaderboardEngine::get_user_rank( $user_id, $period, '', 0, $point_type );
}

/**
 * The points a member has earned: balance plus points spent on rewards. Levels follow this, so
 * compute "points to the next level" from it, not from the balance.
 *
 * @since 1.6.5
 *
 * @param int $user_id Member.
 * @return int
 */
function wb_gam_get_earned_points( int $user_id ): int {
	return PointsEngine::get_earned( $user_id );
}

/**
 * Whether a wb_gam_level_changed call is a climb. The hook fires for a drop too; announce only a
 * climb (a toast, a notification) and apply a drop quietly.
 *
 * @since 1.6.5
 *
 * @param array|null $new_level New level, as passed to wb_gam_level_changed.
 * @param array|null $old_level Previous level, or null.
 * @return bool
 */
function wb_gam_is_level_climb( ?array $new_level, ?array $old_level ): bool {
	return LevelEngine::is_climb( $new_level, $old_level );
}

/**
 * The next level a member is working toward.
 *
 * @since 1.6.5
 *
 * @param int $user_id Member.
 * @return array|null Level data, or null at the top level.
 */
function wb_gam_get_next_level( int $user_id ): ?array {
	return LevelEngine::get_next_level( $user_id );
}

/**
 * Points per site-calendar day, for a contribution heatmap.
 *
 * @since 1.6.5
 *
 * @param int $user_id Member.
 * @param int $days    Days to look back.
 * @return array<string, int> Site-calendar Y-m-d => points, oldest first.
 */
function wb_gam_get_contribution_data( int $user_id, int $days = 365 ): array {
	return \WBGam\Engine\StreakEngine::get_contribution_data( $user_id, $days );
}

/**
 * Every badge, each marked earned or not for this member (locked badges show what to aim for).
 *
 * @since 1.6.5
 *
 * @param int $user_id Member; 0 lists the badges without earned status.
 * @return array<int, array{id: string, name: string, description: string, image_url: string|null, is_credential: bool, category: string, earned: bool, earned_at: string|null}> `earned_at` is UTC.
 */
function wb_gam_get_all_badges_for_user( int $user_id = 0 ): array {
	return \WBGam\Engine\BadgeEngine::get_all_badges_for_user( $user_id );
}

/**
 * The badges a member chose to share publicly.
 *
 * @since 1.6.5
 *
 * @param int $user_id Member.
 * @return string[] Badge ids.
 */
function wb_gam_get_shared_badges( int $user_id ): array {
	return \WBGam\Engine\BadgeShare::shared_badges( $user_id );
}

/**
 * The public share page of a badge a member earned.
 *
 * @since 1.6.5
 *
 * @param string $badge_id Badge id.
 * @param int    $user_id  Member who earned it.
 * @return string
 */
function wb_gam_get_badge_share_url( string $badge_id, int $user_id ): string {
	return \WBGam\Engine\BadgeSharePage::get_share_url( $badge_id, $user_id );
}

/**
 * Send kudos from one member to another, with every rule the Give Kudos form applies.
 *
 * @since 1.6.5
 *
 * @param int    $giver_id    Sender.
 * @param int    $receiver_id Recipient.
 * @param string $message     Optional note.
 * @return true|WP_Error WP_Error explains a refusal (module off, daily limit, self-kudos, ...).
 */
function wb_gam_send_kudos( int $giver_id, int $receiver_id, string $message = '' ): bool|WP_Error {
	return \WBGam\Engine\KudosEngine::send( $giver_id, $receiver_id, $message );
}

/**
 * Whether a member may send kudos right now (module on, daily limit not reached).
 *
 * @since 1.6.5
 *
 * @param int $giver_id Sender.
 * @return bool
 */
function wb_gam_can_send_kudos( int $giver_id ): bool {
	return \WBGam\Engine\KudosEngine::can_send( $giver_id );
}

/**
 * Whether the sender already gave this member kudos within the cooldown.
 *
 * @since 1.6.5
 *
 * @param int $giver_id         Sender.
 * @param int $receiver_id      Recipient.
 * @param int $cooldown_seconds Window to look back.
 * @return bool
 */
function wb_gam_has_recent_kudos( int $giver_id, int $receiver_id, int $cooldown_seconds ): bool {
	return \WBGam\Engine\KudosEngine::has_recent_kudos_to_receiver( $giver_id, $receiver_id, $cooldown_seconds );
}

/**
 * Kudos a member received, newest first.
 *
 * @since 1.6.5
 *
 * @param int $user_id Recipient.
 * @param int $limit   Rows to return.
 * @return array
 */
function wb_gam_get_kudos_received( int $user_id, int $limit = 20 ): array {
	return \WBGam\Engine\KudosEngine::get_received( $user_id, $limit );
}

/**
 * How many kudos a member has received.
 *
 * @since 1.6.5
 *
 * @param int $user_id Recipient.
 * @return int
 */
function wb_gam_get_kudos_received_count( int $user_id ): int {
	return \WBGam\Engine\KudosEngine::get_received_count( $user_id );
}

/**
 * Whether the site owner handed the leaderboard to Jetonomy's reputation board
 * (Settings > Appearance > Community Leaderboard, filter wb_gam_defer_leaderboard_to_jetonomy).
 *
 * WB Gamification then hides its own leaderboard and top-members blocks; a partner that shows
 * a leaderboard page or menu item should hide it too, so members see one ranking, not two.
 *
 * @since 1.6.5
 *
 * @return bool
 */
function wb_gam_leaderboard_deferred_to_jetonomy(): bool {
	return \WBGam\Integrations\Jetonomy\DisplayDefer::defers_leaderboard();
}
