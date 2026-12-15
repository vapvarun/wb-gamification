<?php
/**
 * An API key reaches only this plugin's REST namespace, and only through the header (1.7.2).
 *
 * Before: the key authenticated whenever the URL merely CONTAINED "wb-gamification/v1" (so
 * /wp/v2/users?x=wb-gamification/v1 qualified) and then acted as the admin who created it on every
 * route in WordPress. It also accepted ?api_key= (URLs land in logs and referrers) and reflected any
 * Origin with credentials.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\API;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use WBGam\API\ApiKeyAuth;

/**
 * Pins the route scope, the header-only key, and the CORS allowlist.
 */
class ApiKeyScopeTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		require_once dirname( __DIR__ ) . '/Engine/Stubs/WPErrorStub.php';
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'sanitize_text_field' )->returnArg( 1 );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		$this->key_authenticated( false );
		unset( $_GET['api_key'], $_SERVER['HTTP_X_WB_GAM_KEY'] );
	}

	protected function tearDown(): void {
		$this->key_authenticated( false );
		unset( $_GET['api_key'], $_SERVER['HTTP_X_WB_GAM_KEY'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	private function key_authenticated( bool $on ): void {
		( new ReflectionClass( ApiKeyAuth::class ) )->getProperty( 'key_authenticated' )->setValue( null, $on );
	}

	private function request( string $route ) {
		$r = \Mockery::mock();
		$r->shouldReceive( 'get_route' )->andReturn( $route );
		return $r;
	}

	#[Test]
	public function a_key_request_outside_the_plugin_namespace_is_refused(): void {
		$this->key_authenticated( true );

		foreach ( array( '/wp/v2/users', '/wp/v2/users/me', '/wb-gamification-evil/v1/x', '/other/wb-gamification/v1/x' ) as $route ) {
			$out = ApiKeyAuth::restrict_to_plugin_routes( null, array(), $this->request( $route ) );
			$this->assertInstanceOf( \WP_Error::class, $out, "{$route} must be refused for a key." );
			$this->assertSame( 'wb_gam_api_key_scope', $out->get_error_code() );
		}
	}

	#[Test]
	public function a_key_request_inside_the_plugin_namespace_passes(): void {
		$this->key_authenticated( true );

		foreach ( array( '/wb-gamification/v1/members/me', '/wb-gamification/v1/events', '/batch/v1' ) as $route ) {
			$this->assertNull( ApiKeyAuth::restrict_to_plugin_routes( null, array(), $this->request( $route ) ) );
		}
	}

	#[Test]
	public function a_request_without_a_key_is_never_restricted(): void {
		$this->assertNull( ApiKeyAuth::restrict_to_plugin_routes( null, array(), $this->request( '/wp/v2/users' ) ) );
	}

	#[Test]
	public function a_query_string_key_is_ignored_unless_the_site_opts_back_in(): void {
		$_GET['api_key'] = 'wbgam_secret';
		$read            = new ReflectionMethod( ApiKeyAuth::class, 'get_key_from_request' );

		$this->assertSame( '', $read->invoke( null ), 'The key must come from the header only.' );

		$_SERVER['HTTP_X_WB_GAM_KEY'] = 'wbgam_header';
		$this->assertSame( 'wbgam_header', $read->invoke( null ) );
	}

	#[Test]
	public function the_old_query_key_returns_only_through_the_opt_in_filter(): void {
		$_GET['api_key'] = 'wbgam_secret';
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'wb_gam_allow_query_api_key' === $hook ? true : $value );

		$this->assertSame( 'wbgam_secret', ( new ReflectionMethod( ApiKeyAuth::class, 'get_key_from_request' ) )->invoke( null ) );
	}

	#[Test]
	public function cors_origin_is_allowed_only_from_the_allowlist(): void {
		Functions\when( 'is_allowed_http_origin' )->justReturn( '' ); // Core: not one of this site's own origins.
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'wb_gam_api_cors_origins' === $hook ? array( 'https://app.example.com' ) : $value );

		$this->assertTrue( ApiKeyAuth::origin_allowed( 'https://app.example.com' ) );
		$this->assertFalse( ApiKeyAuth::origin_allowed( 'https://evil.example.net' ) );
		$this->assertFalse( ApiKeyAuth::origin_allowed( '' ) );
	}

	#[Test]
	public function by_default_no_origin_is_allowed(): void {
		Functions\when( 'is_allowed_http_origin' )->justReturn( '' );
		$this->assertFalse( ApiKeyAuth::origin_allowed( 'https://app.example.com' ) );
	}
}
