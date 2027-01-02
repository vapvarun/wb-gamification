<?php
/**
 * Gamification Hub block - Wbcom Block Quality Standard render.
 *
 * Phase D.5 migration: per-instance scoped CSS, design tokens via
 * `wb-gam-tokens`, `.wb-gam-block-{uniqueId}` wrapper class - without
 * disturbing the existing Interactivity API store wired up in
 * `assets/interactivity/index.js` (preserved until Phase E).
 *
 * @package WB_Gamification
 *
 * @var array $attributes Block attributes.
 */

defined( 'ABSPATH' ) || exit;
// Silencing convention-driven false positives so Plugin Check signal stays clean:
//   - PrefixAllGlobals.NonPrefixedHooknameFound - plugin uses `wb_gam_*` as its
//     established hook prefix (documented in CLAUDE.md, declared in .phpcs.xml).
//     Plugin Check auto-detects `wb_gamification` from the text-domain header
//     and doesn't share the .phpcs.xml prefix list; hooks like
//     `wb_gam_points_redeemed` are part of the public 1.0 API and can't rename.
//   - PrefixAllGlobals.NonPrefixedFunctionFound - same convention. Helper
//     functions exported under `wb_gam_*` are documented in `src/Extensions/`.
//   - PluginCheck.Security.DirectDB.UnescapedDBParameter +
//     WordPress.DB.PreparedSQL.InterpolatedNotPrepared - this file does custom-
//     table work. Table names are interpolated from `{$wpdb->prefix}` plus
//     literal constants (no user input); user-supplied values pass through
//     `$wpdb->prepare()`. MySQL doesn't allow placeholder table names, so the
//     interpolation is unavoidable.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

// Block render.php files are invoked from inside render_callback by the
// WP block registrar, so every $wb_gam_* in this file is function-scoped,
// not global. PrefixAllGlobals can't tell - its `phpcs:disable` here is
// the WP-standard way to silence the false positive. The plugin's own
// .phpcs.xml already declares `wb_gam` as a valid prefix; this annotation
// extends that signal to Plugin Check's internal phpcs invocation.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound


use WBGam\Blocks\CSS as WB_Gam_Block_CSS;
use WBGam\Engine\BadgeEngine;
use WBGam\Engine\BlockHooks;
use WBGam\Engine\ChallengeEngine;
use WBGam\Engine\CommunityChallengeEngine;
use WBGam\Engine\KudosEngine;
use WBGam\Engine\LeaderboardEngine;
use WBGam\Engine\LevelEngine;
use WBGam\Engine\ModuleToggles;
use WBGam\Engine\NudgeEngine;
use WBGam\Engine\PointsEngine;
use WBGam\Engine\RedemptionEngine;
use WBGam\Engine\Registry;
use WBGam\Engine\StreakEngine;

$wb_gam_attrs   = is_array( $attributes ) ? $attributes : array();
$wb_gam_unique  = ! empty( $wb_gam_attrs['uniqueId'] )
	? sanitize_html_class( (string) $wb_gam_attrs['uniqueId'] )
	: substr( md5( wp_json_encode( $wb_gam_attrs ) ), 0, 8 );

WB_Gam_Block_CSS::add( $wb_gam_unique, $wb_gam_attrs );
$wb_gam_visibility = WB_Gam_Block_CSS::get_visibility_classes( $wb_gam_attrs );

$wb_gam_classes = array_filter(
	array(
		'gam-page',
		'wb-gam-hub',
		'wb-gam-block-' . $wb_gam_unique,
		$wb_gam_visibility,
	)
);

wp_enqueue_style( 'wb-gam-tokens' );
wp_enqueue_style( 'wb-gamification-hub' );
wp_enqueue_script( 'wb-gam-dialog' );
wp_enqueue_script_module( 'wb-gamification-hub' );

// Conversion modal asset is registered globally; only enqueue when this hub
// instance actually has outbound conversion rules (cheap pre-check below).
$wb_gam_has_conv_rules = false;

$wb_gam_user_id = get_current_user_id();

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only panel pre-open from URL.
$wb_gam_pre_open = isset( $_GET['panel'] ) ? sanitize_key( wp_unslash( $_GET['panel'] ) ) : '';

