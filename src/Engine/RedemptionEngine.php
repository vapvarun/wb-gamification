<?php
/**
 * Points Redemption Engine
 *
 * Allows members to spend earned points on defined reward items.
 * Smile.io / loyalty program model - integrates with WooCommerce coupons
 * when WooCommerce is active, falls back to custom reward items otherwise.
 *
 * Reward types:
 *   discount_pct   - % off WooCommerce order (requires WooCommerce)
 *   discount_fixed - Fixed amount off WooCommerce order (requires WooCommerce)
 *   free_shipping  - Free-shipping WooCommerce coupon (requires WooCommerce)
 *   free_product   - 100%-off coupon scoped to a specific product (requires WooCommerce)
 *   wbcom_credits  - Top up balance in a Wbcom Credits SDK slug
 *                    (requires the wbcom-credits-sdk to be loaded by another plugin)
 *   custom         - Admin-defined reward, fulfillment handled via hook
 *
 * Reward config (JSON in reward_config column) per type:
 *   discount_pct/discount_fixed: { "amount": 10 }
 *   free_product:                { "product_id": 42 }
 *   wbcom_credits:               { "slug": "mp", "amount": 100 }
 *   free_shipping / custom:      {}
 *
 * Flow:
 *   1. Admin defines reward items in wp_gam_redemption_items via admin UI
 *      or POST /redemptions/items (admin only).
 *   2. Member redeems: POST /redemptions with { item_id }.
 *   3. Engine validates member has sufficient points, deducts them,
 *      creates a redemption record, dispatches per-type fulfillment.
 *   4. WooCommerce types create a coupon; wbcom_credits tops up an SDK ledger;
 *      custom defers to the wb_gam_points_redeemed action.
 *
 * @package WB_Gamification
 * @since   0.1.0
 */

namespace WBGam\Engine;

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
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

/**
 * Allows members to spend earned points on defined reward items.
 *
 * @package WB_Gamification
 */
final class RedemptionEngine {

	/**
	 * Side-channel used by the closure passed to Transaction::run() to
	 * communicate the specific failure reason back to the public redeem()
	 * method. Transaction::run can only signal "pass/fail" via its return
	 * value (truthy/false), so a small static carrier translates the
	 * closure's internal failure mode into the public error code the
	 * controller maps to a REST error.
	 *
	 * Set inside the closure; consumed + cleared after Transaction::run
	 * returns. Never inspect across requests.
	 *
	 * @var string|null
	 */
	private static ?string $last_failure_reason = null;

	/**
	 * Map an internal failure-reason slug to a localised error message.
	 *
	 * @param string   $reason       Failure reason - one of
	 *                               `insufficient` | `out_of_stock` |
	 *                               `ledger_write_failed` | `record_write_failed` |
	 *                               `redemption_failed`.
	 * @param int      $cost         Reward cost in points (for the insufficient message).
	 * @param int|null $balance_hint Current user balance (for the insufficient message).
	 * @param string   $type         Point type the reward is priced in.
	 * @return string                Translated error string for the API response.
	 */
	private static function error_message_for( string $reason, int $cost, ?int $balance_hint, string $type ): string {
		switch ( $reason ) {
			case 'insufficient':
				$point_types = new \WBGam\Services\PointTypeService();
				return sprintf(
					/* translators: 1: the cost, e.g. "50 Points". 2: the member's balance, e.g. "25 Points". */
					__( 'This reward costs %1$s and you have %2$s.', 'wb-gamification' ),
					$point_types->format( $cost, $type ),
					$point_types->format( (int) $balance_hint, $type )
				);
			case 'out_of_stock':
				return __( 'This reward is out of stock.', 'wb-gamification' );
			case 'ledger_write_failed':
				return __( 'Could not record the redemption. Please try again - your points have not been deducted.', 'wb-gamification' );
			case 'record_write_failed':
				return __( 'Redemption could not be saved. Please try again - your points have not been deducted.', 'wb-gamification' );
			case 'fulfillment_failed':
				return __( 'This reward could not be delivered, so your points have been refunded. Please try again later.', 'wb-gamification' );
			default:
				return __( 'Redemption failed. Please try again.', 'wb-gamification' );
		}
	}


