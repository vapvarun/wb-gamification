<?php
/**
 * Block: Redemption Store (Wbcom Block Quality Standard pilot).
 *
 * Phase C of the migration: drops the inline <style>/<script> emitted
 * by the legacy block, calls `WBGam\Blocks\CSS::add()` to register
 * per-instance scoped CSS, and emits `data-wp-*` directives for the
 * Interactivity API store wired up in `view.js`. The frontend
 * confirmation flow is in-DOM markup toggled via state - replacing
 * `window.confirm` per the Block Quality Standard.
 *
 * @package WB_Gamification
 * @since   2.0.0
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
use WBGam\Engine\BlockHooks;
use WBGam\Engine\PointsEngine;
use WBGam\Engine\RedemptionEngine;

$wb_gam_attrs    = is_array( $attributes ) ? $attributes : array();
$wb_gam_unique   = ! empty( $wb_gam_attrs['uniqueId'] )
	? sanitize_html_class( (string) $wb_gam_attrs['uniqueId'] )
	: substr( md5( wp_json_encode( $wb_gam_attrs ) ), 0, 8 );

$wb_gam_limit    = max( 0, (int) ( $wb_gam_attrs['limit'] ?? 0 ) );
$wb_gam_columns  = max( 1, min( 4, (int) ( $wb_gam_attrs['columns'] ?? 3 ) ) );
$wb_gam_balance  = ! empty( $wb_gam_attrs['showBalance'] );
$wb_gam_stock_on = ! isset( $wb_gam_attrs['showStock'] ) || ! empty( $wb_gam_attrs['showStock'] );
$wb_gam_btn_lbl  = isset( $wb_gam_attrs['buttonLabel'] ) && '' !== trim( (string) $wb_gam_attrs['buttonLabel'] )
	? (string) $wb_gam_attrs['buttonLabel']
	: __( 'Redeem', 'wb-gamification' );
$wb_gam_empty    = isset( $wb_gam_attrs['emptyMessage'] ) && '' !== trim( (string) $wb_gam_attrs['emptyMessage'] )
	? (string) $wb_gam_attrs['emptyMessage']
	: __( 'No rewards available yet. Check back soon!', 'wb-gamification' );

$wb_gam_items = RedemptionEngine::get_items();
if ( $wb_gam_limit > 0 ) {
	$wb_gam_items = array_slice( $wb_gam_items, 0, $wb_gam_limit );
}

/**
 * Filter the redemption-store items before render.
 *
 * @since 1.0.0
 *
 * @param array $items      Reward items {id, title, points_cost, point_type, stock, ...}.
 * @param array $attributes Block attributes (limit, pointType).
 */
$wb_gam_items = (array) apply_filters( 'wb_gam_block_redemption_store_data', $wb_gam_items, $wb_gam_attrs );

$wb_gam_user_id     = get_current_user_id();
$wb_gam_point_type  = (string) ( $wb_gam_attrs['pointType'] ?? '' );
$wb_gam_balance_pts = $wb_gam_user_id ? (int) PointsEngine::get_total( $wb_gam_user_id, $wb_gam_point_type ) : 0;

// Pre-fetch the currency label map so each reward can render its own
// point_type label without an N+1 query inside the loop. Each reward
// item carries a `point_type` field - the cost suffix matches that
// type so a "Coins" reward says "100 Coins" not "100 pts".
$wb_gam_pt_service = new \WBGam\Services\PointTypeService();

// The member's balance in every currency a reward here is priced in, the block's own first.
$wb_gam_balances = array();
if ( $wb_gam_user_id ) {
	$wb_gam_types = array_column( $wb_gam_items, 'point_type' );
	if ( '' !== $wb_gam_point_type || ! $wb_gam_types ) {
		array_unshift( $wb_gam_types, $wb_gam_point_type );
	}
	foreach ( array_unique( array_map( array( $wb_gam_pt_service, 'resolve' ), $wb_gam_types ) ) as $wb_gam_type ) {
		$wb_gam_balances[ $wb_gam_type ] = (int) PointsEngine::get_total( $wb_gam_user_id, $wb_gam_type );
	}
}