if ( 0 === $wb_gam_user_id ) {
	$wb_gam_classes[] = 'gam-page--guest';
	$wb_gam_wrapper   = get_block_wrapper_attributes(
		array(
			'class' => implode( ' ', $wb_gam_classes ),
		)
	);

	// A top-3 leaderboard preview for anonymous visitors (top 10 when the link asks for the leaderboard) -- social proof that turns "log in to climb
	// the leaderboard" from a claim into something they can see. get_leaderboard() already applies the
	// eligibility rules (existence, opt-out, owner-excluded, positive balance), so a member who opted
	// out never appears here; the preview cannot leak anyone who chose to be hidden.
	//
	// Owner control, default ON: right for a PUBLIC community (the common case for a gamified hub), and
	// an owner running a private community turns it off in one place -- or a site gates it per-request
	// through the filter. One option, one filter, no maze.
	// "Defer to Jetonomy" hides Gamification's board for visitors too, as it does for members
	// (Basecamp 10566182175).
	$wb_gam_show_anon_board = (bool) get_option( 'wb_gam_hub_anon_leaderboard', true ) && ! \WBGam\Integrations\Jetonomy\DisplayDefer::defers_leaderboard();
	/**
	 * Filter whether the hub shows anonymous visitors a top-3 leaderboard preview.
	 *
	 * @since 1.6.4
	 * @param bool $show Whether to render the preview (default: the wb_gam_hub_anon_leaderboard option).
	 */
	$wb_gam_show_anon_board = (bool) apply_filters( 'wb_gam_hub_anon_leaderboard', $wb_gam_show_anon_board );

	$wb_gam_anon_top = $wb_gam_show_anon_board ? LeaderboardEngine::get_leaderboard( 'all', 'leaderboard' === $wb_gam_pre_open ? 10 : 3 ) : array();
	?>
	<div <?php echo $wb_gam_wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
		<div class="gam-nudge">
			<span class="gam-nudge__icon"><i class="icon-log-in"></i></span>
			<?php if ( get_option( 'users_can_register' ) ) : ?>
				<div class="gam-nudge__body">
					<span class="gam-nudge__label"><?php esc_html_e( 'Join the community', 'wb-gamification' ); ?></span>
					<span class="gam-nudge__text">
						<?php echo esc_html( sprintf( /* translators: %s: the site's name for points, mid-sentence (e.g. "points", or a name the owner chose) */ __( 'Sign up to track your %s, earn badges, and climb the leaderboard.', 'wb-gamification' ), ( new \WBGam\Services\PointTypeService() )->name_in_sentence( 2 ) ) ); ?>
						<?php esc_html_e( 'Already a member?', 'wb-gamification' ); ?>
						<a href="<?php echo esc_url( wp_login_url( get_permalink() ) ); ?>"><?php esc_html_e( 'Log in', 'wb-gamification' ); ?></a>
					</span>
				</div>
				<a href="<?php echo esc_url( wp_registration_url() ); ?>" class="gam-nudge__action">
					<?php esc_html_e( 'Sign up', 'wb-gamification' ); ?>
				</a>
			<?php else : ?>
				<div class="gam-nudge__body">
					<span class="gam-nudge__label"><?php esc_html_e( 'Members only', 'wb-gamification' ); ?></span>
					<span class="gam-nudge__text"><?php echo esc_html( sprintf( /* translators: %s: the site's name for points, mid-sentence (e.g. "points", or a name the owner chose) */ __( 'Log in to track your %s, earn badges, and climb the leaderboard.', 'wb-gamification' ), ( new \WBGam\Services\PointTypeService() )->name_in_sentence( 2 ) ) ); ?></span>
				</div>
				<a href="<?php echo esc_url( wp_login_url( get_permalink() ) ); ?>" class="gam-nudge__action">
					<?php esc_html_e( 'Log in', 'wb-gamification' ); ?>
				</a>
			<?php endif; ?>
		</div>
		<?php if ( $wb_gam_anon_top ) : ?>
			<div class="gam-anon-board" aria-label="<?php esc_attr_e( 'Top members', 'wb-gamification' ); ?>">
				<h3 class="gam-anon-board__title"><?php esc_html_e( 'Top members', 'wb-gamification' ); ?></h3>
				<ol class="gam-anon-board__list">
					<?php foreach ( $wb_gam_anon_top as $wb_gam_lb_row ) : ?>
						<li class="gam-anon-board__row gam-anon-board__row--<?php echo (int) $wb_gam_lb_row['rank']; ?>">
							<span class="gam-anon-board__rank"><?php echo esc_html( number_format_i18n( (int) $wb_gam_lb_row['rank'] ) ); ?></span>
							<?php if ( ! empty( $wb_gam_lb_row['avatar_url'] ) ) : ?>
								<img class="gam-anon-board__avatar" src="<?php echo esc_url( (string) $wb_gam_lb_row['avatar_url'] ); ?>" alt="" width="32" height="32" loading="lazy" />
							<?php endif; ?>
							<span class="gam-anon-board__name"><?php echo esc_html( (string) $wb_gam_lb_row['display_name'] ); ?></span>
							<span class="gam-anon-board__points">
								<?php
								echo esc_html( wb_gam_format_points( (int) $wb_gam_lb_row['points'] ) );
								?>
							</span>
						</li>
					<?php endforeach; ?>
				</ol>
			</div>
		<?php endif; ?>
	</div>
	<?php
	return;
}

// A member the owner excluded from earning is told so, calmly, instead of being
// nudged to earn or shown a rank (Basecamp 10521806629).
$wb_gam_can_earn = PointsEngine::user_can_earn( $wb_gam_user_id );
$wb_gam_nudge    = $wb_gam_can_earn ? NudgeEngine::get_nudge( $wb_gam_user_id ) : array();