	// ── Public API ───────────────────────────────────────────────────────────

	/**
	 * Get all active redemption items.
	 *
	 * @return array<int, array>
	 */
	public static function get_items(): array {
		global $wpdb;

		return $wpdb->get_results(
			"SELECT id, title, description, points_cost, point_type, reward_type, reward_config, stock, is_active
			   FROM {$wpdb->prefix}wb_gam_redemption_items
			  WHERE is_active = 1
			  ORDER BY points_cost ASC",
			ARRAY_A
		) ?: array();
	}

	/**
	 * Get a single redemption item by ID.
	 *
	 * @param int $item_id Redemption item ID.
	 * @return array|null Item data array or null if not found.
	 */
	public static function get_item( int $item_id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, title, description, points_cost, point_type, reward_type, reward_config, stock, is_active
				   FROM {$wpdb->prefix}wb_gam_redemption_items WHERE id = %d",
				$item_id
			),
			ARRAY_A
		);

		return $row ?: null;
	}

	/**
	 * Redeem an item for a user.
	 *
	 * @param int $user_id  User redeeming.
	 * @param int $item_id  Redemption item ID.
	 * @return array{ success: bool, redemption_id: int|null, coupon_code: string|null, error: string|null }
	 */
	public static function redeem( int $user_id, int $item_id ): array {
		global $wpdb;

		$item = self::get_item( $item_id );

		if ( ! $item ) {
			return array(
				'success'       => false,
				'reason'        => 'not_found',
				'error'         => __( 'Reward item not found.', 'wb-gamification' ),
				'redemption_id' => null,
				'coupon_code'   => null,
			);
		}

		if ( ! $item['is_active'] ) {
			return array(
				'success'       => false,
				'reason'        => 'inactive',
				'error'         => __( 'This reward is not currently active.', 'wb-gamification' ),
				'redemption_id' => null,
				'coupon_code'   => null,
			);
		}

		$cost = (int) $item['points_cost'];
		$type = ( new \WBGam\Services\PointTypeService() )->resolve( (string) ( $item['point_type'] ?? '' ) );

		// Stock semantics - NULL means unlimited. 0 means SOLD OUT. Any positive
		// value is finite stock, decremented atomically on each redemption.
		//
		// This used to read "NULL *or 0* means unlimited", and that collided with
		// the decrement below, which walks finite stock down to exactly 0. So a
		// reward with stock=1 sold its one unit, landed on 0, and from that moment
		// was indistinguishable from "unlimited" - it could be redeemed forever. An
		// owner offering a single laptop gave away laptops without limit. The two
		// states genuinely are different and now have different representations.
		//
		// Existing rows that meant "unlimited" as 0 are migrated to NULL by
		// DbUpgrader::ensure_redemption_stock_null_unlimited(), so nothing an owner
		// currently sees as unlimited stops working.
		$enforced_stock = isset( $item['stock'] ) && null !== $item['stock'] ? (int) $item['stock'] : null;

		if ( null !== $enforced_stock && $enforced_stock <= 0 ) {
			return array(
				'success'       => false,
				'reason'        => 'out_of_stock',
				'error'         => self::error_message_for( 'out_of_stock', $cost, null, $type ),
				'redemption_id' => null,
				'coupon_code'   => null,
			);
		}

		// Build the canonical redemption event up-front so PointsEngine::debit
		// can audit-log it, and the redemption record can later reference the
		// same event_id (the prior implementation generated the event inside
		// debit() then dropped the reference - events and redemptions were
		// disconnected on the analytics side).
		$event = new Event(
			array(
				'action_id' => 'points_redeemed',
				'user_id'   => $user_id,
				'metadata'  => array(
					'item_id'     => $item_id,
					'points_cost' => -$cost,
					'point_type'  => $type,
				),
			)
		);

		// ── Single atomic transaction: debit + stock decrement + record ──────
		// PRE-REFACTOR (commit f877744): debit ran in a transaction that
		// committed BEFORE the redemption row INSERT. A crash between COMMIT
		// and the INSERT would burn the user's points with no audit record
		// of what they bought. The refactor wraps all three writes in a
		// single Transaction::run frame so either everything commits or
		// nothing does. The audit-log invariant (every wb_gam_points row
		// has a matching wb_gam_events row) also now holds for debit, since
		// PointsEngine::debit goes through the unified Engine::persist_event
		// → PointsEngine::insert_point_row path.
		$redemption_id = Transaction::run(
			function () use ( $user_id, $item_id, $cost, $type, $event, $enforced_stock ) {
				global $wpdb;

				// Step 1 - debit (FOR UPDATE balance lock, audit-logged).
				$debit = PointsEngine::debit( $user_id, $cost, 'redemption', $event, $type, true );
				if ( ! $debit['success'] ) {
					self::$last_failure_reason = ( 'insufficient_balance' === ( $debit['reason'] ?? '' ) )
						? 'insufficient'
						: 'ledger_write_failed';
					return false;
				}

				// Step 2 - atomic stock decrement when stock is finite (NULL = unlimited).
				//
				// The `stock > 0` predicate is what makes this safe under concurrency:
				// the check above ran outside this transaction, so two members can both
				// pass it for the last remaining unit. Only one UPDATE can match, the
				// loser gets 0 affected rows and rolls the whole redemption back - the
				// debit included. Stock cannot go negative and points are never burned
				// on a failed redemption.
				if ( null !== $enforced_stock ) {
					$decremented = $wpdb->query(
						$wpdb->prepare(
							"UPDATE {$wpdb->prefix}wb_gam_redemption_items SET stock = stock - 1 WHERE id = %d AND stock > 0",
							$item_id
						)
					);
					if ( ! $decremented ) {
						self::$last_failure_reason = 'out_of_stock';
						return false;
					}
				}

				// Step 3 - record the redemption inside the same transaction.
				// Rolled back together with the debit if the record write fails.
				//
				// created_at is written explicitly, in UTC, and NOT left to the column's
				// DEFAULT CURRENT_TIMESTAMP. The default is filled by MySQL, which stamps it
				// in the DATABASE SERVER's timezone -- a third clock, owned by neither the
				// site nor PHP, that no WordPress setting can influence. Every reader here
				// (the my-rewards shortcode, the REST payload, the admin log) parses the value
				// in PHP's UTC frame, so on any host whose MySQL is not on UTC the whole column
				// was skewed by that host's offset. Measured on a MySQL running IST: a reward
				// redeemed one second ago was shown to the member as "6 hours ago" (+19800s),
				// on a site whose own timezone was set to UTC. The site's timezone was never
				// the variable, which is why it survived a release.
				$inserted = $wpdb->insert(
					$wpdb->prefix . 'wb_gam_redemptions',
					array(
						'user_id'     => $user_id,
						'item_id'     => $item_id,
						'points_cost' => $cost,
						'status'      => 'pending',
						'created_at'  => current_time( 'mysql', true ),
					),
					array( '%d', '%d', '%d', '%s', '%s' )
				);
				if ( ! $inserted ) {
					self::$last_failure_reason = 'record_write_failed';
					return false;
				}

				return (int) $wpdb->insert_id;
			}
		);

		// Translate transaction-level failure into the documented public shape.
		if ( false === $redemption_id || null === $redemption_id ) {
			$reason                    = self::$last_failure_reason ?: 'redemption_failed';
			self::$last_failure_reason = null;
			$balance_hint              = ( 'insufficient' === $reason )
				? PointsEngine::get_total( $user_id, $type )
				: null;
			return array(
				'success'       => false,
				'reason'        => $reason,
				'error'         => self::error_message_for( $reason, $cost, $balance_hint, $type ),
				'redemption_id' => null,
				'coupon_code'   => null,
			);
		}

		// Fulfillment (runs AFTER the debit + stock decrement have committed above).
		$coupon_code        = null;
		$config             = json_decode( $item['reward_config'] ?? '{}', true ) ?: array();
		$fulfillment_failed = false;

		$woo_types = array( 'discount_pct', 'discount_fixed', 'free_shipping', 'free_product' );

		if ( in_array( $item['reward_type'], $woo_types, true ) ) {
			$coupon_code        = self::create_woo_coupon( $user_id, $item, $config, $redemption_id );
			$fulfillment_failed = ! $coupon_code;
			$wpdb->update(
				$wpdb->prefix . 'wb_gam_redemptions',
				array(
					'status'      => $coupon_code ? 'fulfilled' : 'failed',
					'coupon_code' => $coupon_code,
				),
				array( 'id' => $redemption_id )
			);
		} elseif ( 'wbcom_credits' === $item['reward_type'] ) {
			$ok                 = self::topup_wbcom_credits( $user_id, $item, $config );
			$fulfillment_failed = ! $ok;
			$wpdb->update(
				$wpdb->prefix . 'wb_gam_redemptions',
				array( 'status' => $ok ? 'fulfilled' : 'failed' ),
				array( 'id' => $redemption_id )
			);
		} else {
			// Custom - fire hook for third-party fulfillment.
			$wpdb->update( $wpdb->prefix . 'wb_gam_redemptions', array( 'status' => 'pending_fulfillment' ), array( 'id' => $redemption_id ) );
		}

		// Fulfillment failed AFTER points + stock were already committed. Reverse
		// both so the member is never charged for a reward they did not receive,
		// and report the failure honestly - the old code left the points spent, the
		// stock decremented, and still returned success:true with coupon_code:null.
		if ( $fulfillment_failed ) {
			// Reverse the debit + stock through the shared refund path (credits the
			// points back, restores stock, marks the row 'refunded') so the member
			// is never charged for a reward they did not receive.
			self::refund( $redemption_id, 'fulfillment_failed' );

			return array(
				'success'       => false,
				'reason'        => 'fulfillment_failed',
				'error'         => self::error_message_for( 'fulfillment_failed', $cost, null, $type ),
				'redemption_id' => $redemption_id,
				'coupon_code'   => null,
			);
		}

		// PointsEngine::debit (called above) already busts the per-type total
		// cache, so no follow-up cache_delete is needed here.

		/**
		 * Fires after a redemption is created.
		 *
		 * @param int    $redemption_id Redemption record ID.
		 * @param int    $user_id       User who redeemed.
		 * @param array  $item          Reward item data.
		 * @param string|null $coupon_code WooCommerce coupon code, or null.
		 */
		do_action( 'wb_gam_points_redeemed', $redemption_id, $user_id, $item, $coupon_code );

		return array(
			'success'       => true,
			'redemption_id' => $redemption_id,
			'coupon_code'   => $coupon_code,
			'error'         => null,
		);
	}

	/**
	 * Whether a redemption still waits for the owner to hand the reward over.
	 *
	 * @param int $redemption_id Redemption record ID.
	 * @return bool
	 */
	public static function awaits_fulfillment( int $redemption_id ): bool {
		global $wpdb;
		return 'pending_fulfillment' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}wb_gam_redemptions WHERE id = %d", $redemption_id ) );
	}

	/**
	 * The name of the reward behind a redemption, '' when the reward was deleted.
	 *
	 * @since 1.7.4
	 *
	 * @param int $redemption_id Redemption ID.
	 * @return string
	 */
	public static function reward_title( int $redemption_id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT i.title FROM {$wpdb->prefix}wb_gam_redemptions r JOIN {$wpdb->prefix}wb_gam_redemption_items i ON i.id = r.item_id WHERE r.id = %d", $redemption_id ) );
	}

	/**
	 * Refund a redemption: credit the points back, restore stock, mark it
	 * 'refunded'. Idempotent - a redemption already refunded is a no-op success.
	 *
	 * Shared by redeem()'s fulfillment-failure path and the owner/REST refund
	 * action, so an owner can undo a mistaken, unfulfillable, or returned reward
	 * and the member always gets their points back through one audited path.
	 *
	 * @param int    $redemption_id Redemption to refund.
	 * @param string $note          Optional audit note (e.g. 'fulfillment_failed').
	 * @return array{success:bool,reason?:string,redemption_id:int}
	 */
	public static function refund( int $redemption_id, string $note = '' ): array {
		global $wpdb;
		$reds = $wpdb->prefix . 'wb_gam_redemptions';

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT user_id, item_id, points_cost, status, created_at FROM {$reds} WHERE id = %d", $redemption_id ), ARRAY_A );
		if ( ! $row ) {
			return array(
				'success'       => false,
				'reason'        => 'not_found',
				'redemption_id' => $redemption_id,
			);
		}
		// Idempotent: never double-refund. The status moves first, and only one of two requests at the same moment moves it.
		$claimed = 'refunded' !== $row['status'] && $wpdb->update(
			$reds,
			array( 'status' => 'refunded' ),
			array(
				'id'     => $redemption_id,
				'status' => $row['status'],
			)
		);
		if ( ! $claimed ) {
			return array(
				'success'       => true,
				'reason'        => 'already_refunded',
				'redemption_id' => $redemption_id,
			);
		}

		$user_id = (int) $row['user_id'];
		$item_id = (int) $row['item_id'];
		$cost    = (int) $row['points_cost'];
		$item    = self::get_item( $item_id );

		// The balance it was paid from: the reward may have another type of points by now, or be gone.
		$paid = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT point_type FROM {$wpdb->prefix}wb_gam_points WHERE user_id = %d AND is_spend = 1 AND points = %d AND created_at <= %s ORDER BY created_at DESC, id DESC LIMIT 1",
				$user_id,
				-$cost,
				$row['created_at']
			)
		);
		$type = ( new \WBGam\Services\PointTypeService() )->resolve( (string) ( $paid ?: ( $item['point_type'] ?? '' ) ) );

		// Credit the points back ($force = true: a reversal must bypass the
		// earning-exclusion that award() enforces). A deleted member has no balance to pay into.
		// A refund reverses a spend: back to the balance, while earned (level, rank) never moved.
		if ( $cost > 0 && get_userdata( $user_id ) && ! PointsEngine::award( $user_id, 'redemption_refund', $cost, $redemption_id, $type ?: null, true, true ) ) {
			$wpdb->update( $reds, array( 'status' => $row['status'] ), array( 'id' => $redemption_id ) );
			return array(
				'success'       => false,
				'reason'        => 'refund_failed',
				'redemption_id' => $redemption_id,
			);
		}

		// Restore the unit only when the item still exists with finite stock
		// (NULL stock = unlimited; a deleted item cannot take the unit back).
		if ( $item && isset( $item['stock'] ) && null !== $item['stock'] ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}wb_gam_redemption_items SET stock = stock + 1 WHERE id = %d",
					$item_id
				)
			);
		}

		/**
		 * Fires after a redemption is refunded (points credited back, stock restored).
		 *
		 * @param int    $redemption_id Redemption ID.
		 * @param int    $user_id       Member refunded.
		 * @param int    $cost          Points credited back.
		 * @param string $note          Audit note.
		 */
		do_action( 'wb_gam_redemption_refunded', $redemption_id, $user_id, $cost, $note );

		return array(
			'success'       => true,
			'redemption_id' => $redemption_id,
		);
	}

	/**
	 * Mark a custom / physical redemption as fulfilled - the owner has delivered
	 * the reward. Only transitions from pending / pending_fulfillment; idempotent
	 * for an already-fulfilled row.
	 *
	 * @param int $redemption_id Redemption to fulfil.
	 * @return array{success:bool,reason?:string,redemption_id:int}
	 */
	public static function fulfill( int $redemption_id ): array {
		global $wpdb;
		$reds = $wpdb->prefix . 'wb_gam_redemptions';

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT user_id, status FROM {$reds} WHERE id = %d", $redemption_id ), ARRAY_A );
		if ( ! $row ) {
			return array(
				'success'       => false,
				'reason'        => 'not_found',
				'redemption_id' => $redemption_id,
			);
		}
		if ( 'fulfilled' === $row['status'] ) {
			return array(
				'success'       => true,
				'reason'        => 'already_fulfilled',
				'redemption_id' => $redemption_id,
			);
		}
		if ( ! in_array( $row['status'], array( 'pending', 'pending_fulfillment' ), true ) ) {
			return array(
				'success'       => false,
				'reason'        => 'not_fulfillable',
				'redemption_id' => $redemption_id,
			);
		}

		// Only from the status read above: a refund at the same moment wins.
		$fulfilled = $wpdb->update(
			$reds,
			array( 'status' => 'fulfilled' ),
			array(
				'id'     => $redemption_id,
				'status' => $row['status'],
			)
		);
		if ( ! $fulfilled ) {
			return array(
				'success'       => false,
				'reason'        => 'not_fulfillable',
				'redemption_id' => $redemption_id,
			);
		}

		/**
		 * Fires after an owner marks a redemption fulfilled.
		 *
		 * @param int $redemption_id Redemption ID.
		 * @param int $user_id       Member who redeemed.
		 */
		do_action( 'wb_gam_redemption_fulfilled', $redemption_id, (int) $row['user_id'] );

		return array(
			'success'       => true,
			'redemption_id' => $redemption_id,
		);
	}

	// ── WooCommerce coupon creation ──────────────────────────────────────────

	/**
	 * Create a WooCommerce coupon code for a discount reward.
	 *
	 * @param int   $user_id       User redeeming the reward.
	 * @param array $item          Redemption item data.
	 * @param array $config        Decoded reward_config JSON.
	 * @param int   $redemption_id Redemption record ID used to seed the coupon code.
	 * @return string|null Generated coupon code or null on failure.
	 */
	private static function create_woo_coupon( int $user_id, array $item, array $config, int $redemption_id ): ?string {
		if ( ! class_exists( '\WC_Coupon' ) ) {
			return null;
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return null;
		}

		$code   = strtoupper( 'WBG-' . substr( md5( $redemption_id . $user_id . microtime( true ) ), 0, 8 ) );
		$type   = $item['reward_type'];
		$amount = (float) ( $config['amount'] ?? 10 );

		$coupon = new \WC_Coupon();
		$coupon->set_code( $code );

		switch ( $type ) {
			case 'discount_pct':
				$coupon->set_discount_type( 'percent' );
				$coupon->set_amount( $amount );
				break;
			case 'discount_fixed':
				$coupon->set_discount_type( 'fixed_cart' );
				$coupon->set_amount( $amount );
				break;
			case 'free_shipping':
				$coupon->set_discount_type( 'percent' );
				$coupon->set_amount( 0 );
				$coupon->set_free_shipping( true );
				break;
			case 'free_product':
				$product_id = (int) ( $config['product_id'] ?? 0 );
				if ( $product_id <= 0 ) {
					Log::warning( 'redemption: free_product missing product_id', array( 'item_id' => $item['id'] ?? 0 ) );
					return null;
				}
				$coupon->set_discount_type( 'percent' );
				$coupon->set_amount( 100 );
				$coupon->set_product_ids( array( $product_id ) );
				break;
			default:
				return null;
		}

		$coupon->set_usage_limit( 1 );
		$coupon->set_usage_limit_per_user( 1 );
		$coupon->set_email_restrictions( array( $user->user_email ) );
		$coupon->set_individual_use( true );
		$coupon->set_date_expires( strtotime( '+30 days' ) );
		// A note for the shop admin who reads it on the coupon, not for the member who redeemed.
		$coupon->set_description(
			RecipientLocale::run_in_site(
				static fn(): string => sprintf(
					/* translators: %s: reward title. */
					__( 'Redeemed via WB Gamification - %s', 'wb-gamification' ),
					$item['title']
				)
			)
		);
		$coupon->save();

		return $code;
	}

	/**
	 * Top up a Wbcom Credits SDK ledger when the reward type is `wbcom_credits`.
	 *
	 * Uses the SDK's static API; safe no-op if the SDK is not loaded on this
	 * install (e.g. the issuing plugin was deactivated). Logs the failure so
	 * the admin can see why the redemption sits as `failed`.
	 *
	 * @param int   $user_id User receiving the credits.
	 * @param array $item    Reward item row.
	 * @param array $config  Decoded reward_config: { slug: string, amount: int }.
	 * @return bool True on successful topup.
	 */
	private static function topup_wbcom_credits( int $user_id, array $item, array $config ): bool {
		if ( ! class_exists( '\Wbcom\Credits\Credits' ) ) {
			Log::warning(
				'redemption: wbcom_credits reward attempted but SDK not loaded',
				array( 'item_id' => $item['id'] ?? 0 )
			);
			return false;
		}

		$slug   = isset( $config['slug'] ) ? sanitize_key( (string) $config['slug'] ) : '';
		$amount = isset( $config['amount'] ) ? (int) $config['amount'] : 0;

		if ( '' === $slug || $amount <= 0 ) {
			Log::warning(
				'redemption: wbcom_credits reward has invalid config',
				array(
					'item_id' => $item['id'] ?? 0,
					'slug'    => $slug,
					'amount'  => $amount,
				)
			);
			return false;
		}

		/* translators: %s: reward name. */
		$note   = sprintf( __( 'WB Gamification redemption - %s', 'wb-gamification' ), $item['title'] );
		$result = \Wbcom\Credits\Credits::topup( $slug, $user_id, $amount, $note );

		if ( false === $result ) {
			Log::error(
				'redemption: wbcom_credits topup returned false',
				array(
					'user_id' => $user_id,
					'slug'    => $slug,
					'amount'  => $amount,
				)
			);
			return false;
		}

		return true;
	}

	// ── User redemption history ──────────────────────────────────────────────

	/**
	 * Every member's redemptions, newest first, one page at a time, optionally by status.
	 *
	 * The fulfilment queue for the admin log and for GET /redemptions (apps and integrations that
	 * fulfil rewards). Paged on the primary key; `status` uses idx_status_id.
	 *
	 * @param string $status   '' for all, or pending|pending_fulfillment|fulfilled|refunded.
	 * @param int    $page     1-based page.
	 * @param int    $per_page Rows per page (1-100).
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public static function list_redemptions( string $status = '', int $page = 1, int $per_page = 20 ): array {
		global $wpdb;
		$per_page = max( 1, min( 100, $per_page ) );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		$where    = '' === $status ? '1=1' : $wpdb->prepare( 'r.status = %s', $status );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $where is prepared above.
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_redemptions r WHERE {$where}" );
		$items = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.id, r.user_id, r.item_id, r.points_cost, r.status, r.coupon_code, r.created_at,
				        COALESCE(i.title, %s) AS title, COALESCE(i.reward_type, '') AS reward_type
				   FROM {$wpdb->prefix}wb_gam_redemptions r
				   LEFT JOIN {$wpdb->prefix}wb_gam_redemption_items i ON i.id = r.item_id
				  WHERE {$where}
				  ORDER BY r.id DESC
				  LIMIT %d OFFSET %d",
				__( 'Removed reward', 'wb-gamification' ),
				$per_page,
				$offset
			),
			ARRAY_A
		) ?: array();
		// phpcs:enable

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Get a user's redemption history.
	 *
	 * @param int $user_id User ID to retrieve history for.
	 * @param int $limit   Maximum number of records to return.
	 * @return array Array of redemption history rows.
	 */
	public static function get_user_redemptions( int $user_id, int $limit = 20 ): array {
		global $wpdb;

		// LEFT JOIN (not INNER): a redemption is a transaction record, so a
		// member keeps seeing what they redeemed even after the site owner
		// retires/deletes that reward from the catalog. INNER JOIN silently
		// dropped the row the moment the item was deleted, losing the member's
		// history while the raw wb_gam_redemptions row stayed intact. The admin
		// transaction log (RedemptionStorePage) already uses LEFT JOIN for the
		// same reason (Basecamp #9860090437); this mirrors it for the member
		// surfaces (/redemptions/me + the history shortcode). COALESCE keeps the
		// title/type non-null so REST + templates never hit esc_html( null ).
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.id, r.points_cost, r.status, r.coupon_code, r.created_at,
				        COALESCE(i.title, %s) AS title, COALESCE(i.reward_type, '') AS reward_type
				   FROM {$wpdb->prefix}wb_gam_redemptions r
				   LEFT JOIN {$wpdb->prefix}wb_gam_redemption_items i ON i.id = r.item_id
				  WHERE r.user_id = %d
				  ORDER BY r.created_at DESC
				  LIMIT %d",
				__( 'Removed reward', 'wb-gamification' ),
				$user_id,
				$limit
			),
			ARRAY_A
		) ?: array();
	}
}
