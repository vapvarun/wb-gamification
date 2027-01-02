<?php
/**
 * Acceptance test for the Phase C standardised redemption-store block.
 *
 * Exercises `src/Blocks/redemption-store/render.php` in a sandboxed scope
 * to verify the Wbcom Block Quality Standard contract:
 *
 * - Per-instance scoped CSS is registered via `WBGam\Blocks\CSS::add()`.
 * - The wrapper carries the Interactivity API namespace + per-card
 *   contexts (no inline `<script>`).
 * - Inline `<style>` is gone — visual rules come from style.css and
 *   the per-instance generator.
 * - REST endpoint, nonce, and i18n strings are exposed via data
 *   attributes for the IA store.
 * - The styled confirm dialog markup is present and toggles via
 *   `data-wp-bind--hidden`, replacing `window.confirm`.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Blocks;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use WBGam\Blocks\CSS;

#[CoversNothing]
class RedemptionStoreRenderTest extends TestCase {

	use \WBGam\Tests\Unit\Support\ResetsPointTypeCache;

	use MockeryPHPUnitIntegration;

	private const RENDER_TEMPLATE = __DIR__ . '/../../../src/Blocks/redemption-store/render.php';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		CSS::reset();

		Functions\stubs(
			array(
				'sanitize_html_class' => static fn ( $cls ) => preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $cls ),
				'sanitize_text_field' => static fn ( $value ) => trim( (string) $value ),
				'absint'              => static fn ( $value ) => abs( (int) $value ),
				'esc_url_raw'         => static fn ( $value ) => (string) $value,
				'esc_url'             => static fn ( $value ) => (string) $value,
				'esc_html'            => static fn ( $value ) => (string) $value,
				'esc_attr'            => static fn ( $value ) => (string) $value,
				'esc_html__'          => static fn ( $text ) => (string) $text,
				'esc_html_e'          => static function ( $text ) {
					echo (string) $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				},
				'esc_attr_e'          => static function ( $text ) {
					echo (string) $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				},
				'__'                  => static fn ( $text ) => (string) $text,
				'_n'                  => static fn ( $one, $many, $n ) => 1 === (int) $n ? $one : $many,
				'wp_json_encode'      => static fn ( $value ) => json_encode( $value ),
				'wp_login_url'        => static fn ( $value = '' ) => 'https://example.test/login',
				'wp_create_nonce'     => static fn () => 'nonce-12345',
				'rest_url'            => static fn ( $path = '' ) => 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ),
				'get_permalink'       => static fn () => 'https://example.test/redeem/',
				'number_format_i18n'  => static fn ( $value ) => number_format( (float) $value ),
				'wp_enqueue_style'    => static fn () => null,
				// The confirmation is a real <dialog> now, so the block pulls in the shared dialog
				// utility (focus return, backdrop close). See assets/js/dialog.js.
				'wp_enqueue_script'   => static fn () => null,
				'add_action'          => static fn () => true,
				'apply_filters'       => static function ( $hook, $value ) {
					return $value;
				},
				'get_block_wrapper_attributes' => static function ( $attrs = array() ) {
					$out = '';
					foreach ( (array) $attrs as $key => $value ) {
						if ( null === $value ) {
							continue;
						}
						$out .= sprintf( ' %s="%s"', $key, htmlspecialchars( (string) $value, ENT_QUOTES ) );
					}
					return trim( $out );
				},
			)
		);

		// Bridge classes the render template touches.
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_option' )->alias( static fn ( $name, $fallback = false ) => $fallback );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );

		require_once __DIR__ . '/../Engine/Stubs/BlockHooksStub.php';

		// Stub the global $wpdb so RedemptionEngine::get_items() and
		// PointsEngine::get_total() resolve without hitting a database.
		global $wpdb;
		$wpdb = new class {
			public string $prefix = 'wp_';
			public function get_results( string $sql, $output_type = null ): array {
				if ( str_contains( $sql, 'wb_gam_point_types' ) ) {
					return array(
						array(
							'slug'       => 'points',
							'label'      => 'Points',
							'is_default' => 1,
							'position'   => 0,
						),
					);
				}
				return array(
					array(
						'id'            => 1,
						'title'         => 'Sample Reward',
						'description'   => 'A test redemption item.',
						'points_cost'   => 100,
						'reward_type'   => 'custom',
						'reward_config' => '{}',
						'stock'         => 5,
						'is_active'     => 1,
					),
					array(
						'id'            => 2,
						'title'         => 'Out of stock reward',
						'description'   => 'Stock = 0 case.',
						'points_cost'   => 50,
						'reward_type'   => 'custom',
						'reward_config' => '{}',
						'stock'         => 0,
						'is_active'     => 1,
					),
				);
			}
			public function get_var( string $sql ): int {
				return 200; // Member balance.
			}
			public function prepare( string $sql, ...$args ): string {
				return $sql;
			}
		};
	}

	protected function tearDown(): void {
		$this->resetPointTypeCache();
		CSS::reset();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_render_emits_interactivity_namespace_and_drops_inline_script_tags(): void {
		$output = $this->render(
			array(
				'uniqueId'    => 'pilot01',
				'columns'     => 3,
				'showBalance' => true,
				'showStock'   => true,
			)
		);

		$this->assertStringContainsString( 'data-wp-interactive="wb-gamification/redemption"', $output );
		$this->assertStringNotContainsString( '<script', $output );
		$this->assertStringNotContainsString( '<style', $output );
		// The last piece redeemed: view.js sets soldOut, and the button has to follow it.
		$this->assertStringContainsString( '"soldOut":false', $output );
		$this->assertStringContainsString( 'data-wp-bind--disabled="state.isBlocked"', $output );
	}

	public function test_render_exposes_endpoint_nonce_and_i18n_via_data_attributes(): void {
		$output = $this->render( array( 'uniqueId' => 'pilot02' ) );

		$this->assertStringContainsString(
			'data-redemption-endpoint="https://example.test/wp-json/wb-gamification/v1/redemptions"',
			$output
		);
		$this->assertStringContainsString( 'data-rest-nonce="nonce-12345"', $output );
		$this->assertStringContainsString( 'data-i18n-failed=', $output );
		$this->assertStringContainsString( 'data-i18n-network=', $output );
	}

	/**
	 * The redeemed message names email only when this member gets that email.
	 *
	 * @return void
	 */
	public function test_redeemed_message_mentions_email_only_when_it_is_sent(): void {
		$enabled = false;
		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) use ( &$enabled ) {
				return 'wb_gam_email_enabled' === $hook ? $enabled : $value;
			}
		);

		$this->assertStringContainsString( 'data-i18n-pending="Redeemed! The site team will arrange your reward."', $this->render( array( 'uniqueId' => 'mail01' ) ) );

		$enabled = true;
		$this->assertStringContainsString( 'data-i18n-pending="Redeemed! Check your email', $this->render( array( 'uniqueId' => 'mail02' ) ) );
	}

	/**
	 * The confirmation is a REAL dialog, not a div wearing a dialog's clothes.
	 *
	 * It used to be `role="dialog" aria-modal="false"` on a hidden <div>: it told a screen reader it
	 * was a modal while trapping nothing, and it never moved FOCUS -- a member pressed Redeem, a panel
	 * appeared somewhere below, and their focus stayed on the button they had just pressed. As far as a
	 * keyboard user could tell, nothing had happened.
	 *
	 * <dialog>.showModal() gives the focus trap, ESC, and the inert background for free. This test pins
	 * that we use it, and that the fake-modal lie does not come back.
	 *
	 * @return void
	 */
	public function test_render_emits_a_real_dialog_for_the_confirmation(): void {
		$output = $this->render( array( 'uniqueId' => 'pilot03' ) );

		$this->assertStringContainsString( '<dialog class="wb-gam-dialog"', $output );
		$this->assertStringContainsString( 'data-wb-gam-dialog', $output );
		$this->assertStringContainsString( 'data-wp-on--click="actions.confirmRedeem"', $output );
		$this->assertStringContainsString( 'data-wp-on--click="actions.cancelRedeem"', $output );

		$this->assertStringNotContainsString(
			'aria-modal="false"',
			$output,
			'aria-modal="false" on a role="dialog" tells assistive tech it is a modal while trapping '
			. 'nothing. If this comes back, the confirmation has stopped being a real dialog again.'
		);
	}

	public function test_render_registers_per_instance_css_via_block_css_helper(): void {
		$attrs = array(
			'uniqueId' => 'pilot04',
			'padding'  => array( 'top' => 32, 'right' => 24, 'bottom' => 32, 'left' => 24 ),
		);

		$this->render( $attrs );

		// The contract: CSS::add() is called and emit() prints the rule on
		// wp_footer. We assert via reflection on the static $styles store.
		$styles = $this->reflect_styles();
		$this->assertArrayHasKey( 'pilot04', $styles );
		$this->assertStringContainsString( '.wb-gam-block-pilot04', $styles['pilot04'] );
		$this->assertStringContainsString( 'padding: 32px 24px 32px 24px;', $styles['pilot04'] );
	}

	/**
	 * A reward is compared with, and the header shows, the balance in the reward's own currency.
	 *
	 * @return void
	 */
	public function test_each_reward_uses_the_balance_of_its_own_currency(): void {
		global $wpdb;
		$wpdb = new class {
			public string $prefix = 'wp_';
			public function get_results( string $sql, $output_type = null ): array {
				if ( str_contains( $sql, 'wb_gam_point_types' ) ) {
					return array(
						array( 'slug' => 'points', 'label' => 'Points', 'is_default' => 1, 'position' => 0 ),
						array( 'slug' => 'coins', 'label' => 'Coins', 'is_default' => 0, 'position' => 1 ),
					);
				}
				$item = array( 'description' => '', 'reward_type' => 'custom', 'reward_config' => '{}', 'stock' => null, 'is_active' => 1 );
				return array(
					array( 'id' => 1, 'title' => 'For coins', 'points_cost' => 500, 'point_type' => 'coins' ) + $item,
					array( 'id' => 2, 'title' => 'For points', 'points_cost' => 50, 'point_type' => 'points' ) + $item,
				);
			}
			public function get_var( string $sql ): int {
				return str_contains( $sql, 'coins' ) ? 1200 : 45;
			}
			public function prepare( string $sql, ...$args ): string {
				return $sql . ' ' . implode( ' ', $args );
			}
		};
		$this->resetPointTypeCache();

		$output = $this->render( array( 'uniqueId' => 'types01' ) );

		$this->assertStringContainsString( 'aria-label="Redeem For coins for 500 Coins"', $output );
		$this->assertStringNotContainsString( 'aria-label="Redeem For points', $output );
		$this->assertSame( 1, substr_count( $output, 'Need ' ) );
		// In the header and in the question before redeeming.
		$this->assertSame( 2, substr_count( $output, 'data-wb-gam-balance="coins" data-amount="1200"' ) );
		$this->assertStringContainsString( 'data-wb-gam-balance="points" data-amount="45"', $output );
	}

	public function test_logged_out_visitor_sees_login_cta_not_redeem_button(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );

		$output = $this->render( array( 'uniqueId' => 'pilot05' ) );

		$this->assertStringContainsString( 'wb-gam-redemption__login', $output );
		$this->assertStringNotContainsString( 'data-wp-on--click="actions.requestRedeem"', $output );
		// Two rewards, one sold out: nobody is asked to log in for that one.
		$this->assertSame( 1, substr_count( $output, 'wb-gam-redemption__login' ) );
	}

	public function test_render_passes_block_data_through_block_hooks_actions(): void {
		$output = $this->render( array( 'uniqueId' => 'pilot06' ) );

		$this->assertStringContainsString( 'wb-gam-redemption__grid', $output );
		$this->assertStringContainsString( 'wb-gam-redemption__card', $output );
	}

	private function render( array $attributes ): string {
		$attributes = $this->fill_defaults( $attributes );

		ob_start();
		// Render template uses `$attributes` as a global var.
		require self::RENDER_TEMPLATE;
		return (string) ob_get_clean();
	}

	private function fill_defaults( array $attrs ): array {
		return array_merge(
			array(
				'uniqueId'      => 'unit',
				'limit'         => 0,
				'columns'       => 3,
				'showBalance'   => true,
				'showStock'     => true,
				'buttonLabel'   => '',
				'emptyMessage'  => '',
				'padding'       => array( 'top' => 16, 'right' => 16, 'bottom' => 16, 'left' => 16 ),
				'paddingUnit'   => 'px',
				'borderRadius'  => array( 'top' => 12, 'right' => 12, 'bottom' => 12, 'left' => 12 ),
				'hideOnDesktop' => false,
				'hideOnTablet'  => false,
				'hideOnMobile'  => false,
			),
			$attrs
		);
	}

	private function reflect_styles(): array {
		$reflection = new \ReflectionClass( CSS::class );
		$prop       = $reflection->getProperty( 'styles' );
		return (array) $prop->getValue();
	}
}
