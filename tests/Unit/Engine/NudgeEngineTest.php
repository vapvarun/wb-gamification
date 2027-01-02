<?php
/**
 * Unit tests for NudgeEngine.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Engine;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use WBGam\Engine\BadgeEngine;
use WBGam\Engine\ChallengeEngine;
use WBGam\Engine\LevelEngine;
use WBGam\Engine\NudgeEngine;
use WBGam\Engine\PointsEngine;
use WBGam\Engine\StreakEngine;

/**
 * Alias mocks only work while the engine classes are not loaded yet, so each test runs in its own process.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class NudgeEngineTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();

		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\when( 'determine_locale' )->justReturn( 'de_DE' );
		Functions\when( 'number_format_i18n' )->returnArg();
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, (array) $args ) );
		Functions\when( 'get_option' )->alias( static fn( $name, $fallback = false ) => $fallback );
		Functions\when( 'current_time' )->alias( static fn( $f ) => gmdate( 'mysql' === $f ? 'Y-m-d H:i:s' : $f ) );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// ── Required keys ────────────────────────────────────────────────────────

	public function test_get_nudge_returns_required_keys(): void {
		// Bypass cache — return false so calculate() runs.
		Functions\expect( 'get_transient' )->once()->andReturn( false );
		Functions\expect( 'set_transient' )->once()->andReturnTrue();

		// Stub all engine dependencies to trigger the fallback.
		$this->stub_engines_for_fallback( 100 );

		$nudge = NudgeEngine::get_nudge( 1 );

		$this->assertArrayHasKey( 'message', $nudge );
		$this->assertArrayHasKey( 'panel', $nudge );
		$this->assertArrayHasKey( 'icon', $nudge );
		$this->assertIsString( $nudge['message'] );
		$this->assertIsString( $nudge['panel'] );
		$this->assertIsString( $nudge['icon'] );
	}

	// ── Fallback nudge ───────────────────────────────────────────────────────

	public function test_fallback_nudge_when_no_rules_match(): void {
		Functions\expect( 'get_transient' )->once()->andReturn( false );
		Functions\expect( 'set_transient' )->once()->andReturnTrue();

		$this->stub_engines_for_fallback( 250 );

		$nudge = NudgeEngine::get_nudge( 1 );

		$this->assertSame( 'earning', $nudge['panel'] );
		$this->assertSame( 'zap', $nudge['icon'] );
		$this->assertStringContainsString( '250', $nudge['message'] );
	}

	// ── Cached nudge ─────────────────────────────────────────────────────────

	public function test_cached_nudge_returned_without_recalculation(): void {
		$cached_nudge = array(
			'message' => 'Cached message',
			'panel'   => 'challenges',
			'icon'    => 'trophy',
		);

		Functions\expect( 'get_transient' )
			->once()
			->with( 'wb_gam_nudge_42_de_DE' ) // Per language: the saved message is a finished text.
			->andReturn( $cached_nudge );

		// set_transient should NOT be called when cache hit.
		Functions\expect( 'set_transient' )->never();

		$nudge = NudgeEngine::get_nudge( 42 );

		$this->assertSame( $cached_nudge, $nudge );
	}

	// ── Priority 2: Close to level-up ────────────────────────────────────────

	public function test_close_to_level_up_nudge(): void {
		Functions\expect( 'get_transient' )->once()->andReturn( false );
		Functions\expect( 'set_transient' )->once()->andReturnTrue();

		// No challenges (skips P1, activates P6 but P2 fires first).
		Mockery::mock( 'alias:' . ChallengeEngine::class )
			->shouldReceive( 'get_active_challenges' )
			->with( 1 )
			->once()
			->andReturn( array() );

		// P2: User is at 90 points, next level at 100 (10 remaining = 10% of 100, within 20%).
		Mockery::mock( 'alias:' . LevelEngine::class )
			->shouldReceive( 'get_next_level' )
			->with( 1 )
			->once()
			->andReturn( array( 'name' => 'Champion', 'min_points' => 100, 'id' => 5 ) );

		Mockery::mock( 'alias:' . PointsEngine::class )
			->shouldReceive( 'get_total' )
			->with( 1 )
			->andReturn( 90 );

		$nudge = NudgeEngine::get_nudge( 1 );

		$this->assertSame( 'earning', $nudge['panel'] );
		$this->assertSame( 'trending-up', $nudge['icon'] );
		$this->assertStringContainsString( '10', $nudge['message'] );
		$this->assertStringContainsString( 'Champion', $nudge['message'] );
	}

	// ── Priority 3: Streak at risk ───────────────────────────────────────────

	public function test_streak_at_risk_nudge(): void {
		Functions\expect( 'get_transient' )->once()->andReturn( false );
		Functions\expect( 'set_transient' )->once()->andReturnTrue();
		Functions\expect( 'current_time' )->andReturn( '2026-04-12' );

		// No challenges.
		Mockery::mock( 'alias:' . ChallengeEngine::class )
			->shouldReceive( 'get_active_challenges' )
			->with( 1 )
			->once()
			->andReturn( array() );

		// P2: No next level.
		Mockery::mock( 'alias:' . LevelEngine::class )
			->shouldReceive( 'get_next_level' )
			->with( 1 )
			->once()
			->andReturn( null );

		// P3: Streak of 5, last active yesterday (not today).
		Mockery::mock( 'alias:' . StreakEngine::class )
			->shouldReceive( 'get_streak' )
			->with( 1 )
			->once()
			->andReturn( array(
				'current_streak' => 5,
				'longest_streak' => 10,
				'last_active'    => '2026-04-11',
				'timezone'       => 'UTC',
				'grace_used'     => false,
			) );

		$nudge = NudgeEngine::get_nudge( 1 );

		$this->assertSame( 'earning', $nudge['panel'] );
		$this->assertSame( 'flame', $nudge['icon'] );
		$this->assertStringContainsString( '5-day streak', $nudge['message'] );
	}

	public function test_no_streak_nudge_with_streaks_switched_off(): void {
		Functions\expect( 'get_transient' )->once()->andReturn( false );
		Functions\expect( 'set_transient' )->once()->andReturnTrue();
		Functions\when( 'get_option' )->alias( static fn( $name, $fallback = false ) => 'wb_gam_modules' === $name ? array( 'streaks' => 0 ) : $fallback );
		$this->stub_engines_for_fallback( 250, 5 );

		$this->assertStringContainsString( '250', NudgeEngine::get_nudge( 1 )['message'] );
	}

	public function test_member_without_points_is_invited_to_the_challenge(): void {
		Functions\expect( 'get_transient' )->once()->andReturn( false );
		Functions\expect( 'set_transient' )->once()->andReturnTrue();
		$this->stub_engines_for_fallback( 0 );

		$this->assertSame( 'challenges', NudgeEngine::get_nudge( 1 )['panel'] );
	}

	// ── Priority 4: New badges ───────────────────────────────────────────────

	public function test_new_badges_nudge(): void {
		Functions\expect( 'get_transient' )->once()->andReturn( false );
		Functions\expect( 'set_transient' )->once()->andReturnTrue();

		// No challenges.
		Mockery::mock( 'alias:' . ChallengeEngine::class )
			->shouldReceive( 'get_active_challenges' )
			->with( 1 )
			->once()
			->andReturn( array() );

		// P2: No next level.
		Mockery::mock( 'alias:' . LevelEngine::class )
			->shouldReceive( 'get_next_level' )
			->with( 1 )
			->once()
			->andReturn( null );

		// P3: Low streak (below threshold of 3).
		Mockery::mock( 'alias:' . StreakEngine::class )
			->shouldReceive( 'get_streak' )
			->with( 1 )
			->once()
			->andReturn( array(
				'current_streak' => 2,
				'longest_streak' => 5,
				'last_active'    => null,
				'timezone'       => 'UTC',
				'grace_used'     => false,
			) );

		// P4: Two badges earned recently.
		Mockery::mock( 'alias:' . BadgeEngine::class )
			->shouldReceive( 'get_user_badges' )
			->with( 1 )
			->once()
			->andReturn( array(
				array( 'earned_at' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ) ),
				array( 'earned_at' => gmdate( 'Y-m-d H:i:s', strtotime( '-3 days' ) ) ),
			) );

		$nudge = NudgeEngine::get_nudge( 1 );

		$this->assertSame( 'badges', $nudge['panel'] );
		$this->assertSame( 'award', $nudge['icon'] );
		$this->assertStringContainsString( '2 new badges', $nudge['message'] );
	}

	// ── Priority 6: No challenges ────────────────────────────────────────────

	public function test_no_challenges_nudge(): void {
		Functions\expect( 'get_transient' )->once()->andReturn( false );
		Functions\expect( 'set_transient' )->once()->andReturnTrue();

		// No challenges.
		Mockery::mock( 'alias:' . ChallengeEngine::class )
			->shouldReceive( 'get_active_challenges' )
			->with( 1 )
			->once()
			->andReturn( array() );

		// P2: No next level.
		Mockery::mock( 'alias:' . LevelEngine::class )
			->shouldReceive( 'get_next_level' )
			->with( 1 )
			->once()
			->andReturn( null );

		// P3: No streak.
		Mockery::mock( 'alias:' . StreakEngine::class )
			->shouldReceive( 'get_streak' )
			->with( 1 )
			->once()
			->andReturn( array(
				'current_streak' => 0,
				'longest_streak' => 0,
				'last_active'    => null,
				'timezone'       => 'UTC',
				'grace_used'     => false,
			) );

		// P4: No badges.
		Mockery::mock( 'alias:' . BadgeEngine::class )
			->shouldReceive( 'get_user_badges' )
			->with( 1 )
			->once()
			->andReturn( array() );

		$community = Mockery::mock( 'alias:' . \WBGam\Engine\CommunityChallengeEngine::class );
		$community->shouldReceive( 'get_visible' )->andReturn( array(), array( array( 'id' => 3, 'status' => 'completed' ) ), array( array( 'id' => 3, 'status' => 'active' ) ) );
		Mockery::mock( 'overload:' . \WBGam\Services\PointTypeService::class )
			->shouldReceive( 'name_in_sentence' )->andReturn( 'coins' );

		$nudge = NudgeEngine::get_nudge( 1 );

		// No challenge of any kind: the Challenges card is not on the page, so never suggest it.
		$this->assertSame( 'earning', $nudge['panel'] );
		$this->assertStringContainsString( 'coins', $nudge['message'] );

		$check = new \ReflectionMethod( NudgeEngine::class, 'check_no_challenges' );
		$this->assertSame( 'earning', $check->invoke( null, array() )['panel'], 'The only community challenge is completed.' );
		$this->assertSame( 'challenges', $check->invoke( null, array() )['panel'], 'A community challenge is running.' );
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/**
	 * Stub all engine dependencies so every priority rule returns null,
	 * landing on the fallback nudge.
	 *
	 * @param int $total_points Total points to report for the user.
	 * @param int $streak       Current streak, last active long ago when above 3.
	 */
	private function stub_engines_for_fallback( int $total_points, int $streak = 1 ): void {
		// ChallengeEngine: return one active, non-completed, low-progress challenge
		// (enough to skip P1, P5, P6 — but not enough to trigger P5).
		Mockery::mock( 'alias:' . ChallengeEngine::class )
			->shouldReceive( 'get_active_challenges' )
			->andReturn( array(
				array(
					'id'           => 1,
					'title'        => 'Test Challenge',
					'completed'    => false,
					'target'       => 100,
					'progress'     => 10,
					'bonus_points' => 50,
					'progress_pct' => 10,
				),
			) );

		// LevelEngine: no next level (max level).
		Mockery::mock( 'alias:' . LevelEngine::class )
			->shouldReceive( 'get_next_level' )
			->andReturn( null );

		// PointsEngine: total points.
		Mockery::mock( 'alias:' . PointsEngine::class )
			->shouldReceive( 'get_total' )
			->andReturn( $total_points );

		// StreakEngine: low streak (below 3 threshold).
		Mockery::mock( 'alias:' . StreakEngine::class )
			->shouldReceive( 'get_streak' )
			->andReturn( array(
				'current_streak' => $streak,
				'longest_streak' => $streak,
				'last_active'    => $streak > 3 ? '2020-01-01' : null,
				'timezone'       => 'UTC',
				'grace_used'     => false,
			) );

		// BadgeEngine: no badges.
		Mockery::mock( 'alias:' . BadgeEngine::class )
			->shouldReceive( 'get_user_badges' )
			->andReturn( array() );
	}
}