// A balance as the page shows it, in the header and in every question: view.js lowers each one after a
// redeem, and the name follows the amount, from the two forms passed on the element.
$wb_gam_live_balance = static function ( string $type ) use ( $wb_gam_balances, $wb_gam_pt_service ): string {
	$amount = $wb_gam_balances[ $type ] ?? 0;
	return '<span data-wb-gam-balance="' . esc_attr( $type ) . '" data-amount="' . esc_attr( (string) $amount ) . '">' . sprintf(
		/* translators: 1: an amount, e.g. "+10" or "250", 2: the site's name for points, e.g. "Points" or "Karma". */
		esc_html__( '%1$s %2$s', 'wb-gamification' ),
		'<span data-wb-gam-balance-text>' . esc_html( number_format_i18n( $amount ) ) . '</span>',
		'<span data-wb-gam-balance-unit data-one="' . esc_attr( $wb_gam_pt_service->name_for( 1, $type ) ) . '" data-many="' . esc_attr( $wb_gam_pt_service->name_for( 2, $type ) ) . '">' . esc_html( $wb_gam_pt_service->name_for( $amount, $type ) ) . '</span>'
	) . '</span>';
};

WB_Gam_Block_CSS::add( $wb_gam_unique, $wb_gam_attrs );

$wb_gam_visibility = WB_Gam_Block_CSS::get_visibility_classes( $wb_gam_attrs );
$wb_gam_extra_css  = array();

$wb_gam_inline_styles = array_filter(
	array(
		'accentColor'      => 'background',
		'accentHoverColor' => null, // Hover only - applied via inline rule below.
	),
	static fn ( $value ) => null !== $value
);

$wb_gam_inline_overrides = '';
if ( ! empty( $wb_gam_attrs['accentColor'] ) ) {
	$wb_gam_inline_overrides .= sprintf(
		'--wb-gam-redemption-accent: %s;',
		sanitize_text_field( (string) $wb_gam_attrs['accentColor'] )
	);
}
if ( ! empty( $wb_gam_attrs['accentHoverColor'] ) ) {
	$wb_gam_inline_overrides .= sprintf(
		'--wb-gam-redemption-accent-hover: %s;',
		sanitize_text_field( (string) $wb_gam_attrs['accentHoverColor'] )
	);
}
if ( ! empty( $wb_gam_attrs['buttonTextColor'] ) ) {
	// The Redeem button is the shared primary button, which reads --wb-gam-pop-accent-fg.
	$wb_gam_inline_overrides .= sprintf(
		'--wb-gam-redemption-text-on-accent: %1$s; --wb-gam-pop-accent-fg: %1$s;',
		sanitize_text_field( (string) $wb_gam_attrs['buttonTextColor'] )
	);
}
if ( ! empty( $wb_gam_attrs['cardBackground'] ) ) {
	$wb_gam_inline_overrides .= sprintf(
		'--wb-gam-redemption-card-bg: %s;',
		sanitize_text_field( (string) $wb_gam_attrs['cardBackground'] )
	);
}
if ( ! empty( $wb_gam_attrs['cardBorderColor'] ) ) {
	$wb_gam_inline_overrides .= sprintf(
		'--wb-gam-redemption-card-border: %s;',
		sanitize_text_field( (string) $wb_gam_attrs['cardBorderColor'] )
	);
}

$wb_gam_classes = array(
	'wb-gam-redemption',
	'wb-gam-block-' . $wb_gam_unique,
);
if ( '' !== $wb_gam_visibility ) {
	$wb_gam_classes[] = $wb_gam_visibility;
}

$wb_gam_wrapper_attrs = get_block_wrapper_attributes(
	array(
		'class'                      => implode( ' ', array_filter( $wb_gam_classes ) ),
		'data-columns'               => (string) $wb_gam_columns,
		'data-wp-interactive'        => 'wb-gamification/redemption',
		'data-wp-context'            => wp_json_encode(
			array(
				'rootBalance' => $wb_gam_balance_pts,
			)
		),
		'data-redemption-endpoint'   => esc_url_raw( rest_url( 'wb-gamification/v1/redemptions' ) ),
		'data-rest-nonce'            => $wb_gam_user_id ? wp_create_nonce( 'wp_rest' ) : '',
		'data-i18n-failed'           => __( 'Redemption failed.', 'wb-gamification' ),
		// Email is named only when this member will get one.
		'data-i18n-pending'          => \WBGam\Engine\TransactionalEmailEngine::is_enabled( 'redemption', $wb_gam_user_id )
			? __( 'Redeemed! Check your email or your account for next steps.', 'wb-gamification' )
			: __( 'Redeemed! The site team will arrange your reward.', 'wb-gamification' ),
		'data-i18n-network'          => __( 'Network error. Please try again.', 'wb-gamification' ),
		'data-i18n-missing-endpoint' => __( 'Redemption endpoint is unavailable.', 'wb-gamification' ),
		'style'                      => '' !== $wb_gam_inline_overrides ? $wb_gam_inline_overrides : null,
	)
);

