<?php
/**
 * The standing rule, by behaviour: who may see a member's level and points (Basecamp 10570384111).
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\Privacy;

#[CoversClass( Privacy::class )]
class PrivacyStandingTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const MEMBER = 7;
	private const OTHER  = 8;
	private const ADMIN  = 1;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'user_can' )->alias( static fn( $id, $cap ) => self::ADMIN === (int) $id && 'manage_options' === $cap );
		Functions\when( 'get_option' )->justReturn( true );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'apply_filters' )->returnArg( 2 );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	/** The member's stored "Show my level and points" choice. */
	private function show_rank( bool $on ): void {
		$GLOBALS['wpdb'] = new class( $on ) {
			public string $prefix = 'wp_';
			public function __construct( private bool $on ) {}
			public function prepare( $sql, ...$args ) {
				return $sql;
			}
			public function get_row( $sql, $output = null ) {
				return array( 'leaderboard_opt_out' => '0', 'show_rank' => $this->on ? '1' : '0', 'notification_mode' => 'smart' );
			}
		};
	}

	#[Test]
	public function with_show_rank_off_only_the_member_and_admins_see_it(): void {
		$this->show_rank( false );
		$this->assertTrue( Privacy::can_view_standing( self::MEMBER, self::MEMBER ), 'the member sees their own' );
		$this->assertTrue( Privacy::can_view_standing( self::MEMBER, self::ADMIN ), 'an admin sees it' );
		$this->assertFalse( Privacy::can_view_standing( self::MEMBER, self::OTHER ), 'another member does not' );
		$this->assertFalse( Privacy::can_view_standing( self::MEMBER, 0 ), 'a guest does not' );
	}

	#[Test]
	public function with_show_rank_on_and_a_public_profile_others_see_it(): void {
		$this->show_rank( true );
		$this->assertTrue( Privacy::can_view_standing( self::MEMBER, self::OTHER ) );
		$this->assertTrue( Privacy::can_view_standing( self::MEMBER, 0 ) );
	}

	#[Test]
	public function a_private_profile_hides_it_even_with_show_rank_on(): void {
		$this->show_rank( true );
		Functions\when( 'get_user_meta' )->justReturn( '0' ); // Member chose a private profile.
		$this->assertFalse( Privacy::can_view_standing( self::MEMBER, self::OTHER ) );
		$this->assertTrue( Privacy::can_view_standing( self::MEMBER, self::MEMBER ) );
	}
}