// Multi-currency: aggregate balance + meta for every active point type.
// Sites with only the primary type render exactly one tile (same as before).
$wb_gam_pt_service   = new \WBGam\Services\PointTypeService();
$wb_gam_conv_service = new \WBGam\Services\PointTypeConversionService();
$wb_gam_pt_catalog   = $wb_gam_pt_service->list();
$wb_gam_balances     = PointsEngine::get_totals_by_type( $wb_gam_user_id );

// Index outbound conversion rules per source-type slug - so each currency
// tile can show a "Convert" button only when a rule exists for that slug.
$wb_gam_conv_rules = $wb_gam_conv_service->list_active();
$wb_gam_outbound   = array();
foreach ( $wb_gam_conv_rules as $wb_gam_rule ) {
	$wb_gam_outbound[ (string) $wb_gam_rule['from_type'] ][] = $wb_gam_rule;
}
$wb_gam_has_conv_rules = ! empty( $wb_gam_conv_rules );

if ( $wb_gam_has_conv_rules ) {
	wp_enqueue_script( 'wb-gamification-hub-convert' );
	// One-shot localisation; safe to call again - wp_localize_script is idempotent for repeated identical data, and the modal is a singleton.
	wp_localize_script(
		'wb-gamification-hub-convert',
		'wbGamHubConvert',
		array(
			'restUrl' => esc_url_raw( rest_url( 'wb-gamification/v1/' ) ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
		)
	);
}

$wb_gam_currencies = array();
foreach ( $wb_gam_pt_catalog as $wb_gam_pt ) {
	$wb_gam_slug         = (string) $wb_gam_pt['slug'];
	$wb_gam_currencies[] = array(
		'slug'           => $wb_gam_slug,
		'label'          => (string) $wb_gam_pt['label'],
		'icon'           => (string) ( $wb_gam_pt['icon'] ?? '' ) ?: 'star', // An emptied icon falls back too.
		'balance'        => (int) ( $wb_gam_balances[ $wb_gam_slug ] ?? 0 ),
		'is_default'     => (int) $wb_gam_pt['is_default'] === 1,
		'convert_rules'  => $wb_gam_outbound[ $wb_gam_slug ] ?? array(),
	);
}

/**
 * Filter the hub block's currency tiles before render.
 *
 * Reorder, add custom currency tiles (e.g. an external loyalty balance
 * pulled from another system), or hide tiles based on user role.
 *
 * @since 1.0.0
 *
 * @param array $currencies Array of {slug, label, icon, balance, is_default, convert_rules} tiles.
 * @param array $attributes Block attributes.
 * @param int   $user_id    Member whose hub is being rendered.
 */
$wb_gam_currencies = (array) apply_filters( 'wb_gam_block_hub_currencies', $wb_gam_currencies, $wb_gam_attrs, $wb_gam_user_id );
$wb_gam_level      = LevelEngine::get_level_for_user( $wb_gam_user_id );
$wb_gam_next_lvl   = LevelEngine::get_next_level( $wb_gam_user_id );
$wb_gam_progress   = (int) LevelEngine::get_progress_percent( $wb_gam_user_id );
$wb_gam_badges     = BadgeEngine::get_user_badges( $wb_gam_user_id );
$wb_gam_streak     = StreakEngine::get_streak( $wb_gam_user_id );
$wb_gam_challenges           = ModuleToggles::enabled( 'challenges' ) ? ChallengeEngine::get_active_challenges( $wb_gam_user_id ) : array();
$wb_gam_community_challenges = ModuleToggles::enabled( 'community_challenges' ) ? CommunityChallengeEngine::get_visible() : array();
$wb_gam_rank_data  = LeaderboardEngine::get_user_rank( $wb_gam_user_id, 'week' );
$wb_gam_rank       = $wb_gam_can_earn ? (int) ( $wb_gam_rank_data['rank'] ?? 0 ) : 0;
$wb_gam_kudos_recv = (int) KudosEngine::get_received_count( $wb_gam_user_id );
$wb_gam_badge_cnt  = count( $wb_gam_badges );

// The member's catalog: badges this site can award, plus any they already hold.
$wb_gam_total_defs = count( BadgeEngine::get_all_badges_for_user( $wb_gam_user_id ) );
$wb_gam_locked     = max( 0, $wb_gam_total_defs - $wb_gam_badge_cnt );

$wb_gam_current_streak = (int) ( $wb_gam_streak['current_streak'] ?? 0 );
$wb_gam_longest_streak = (int) ( $wb_gam_streak['longest_streak'] ?? 0 );
$wb_gam_personal_count   = count( $wb_gam_challenges );
$wb_gam_community_count  = count( $wb_gam_community_challenges );
$wb_gam_active_count     = $wb_gam_personal_count + $wb_gam_community_count;
$wb_gam_level_name     = (string) ( $wb_gam_level['name'] ?? __( 'Newcomer', 'wb-gamification' ) );

$wb_gam_cards = array(
	'badges'      => array(
		'icon'        => 'award',
		'title'       => __( 'My Badges', 'wb-gamification' ),
		'desc'        => sprintf(
			/* translators: 1: earned badge count, 2: locked badge count */
			__( '%1$d earned, %2$d locked', 'wb-gamification' ),
			$wb_gam_badge_cnt,
			$wb_gam_locked
		),
		'pill'        => $wb_gam_badge_cnt > 0
			? array( 'text' => (string) $wb_gam_badge_cnt, 'class' => 'gam-pill--success' )
			: null,
		'block_slug'  => 'badge-showcase',
		'block_attrs' => array( 'show_locked' => true ),
	),
	'leaderboard' => array(
		'icon'        => 'trophy',
		'title'       => __( 'Leaderboard', 'wb-gamification' ),
		'desc'        => $wb_gam_rank
			? sprintf(
				\WBGam\Engine\MemberPrefs::get( $wb_gam_user_id )['leaderboard_opt_out']
					/* translators: %s: rank position (e.g. "#3"). Shown to a member who is not on the leaderboard by choice. */
					? __( "You're ranked %s this week (only you see this)", 'wb-gamification' )
					/* translators: %s: rank position (e.g. "#3") */
					: __( "You're ranked %s this week", 'wb-gamification' ),
				'#' . number_format_i18n( $wb_gam_rank )
			)
			: ( $wb_gam_can_earn ? __( 'Not ranked yet this week', 'wb-gamification' ) : __( 'Not on the leaderboard', 'wb-gamification' ) ),
		'pill'        => $wb_gam_rank
			? array( 'text' => '#' . number_format_i18n( $wb_gam_rank ), 'class' => 'gam-pill--accent' )
			: null,
		'block_slug'  => 'leaderboard',
		'block_attrs' => array( 'period' => 'week' ),
	),
	'earning'     => array(
		'icon'        => 'lightbulb',
		'title'       => __( 'How to Earn', 'wb-gamification' ),
		'desc'        => sprintf(
			/* translators: 1: number of available actions, 2: the site's name for points, mid-sentence (e.g. "points", or a name the owner chose) */
			__( '%1$d ways to earn %2$s', 'wb-gamification' ),
			count( Registry::ways_to_earn() ),
			( new \WBGam\Services\PointTypeService() )->name_in_sentence( 2 )
		),
		'pill'        => null,
		'block_slug'  => 'earning-guide',
		'block_attrs' => array(),
	),
	'kudos'       => array(
		'icon'        => 'heart-handshake',
		'title'       => __( 'Kudos', 'wb-gamification' ),
		'desc'        => sprintf(
			/* translators: %d: number of kudos received */
			_n( '%d kudos received', '%d kudos received', $wb_gam_kudos_recv, 'wb-gamification' ),
			$wb_gam_kudos_recv
		),
		'pill'        => $wb_gam_kudos_recv > 0
			? array( 'text' => (string) $wb_gam_kudos_recv, 'class' => 'gam-pill--info' )
			: null,
		'block_slug'  => 'kudos-feed',
		'block_attrs' => array(),
	),
	'history'     => array(
		'icon'        => 'history',
		'title'       => __( 'Activity', 'wb-gamification' ),
		'desc'        => sprintf(
			/* translators: %s: the site's singular name for points, mid-sentence (e.g. "point", or a name the owner chose) */
			__( 'Your recent %s activity', 'wb-gamification' ),
			( new \WBGam\Services\PointTypeService() )->name_in_sentence( 1 )
		),
		'pill'        => null,
		'block_slug'  => 'points-history',
		'block_attrs' => array(),
	),
);

// On a Jetonomy site the reputation leaderboard is the single ranking
// (wb-gam points mirror reputation 1:1), so DisplayDefer suppresses the
// leaderboard block. Drop the hub card too - otherwise its tile would open
// an empty panel. Badges + everything else stay; only the duplicate ranking
// is removed.
if ( \WBGam\Integrations\Jetonomy\DisplayDefer::defers_leaderboard() ) {
	unset( $wb_gam_cards['leaderboard'] );
}

// Challenges card is only meaningful when there's something to enter. An
// empty "0 active challenges" tile pointing at a panel that also says
// "no active challenges" is two layers of empty state for the same fact -
// confusing for non-technical members. Conditionally inject the card so the
// hub grid collapses cleanly when nothing's running (Basecamp 9925231618).
//
// The card counts BOTH personal challenges (one-per-member) AND community
// challenges (global counter, everyone contributes). Pre-1.4.1 the hub
// only surfaced personal challenges, so an active community challenge was
// invisible from the hub even though the dedicated community-challenges
// block on a separate page would render it. Closes Basecamp #9932977222.
if ( $wb_gam_active_count > 0 ) {
	// Build the description from whichever buckets are non-empty so the
	// copy is informative for community-only, personal-only, AND mixed
	// states. The pill stays a single count of the combined total.
	if ( $wb_gam_personal_count > 0 && $wb_gam_community_count > 0 ) {
		$wb_gam_challenges_desc = sprintf(
			/* translators: 1: personal challenge count, 2: community challenge count */
			__( '%1$d personal, %2$d community', 'wb-gamification' ),
			$wb_gam_personal_count,
			$wb_gam_community_count
		);
	} elseif ( $wb_gam_community_count > 0 ) {
		$wb_gam_challenges_desc = sprintf(
			/* translators: %d: number of community challenges */
			_n( '%d community challenge', '%d community challenges', $wb_gam_community_count, 'wb-gamification' ),
			$wb_gam_community_count
		);
	} else {
		$wb_gam_challenges_desc = sprintf(
			/* translators: %d: number of personal challenges */
			_n( '%d active challenge', '%d active challenges', $wb_gam_personal_count, 'wb-gamification' ),
			$wb_gam_personal_count
		);
	}

	// Panel renders the personal-challenges block first, then the
	// community-challenges block - only the blocks that actually have
	// data, so the panel doesn't show duplicate empty states.
	$wb_gam_panel_blocks = array();
	if ( $wb_gam_personal_count > 0 ) {
		$wb_gam_panel_blocks[] = array( 'slug' => 'challenges',           'attrs' => array() );
	}
	if ( $wb_gam_community_count > 0 ) {
		$wb_gam_panel_blocks[] = array( 'slug' => 'community-challenges', 'attrs' => array() );
	}

	$wb_gam_challenges_card = array(
		'icon'         => 'target',
		'title'        => __( 'Challenges', 'wb-gamification' ),
		'desc'         => $wb_gam_challenges_desc,
		'pill'         => array( 'text' => (string) $wb_gam_active_count, 'class' => 'gam-pill--warning' ),
		// Primary block_slug kept for backwards compatibility with any
		// theme override reading the array. Combined panel rendering is
		// driven by `panel_blocks` below.
		'block_slug'   => 'challenges',
		'block_attrs'  => array(),
		'panel_blocks' => $wb_gam_panel_blocks,
	);
	// Insert immediately after `badges` so card order stays predictable.
	$wb_gam_cards = array_merge(
		array_slice( $wb_gam_cards, 0, 1, true ),
		array( 'challenges' => $wb_gam_challenges_card ),
		array_slice( $wb_gam_cards, 1, null, true )
	);
}

// The reward store, once the owner has a reward to offer. Its Redeem buttons are Interactivity
// directives, which do nothing in cloned markup, so this panel is moved into the dialog ('live').
$wb_gam_stocks = ModuleToggles::enabled( 'redemption' ) ? array_column( RedemptionEngine::get_items(), 'stock' ) : array();
if ( $wb_gam_stocks ) {
	// No stock number means unlimited, 0 means sold out.
	$wb_gam_rewards = count( array_filter( $wb_gam_stocks, static fn ( $stock ) => null === $stock || (int) $stock > 0 ) );

	$wb_gam_cards['store'] = array(
		'icon'        => 'shopping-cart',
		'title'       => __( 'Redemption store', 'wb-gamification' ),
		'desc'        => 0 === $wb_gam_rewards ? __( 'All rewards are sold out right now', 'wb-gamification' ) : sprintf(
			/* translators: 1: number of rewards, 2: the site's name for points, mid-sentence (e.g. "points", or a name the owner chose) */
			_n( '%1$d reward to get with your %2$s', '%1$d rewards to get with your %2$s', $wb_gam_rewards, 'wb-gamification' ),
			$wb_gam_rewards,
			$wb_gam_pt_service->name_in_sentence( 2 )
		),
		'pill'        => null,
		'block_slug'  => 'redemption-store',
		'block_attrs' => array(
			'columns'     => 1,
			'showBalance' => true,
		),
		'live'        => true,
	);
}

if ( ! ModuleToggles::enabled( 'kudos' ) ) {
	unset( $wb_gam_cards['kudos'] );
}

// A suggestion is only useful when the panel it opens is on this page.
if ( ! empty( $wb_gam_nudge['panel'] ) && ! isset( $wb_gam_cards[ $wb_gam_nudge['panel'] ] ) ) {
	$wb_gam_nudge = array();
}

$wb_gam_context = wp_json_encode( array( 'preOpen' => $wb_gam_pre_open ) );

// Translated panel headings, keyed by panel key, delivered to the Interactivity
// store. Script modules cannot use wp_set_script_translations, so the store
// reads these already-translated titles instead of a hardcoded English map -
// covering every open path (card click, nudge, and URL pre-open).
$wb_gam_panel_titles = array();
foreach ( $wb_gam_cards as $wb_gam_title_key => $wb_gam_title_card ) {
	if ( isset( $wb_gam_title_card['title'] ) ) {
		$wb_gam_panel_titles[ (string) $wb_gam_title_key ] = (string) $wb_gam_title_card['title'];
	}
}

$wb_gam_wrapper = get_block_wrapper_attributes(
	array(
		'class'                    => implode( ' ', $wb_gam_classes ),
		'data-wp-interactive'      => 'wb-gamification/hub',
		'data-wp-context'          => $wb_gam_context,
		'data-wp-init'             => 'callbacks.init',
		'data-wb-gam-panel-titles' => (string) wp_json_encode( $wb_gam_panel_titles ),
	)
);

BlockHooks::before( 'hub', $wb_gam_attrs );
?>
<div <?php echo $wb_gam_wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
	<?php
	if ( ! $wb_gam_can_earn ) :
		/**
		 * The note an excluded member sees on their Hub. Return '' to show none
		 * (for example when only staff or bot accounts are excluded).
		 *
		 * @since 1.7.1
		 *
		 * @param string $message Note text.
		 * @param int    $user_id Member.
		 */
		$wb_gam_excluded_note = (string) apply_filters(
			'wb_gam_hub_excluded_notice',
			sprintf(
				/* translators: %s: the site's name for points, starting the sentence (e.g. "Points", or a name the owner chose) */
				__( '%s are not being recorded for your account. Contact the site team if you think this is a mistake.', 'wb-gamification' ),
				$wb_gam_pt_service->name_for( 2 )
			),
			$wb_gam_user_id
		);
		if ( '' !== $wb_gam_excluded_note ) :
			?>
			<div class="gam-nudge" role="status">
				<span class="gam-nudge__icon"><i class="icon-info"></i></span>
				<div class="gam-nudge__body">
					<span class="gam-nudge__text"><?php echo esc_html( $wb_gam_excluded_note ); ?></span>
				</div>
			</div>
			<?php
		endif;
	endif;
	?>
	<?php if ( ! empty( $wb_gam_nudge['message'] ) ) :
		$wb_gam_nudge_icon  = (string) ( $wb_gam_nudge['icon'] ?? 'sparkles' );
		$wb_gam_nudge_panel = (string) ( $wb_gam_nudge['panel'] ?? '' );
		?>
		<div class="gam-nudge">
			<span class="gam-nudge__icon"><i class="icon-<?php echo esc_attr( $wb_gam_nudge_icon ); ?>"></i></span>
			<div class="gam-nudge__body">
				<span class="gam-nudge__label"><?php esc_html_e( 'Suggested for you', 'wb-gamification' ); ?></span>
				<span class="gam-nudge__text"><?php echo esc_html( (string) $wb_gam_nudge['message'] ); ?></span>
			</div>
			<?php if ( $wb_gam_nudge_panel ) : ?>
				<button class="gam-nudge__action"
					data-wp-on--click="actions.openPanel"
					data-wp-context="<?php echo esc_attr( wp_json_encode( array( 'panel' => $wb_gam_nudge_panel ) ) ); ?>">
					<?php esc_html_e( "Let's go", 'wb-gamification' ); ?>
				</button>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<div class="gam-stats">
		<?php foreach ( $wb_gam_currencies as $wb_gam_currency ) : ?>
			<div class="gam-stat gam-stat--currency" data-point-type="<?php echo esc_attr( $wb_gam_currency['slug'] ); ?>">
				<span class="gam-stat__icon"><i class="icon-<?php echo esc_attr( $wb_gam_currency['icon'] ); ?>"></i></span>
				<span class="gam-stat__value" data-wb-gam-fresh="<?php echo esc_attr( $wb_gam_currency['slug'] ); ?>"><?php echo esc_html( number_format_i18n( $wb_gam_currency['balance'] ) ); ?></span>
				<span class="gam-stat__label">
					<?php echo esc_html( $wb_gam_currency['label'] ); ?>
				</span>
				<?php if ( ! empty( $wb_gam_currency['convert_rules'] ) ) : ?>
					<button
						type="button"
						class="gam-stat__convert wbgam-btn wbgam-btn--sm wbgam-btn--secondary"
						data-wb-gam-convert-open
						data-from-type="<?php echo esc_attr( $wb_gam_currency['slug'] ); ?>"
						data-from-label="<?php echo esc_attr( $wb_gam_currency['label'] ); ?>"
						data-balance="<?php echo esc_attr( (string) $wb_gam_currency['balance'] ); ?>"
						aria-label="<?php
						/* translators: %s: currency label being converted. */
						echo esc_attr( sprintf( __( 'Convert %s', 'wb-gamification' ), $wb_gam_currency['label'] ) );
						?>"
					>
						<?php esc_html_e( 'Convert', 'wb-gamification' ); ?>
					</button>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>

		<div class="gam-stat">
			<span class="gam-stat__icon"><i class="icon-trending-up"></i></span>
			<span class="gam-stat__value"><?php echo esc_html( $wb_gam_level_name ); ?></span>
			<span class="gam-stat__label"><?php esc_html_e( 'Current Level', 'wb-gamification' ); ?></span>
			<div class="gam-stat__bar">
				<div class="gam-stat__bar-fill" style="width:<?php echo esc_attr( (string) $wb_gam_progress ); ?>%"></div>
			</div>
			<?php if ( $wb_gam_next_lvl ) : ?>
				<span class="gam-stat__sub">
					<?php
					/* translators: %s: next level name */
					printf( esc_html__( 'Next: %s', 'wb-gamification' ), esc_html( (string) $wb_gam_next_lvl['name'] ) );
					?>
				</span>
			<?php endif; ?>
		</div>

		<div class="gam-stat">
			<span class="gam-stat__icon"><i class="icon-award"></i></span>
			<span class="gam-stat__value"><?php echo esc_html( number_format_i18n( $wb_gam_badge_cnt ) ); ?></span>
			<span class="gam-stat__label"><?php esc_html_e( 'Badges Earned', 'wb-gamification' ); ?></span>
		</div>

		<?php if ( ModuleToggles::enabled( 'streaks' ) ) : ?>
		<div class="gam-stat">
			<span class="gam-stat__icon"><i class="icon-flame"></i></span>
			<span class="gam-stat__value"><?php echo esc_html( number_format_i18n( $wb_gam_current_streak ) ); ?></span>
			<span class="gam-stat__label"><?php esc_html_e( 'Day Streak', 'wb-gamification' ); ?></span>
			<span class="gam-stat__sub">
				<?php
				/* translators: %s: longest streak number */
				printf( esc_html( _n( 'Best: %s day', 'Best: %s days', $wb_gam_longest_streak, 'wb-gamification' ) ), esc_html( number_format_i18n( $wb_gam_longest_streak ) ) );
				?>
			</span>
		</div>
		<?php endif; ?>
	</div>

	<div class="gam-cards">
		<?php foreach ( $wb_gam_cards as $wb_gam_key => $wb_gam_card ) : ?>
			<div class="gam-card"
				role="button"
				tabindex="0"
				aria-haspopup="dialog"
				data-wp-on--click="actions.openPanel"
				data-wp-on--keydown="actions.onTileKey"
				data-wp-context="<?php echo esc_attr( wp_json_encode( array( 'panel' => $wb_gam_key ) ) ); ?>">
				<div class="gam-card__head">
					<span class="gam-card__icon"><i class="icon-<?php echo esc_attr( (string) $wb_gam_card['icon'] ); ?>"></i></span>
					<span class="gam-card__title"><?php echo esc_html( (string) $wb_gam_card['title'] ); ?></span>
					<?php if ( ! empty( $wb_gam_card['pill'] ) ) : ?>
						<span class="gam-pill <?php echo esc_attr( (string) $wb_gam_card['pill']['class'] ); ?>">
							<?php echo esc_html( (string) $wb_gam_card['pill']['text'] ); ?>
						</span>
					<?php endif; ?>
				</div>
				<p class="gam-card__desc" data-wb-gam-fresh="card-<?php echo esc_attr( (string) $wb_gam_key ); ?>"><?php echo esc_html( (string) $wb_gam_card['desc'] ); ?></p>
				<span class="gam-card__link">
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: HTML right-arrow entity displayed inline as the "view" affordance */
							__( 'View %s', 'wb-gamification' ),
							'&rarr;'
						)
					);
					?>
				</span>
			</div>
		<?php endforeach; ?>
	</div>

	<?php foreach ( $wb_gam_cards as $wb_gam_key => $wb_gam_card ) :
		// When a card declares `panel_blocks`, render each in order so a
		// single tile can stack multiple inner blocks (e.g. Challenges =
		// personal + community). Otherwise fall back to the legacy
		// single-block_slug shape so every existing card keeps working.
		if ( ! empty( $wb_gam_card['panel_blocks'] ) && is_array( $wb_gam_card['panel_blocks'] ) ) {
			$wb_gam_block_markup = '';
			foreach ( $wb_gam_card['panel_blocks'] as $wb_gam_panel_block ) {
				$wb_gam_block_markup .= render_block(
					array(
						'blockName' => 'wb-gamification/' . (string) $wb_gam_panel_block['slug'],
						'attrs'     => (array) ( $wb_gam_panel_block['attrs'] ?? array() ),
					)
				);
			}
		} else {
			$wb_gam_block_markup = render_block(
				array(
					'blockName' => 'wb-gamification/' . $wb_gam_card['block_slug'],
					'attrs'     => $wb_gam_card['block_attrs'],
				)
			);
		}
		if ( ! empty( $wb_gam_card['live'] ) ) :
			// What the member already redeemed, so "Your reward is ready" opens on it.
			$wb_gam_past = RedemptionEngine::get_user_redemptions( $wb_gam_user_id, 1 ) ? \WBGam\Engine\ShortcodeHandler::render_my_rewards() : '';
			?>
			<div id="gam-tpl-<?php echo esc_attr( (string) $wb_gam_key ); ?>" hidden>
				<div>
					<?php echo $wb_gam_block_markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Block output is already escaped by each block's render callback. ?>
					<?php // Always there: the store's view.js fills it after the member's first redeem. ?>
					<div data-wb-gam-past-rewards>
					<?php if ( '' !== $wb_gam_past ) : ?>
						<h3 class="gam-panel__subtitle"><?php esc_html_e( 'Your rewards', 'wb-gamification' ); ?></h3>
						<?php echo $wb_gam_past; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render_my_rewards(). ?>
					<?php endif; ?>
					</div>
				</div>
			</div>
			<?php
			continue;
		endif;
		?>
		<template id="gam-tpl-<?php echo esc_attr( (string) $wb_gam_key ); ?>">
			<?php echo $wb_gam_block_markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Block output is already escaped by each block's render callback. ?>
		</template>
	<?php endforeach; ?>

	<?php
	// A native <dialog>: showModal() gives the focus trap, Escape, the inert page behind it and the
	// backdrop; assets/js/dialog.js adds focus-return and backdrop click. The panel used to be a div
	// wearing role="dialog" aria-modal="true", which promised all of that and delivered none of it.
	?>
	<dialog class="wb-gam-drawer gam-panel" data-wb-gam-dialog aria-labelledby="gam-panel-title">
		<div class="gam-panel__header">
			<span id="gam-panel-title" class="gam-panel__title" data-wp-text="state.panelTitle"></span>
			<button type="button" class="wb-gam-close" data-wp-on--click="actions.closePanel" aria-label="<?php esc_attr_e( 'Close panel', 'wb-gamification' ); ?>">
				<i class="icon-x" aria-hidden="true"></i>
			</button>
		</div>
		<div class="gam-panel__body" id="gam-panel-body"></div>
	</dialog>

	<?php if ( ! empty( $wb_gam_conv_rules ) ) : ?>
		<!-- Currency-conversion modal - shared across all currency tiles.
		     Native <dialog>::showModal() provides role=dialog + aria-modal=true +
		     ESC + focus-trap implicitly. aria-labelledby points at the visible
		     <h2> title so screen readers announce the dialog by name. -->
		<dialog
			class="wb-gam-dialog wb-gam-dialog--form"
			data-wb-gam-convert-dialog
			aria-labelledby="wb-gam-convert-title"
		>
			<form method="dialog" class="wbgam-convert-form" data-wb-gam-convert-form>
				<header class="wb-gam-dialog__header">
					<h2 id="wb-gam-convert-title" class="wb-gam-dialog__title"><?php esc_html_e( 'Convert balance', 'wb-gamification' ); ?></h2>
					<button type="button" class="wb-gam-close" data-wb-gam-convert-close aria-label="<?php esc_attr_e( 'Close', 'wb-gamification' ); ?>"><i class="icon-x" aria-hidden="true"></i></button>
				</header>
				<div class="wb-gam-dialog__body">
					<p class="wbgam-convert-form__balance">
						<?php
						printf(
							/* translators: 1: balance amount, 2: currency label */
							esc_html__( 'You have %1$s %2$s available.', 'wb-gamification' ),
							'<strong data-wb-gam-convert-balance>0</strong>',
							'<span data-wb-gam-convert-from-label></span>'
						);
						?>
					</p>
					<label class="wbgam-convert-form__field">
						<span><?php esc_html_e( 'Convert to', 'wb-gamification' ); ?></span>
						<select data-wb-gam-convert-to required>
							<?php foreach ( $wb_gam_conv_rules as $wb_gam_rule ) : ?>
								<option
									value="<?php echo esc_attr( (string) $wb_gam_rule['to_type'] ); ?>"
									data-from-type="<?php echo esc_attr( (string) $wb_gam_rule['from_type'] ); ?>"
									data-from-amount="<?php echo esc_attr( (string) $wb_gam_rule['from_amount'] ); ?>"
									data-to-amount="<?php echo esc_attr( (string) $wb_gam_rule['to_amount'] ); ?>"
									data-min="<?php echo esc_attr( (string) ( $wb_gam_rule['min_convert'] ?? 1 ) ); ?>"
								>
									<?php
									$wb_gam_to_label = isset( $wb_gam_rule['to']['label'] ) ? (string) $wb_gam_rule['to']['label'] : (string) $wb_gam_rule['to_type'];
									$wb_gam_fr_label = isset( $wb_gam_rule['from']['label'] ) ? (string) $wb_gam_rule['from']['label'] : (string) $wb_gam_rule['from_type'];
									printf(
										/* translators: 1: source amount, 2: source label, 3: destination amount, 4: destination label. */
										esc_html__( '%1$d %2$s = %3$d %4$s', 'wb-gamification' ),
										(int) $wb_gam_rule['from_amount'],
										esc_html( $wb_gam_fr_label ),
										(int) $wb_gam_rule['to_amount'],
										esc_html( $wb_gam_to_label )
									);
									?>
								</option>
							<?php endforeach; ?>
						</select>
					</label>
					<label class="wbgam-convert-form__field">
						<span><?php esc_html_e( 'Amount to spend', 'wb-gamification' ); ?></span>
						<input type="number" min="1" required data-wb-gam-convert-amount placeholder="0">
					</label>
					<p class="wbgam-convert-form__preview" data-wb-gam-convert-preview aria-live="polite"></p>
				</div>
				<footer class="wb-gam-dialog__footer">
					<button type="button" class="wb-gam-btn wb-gam-btn--secondary" data-wb-gam-convert-close><?php esc_html_e( 'Cancel', 'wb-gamification' ); ?></button>
					<button type="submit" class="wb-gam-btn wb-gam-btn--primary" data-wb-gam-convert-submit><?php esc_html_e( 'Convert', 'wb-gamification' ); ?></button>
				</footer>
			</form>
		</dialog>
	<?php endif; ?>
</div>
<?php
BlockHooks::after( 'hub', $wb_gam_attrs );