wp_enqueue_style( 'wb-gam-tokens' );
wp_enqueue_style( 'wb-gam-popups' );

// The shared dialog utility: focus return, backdrop click, close buttons. The confirmation is a real
// <dialog> now, so the browser gives us ESC, the focus trap and the inert background.
wp_enqueue_script( 'wb-gam-dialog' );

// The shared REST client: same fetch + X-WP-Nonce shape this file's view.js used to hand-roll, plus
// the retry-once-on-expired-nonce path it didn't have. A viewScriptModule can't express this as a
// script-module import (window.wbGam.rest is a runtime global, not an ES import) so, same as
// wb-gam-dialog above, it is enqueued here explicitly rather than through Registrar's classic
// view_script_handles dependency injection.
wp_enqueue_script( 'wb-gam-rest' );

BlockHooks::before(
	'redemption-store',
	$wb_gam_attrs,
	array(
		'count'   => count( $wb_gam_items ),
		'balance' => $wb_gam_balance_pts,
	)
);
?>
<div <?php echo $wb_gam_wrapper_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes returns escaped output. ?>>
	<div class="wb-gam-redemption__header">
		<h3 class="wb-gam-redemption__title"><?php esc_html_e( 'Redemption store', 'wb-gamification' ); ?></h3>
		<?php if ( $wb_gam_balance && $wb_gam_user_id ) : ?>
			<?php foreach ( array_keys( $wb_gam_balances ) as $wb_gam_type ) : ?>
			<span class="wb-gam-redemption__balance">
				<?php
				printf(
					/* translators: %s: the member's balance, e.g. "297 Points". */
					esc_html__( 'Balance: %s', 'wb-gamification' ),
					$wb_gam_live_balance( (string) $wb_gam_type ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the closure.
				);
				?>
			</span>
			<?php endforeach; ?>
		<?php endif; ?>
	</div>

	<?php if ( empty( $wb_gam_items ) ) : ?>
		<?php
		echo \WBGam\Blocks\EmptyState::body( 'redemption', $wb_gam_empty ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in EmptyState.
		?>
	<?php else : ?>
		<ul class="wb-gam-redemption__grid" role="list">
			<?php
			foreach ( $wb_gam_items as $wb_gam_item ) :
				$wb_gam_cost           = (int) ( $wb_gam_item['points_cost'] ?? 0 );
				$wb_gam_stock          = $wb_gam_item['stock'] ?? null;
				// Stock semantics (matches RedemptionEngine + admin UI): NULL or 0 = unlimited; positive int = finite.
				// NULL = unlimited, 0 = sold out. Treating 0 as unlimited here is what
				// let a sold-out reward keep advertising itself as available.
				$wb_gam_is_unlimited   = ( null === $wb_gam_stock );
				$wb_gam_out_of_stock   = ( ! $wb_gam_is_unlimited && (int) $wb_gam_stock <= 0 );
				$wb_gam_item_type      = $wb_gam_pt_service->resolve( (string) ( $wb_gam_item['point_type'] ?? '' ) );
				$wb_gam_item_balance   = $wb_gam_balances[ $wb_gam_item_type ] ?? 0;
				$wb_gam_insufficient   = $wb_gam_user_id && $wb_gam_item_balance < $wb_gam_cost;
				$wb_gam_missing_points = max( 0, $wb_gam_cost - $wb_gam_item_balance );
				$wb_gam_card_context   = wp_json_encode(
					array(
						'itemId'         => (int) ( $wb_gam_item['id'] ?? 0 ),
						'cost'           => $wb_gam_cost,
						'pointType'      => $wb_gam_item_type,
						'confirming'     => false,
						'loading'        => false,
						'redeemed'       => false,
						'soldOut'        => false,
						'errorMessage'   => '',
						'successMessage' => '',
						'couponCode'     => '',
					)
				);
				?>
				<li class="wb-gam-redemption__card"
					data-item-id="<?php echo esc_attr( (string) (int) ( $wb_gam_item['id'] ?? 0 ) ); ?>"
					data-wp-context="<?php echo esc_attr( $wb_gam_card_context ); ?>"
				>
					<h4 class="wb-gam-redemption__name"><?php echo esc_html( (string) ( $wb_gam_item['title'] ?? '' ) ); ?></h4>

					<?php if ( ! empty( $wb_gam_item['description'] ) ) : ?>
						<p class="wb-gam-redemption__desc"><?php echo esc_html( (string) $wb_gam_item['description'] ); ?></p>
					<?php endif; ?>

					<div class="wb-gam-redemption__meta">
						<span class="wb-gam-redemption__cost">
							<?php echo esc_html( number_format_i18n( $wb_gam_cost ) ); ?>
							<small class="wb-gam-redemption__cost-unit"><?php echo esc_html( $wb_gam_pt_service->name_for( $wb_gam_cost, $wb_gam_item_type ) ); ?></small>
						</span>
						<?php if ( $wb_gam_stock_on && ! $wb_gam_is_unlimited ) : ?>
							<span class="wb-gam-redemption__stock<?php echo $wb_gam_out_of_stock ? ' is-out' : ''; ?>">
								<?php
								if ( $wb_gam_out_of_stock ) {
									esc_html_e( 'Out of stock', 'wb-gamification' );
								} else {
									/* translators: %d: remaining stock */
									printf( esc_html__( '%d left', 'wb-gamification' ), (int) $wb_gam_stock );
								}
								?>
							</span>
						<?php endif; ?>
					</div>

					<div class="wb-gam-redemption__action">
						<?php if ( ! $wb_gam_user_id ) : ?>
							<a class="wb-gam-btn wb-gam-btn--secondary wb-gam-redemption__login" href="<?php echo esc_url( wp_login_url( get_permalink() ) ); ?>">
								<?php esc_html_e( 'Log in to redeem', 'wb-gamification' ); ?>
							</a>
						<?php elseif ( $wb_gam_out_of_stock ) : ?>
							<button type="button" class="wb-gam-btn wb-gam-btn--primary wb-gam-redemption__btn" disabled>
								<?php esc_html_e( 'Out of stock', 'wb-gamification' ); ?>
							</button>
						<?php elseif ( $wb_gam_insufficient ) : ?>
							<button type="button" class="wb-gam-btn wb-gam-btn--primary wb-gam-redemption__btn" disabled>
								<?php
								printf(
									/* translators: %s: the amount still needed, e.g. "5 Points". */
									esc_html__( 'Need %s more', 'wb-gamification' ),
									esc_html( $wb_gam_pt_service->format( $wb_gam_missing_points, $wb_gam_item_type ) )
								);
								?>
							</button>
						<?php else : ?>
							<button type="button"
								class="wb-gam-btn wb-gam-btn--primary wb-gam-redemption__btn"
								data-wp-on--click="actions.requestRedeem"
								data-wp-bind--hidden="context.confirming"
								data-wp-bind--disabled="state.isBlocked"
								data-wp-class--is-loading="context.loading"
								aria-label="<?php
									/* translators: 1: reward name, 2: its cost, e.g. "50 Points". */
									echo esc_attr( sprintf( __( 'Redeem %1$s for %2$s', 'wb-gamification' ), (string) ( $wb_gam_item['title'] ?? '' ), $wb_gam_pt_service->format( $wb_gam_cost, $wb_gam_item_type ) ) );
								?>">
								<span data-wp-bind--hidden="context.redeemed"><?php echo esc_html( $wb_gam_btn_lbl ); ?></span>
								<span data-wp-bind--hidden="!context.redeemed" hidden><?php esc_html_e( 'Redeemed', 'wb-gamification' ); ?></span>
							</button>

							<?php
							/*
							 * A REAL dialog, not a div wearing a dialog's clothes.
							 *
							 * This was `role="dialog" aria-modal="false"` on a hidden <div>: it told a screen
							 * reader it was a dialog while trapping nothing, and - the part that actually hurt -
							 * it never moved FOCUS. A keyboard user pressed "Redeem", a confirmation appeared
							 * somewhere below, and their focus stayed on the button they had just pressed. As far
							 * as they could tell, nothing had happened.
							 *
							 * <dialog>.showModal() gives the focus trap, the ESC key and the inert background for
							 * free. Rolling our own would be more code AND worse than what the browser ships.
							 */
							?>
							<dialog class="wb-gam-dialog"
								data-wb-gam-dialog
								id="wb-gam-redemption-dialog-<?php echo esc_attr( (string) (int) ( $wb_gam_item['id'] ?? 0 ) ); ?>"
								aria-labelledby="wb-gam-redemption-confirm-<?php echo esc_attr( (string) (int) ( $wb_gam_item['id'] ?? 0 ) ); ?>"
								aria-describedby="wb-gam-redemption-confirm-body-<?php echo esc_attr( (string) (int) ( $wb_gam_item['id'] ?? 0 ) ); ?>"
							>
								<div class="wb-gam-dialog__header">
									<h3 id="wb-gam-redemption-confirm-<?php echo esc_attr( (string) (int) ( $wb_gam_item['id'] ?? 0 ) ); ?>" class="wb-gam-dialog__title">
										<?php
										printf(
											/* translators: %s: the reward name. */
											esc_html__( 'Redeem %s?', 'wb-gamification' ),
											esc_html( (string) ( $wb_gam_item['title'] ?? '' ) )
										);
										?>
									</h3>
									<button type="button" class="wb-gam-close" data-wp-on--click="actions.cancelRedeem" aria-label="<?php esc_attr_e( 'Close', 'wb-gamification' ); ?>">
										<i class="icon-x" aria-hidden="true"></i>
									</button>
								</div>
								<div class="wb-gam-dialog__body" id="wb-gam-redemption-confirm-body-<?php echo esc_attr( (string) (int) ( $wb_gam_item['id'] ?? 0 ) ); ?>">
									<p>
									<?php
									printf(
										/* translators: 1: the cost, e.g. "50 Points". 2: the member's balance, e.g. "297 Points". */
										esc_html__( '%1$s will be deducted. You have %2$s.', 'wb-gamification' ),
										esc_html( $wb_gam_pt_service->format( $wb_gam_cost, $wb_gam_item_type ) ),
										$wb_gam_live_balance( $wb_gam_item_type ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the closure.
									);
									?>
									</p>
								</div>
								<div class="wb-gam-dialog__footer">
									<button type="button"
										class="wb-gam-btn wb-gam-btn--secondary"
										data-wp-on--click="actions.cancelRedeem"
									>
										<?php esc_html_e( 'Cancel', 'wb-gamification' ); ?>
									</button>
									<button type="button"
										class="wb-gam-btn wb-gam-btn--primary"
										autofocus
										data-wp-on--click="actions.confirmRedeem"
									>
										<?php esc_html_e( 'Redeem', 'wb-gamification' ); ?>
									</button>
								</div>
							</dialog>
						<?php endif; ?>
					</div>

					<div class="wb-gam-banner wb-gam-banner--danger wb-gam-redemption__result is-error"
						role="alert"
						data-wp-bind--hidden="!state.hasError"
						hidden
					>
						<span class="wb-gam-disc wb-gam-disc--danger wb-gam-disc--sm" aria-hidden="true"><i class="icon-circle-alert"></i></span>
						<span class="wb-gam-banner__text" data-wp-text="context.errorMessage"></span>
						<button type="button"
							class="wb-gam-banner__action"
							data-wp-on--click="actions.dismissResult"
						>
							<?php esc_html_e( 'Dismiss', 'wb-gamification' ); ?>
						</button>
					</div>

					<div class="wb-gam-banner wb-gam-banner--success wb-gam-redemption__result is-success"
						role="status"
						data-wp-bind--hidden="!state.hasSuccess"
						hidden
					>
						<span class="wb-gam-disc wb-gam-disc--success wb-gam-disc--sm" aria-hidden="true"><i class="icon-check"></i></span>
						<span class="wb-gam-banner__text">
							<span data-wp-bind--hidden="!context.couponCode" hidden>
								<?php esc_html_e( 'Redeemed! Your code:', 'wb-gamification' ); ?>
								<code class="wb-gam-redemption__result-code" data-wp-text="context.couponCode"></code>
							</span>
							<span data-wp-bind--hidden="context.couponCode" data-wp-text="context.successMessage"></span>
						</span>
					</div>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</div>
<?php
BlockHooks::after(
	'redemption-store',
	$wb_gam_attrs,
	array(
		'count'   => count( $wb_gam_items ),
		'balance' => $wb_gam_balance_pts,
	)
);
