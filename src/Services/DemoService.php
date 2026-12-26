<?php
/**
 * The demo: sample members with points, badges, levels, kudos and challenges.
 *
 * Nothing is stored to say what the demo is. Everything it adds carries a demo key the plugin
 * already has a column for, the way imported history does: events carry source_key "wbgam-demo:...",
 * badges an id starting "wbgam_demo_", and members an address nobody can own. A kudos or challenge
 * row is found through the object_id of its event. So loading again adds only what is missing, and
 * removing takes out exactly what was added. LogPruner keeps events that carry a source_key.
 *
 * @package WB_Gamification
 * @since   1.7.3
 */

namespace WBGam\Services;

use WBGam\Engine\BadgeEngine;
use WBGam\Engine\ChallengeEngine;
use WBGam\Engine\ImportLedger;
use WBGam\Engine\ImportMode;
use WBGam\Engine\ImportService;
use WBGam\Engine\ImportUndo;
use WBGam\Engine\Launch;
use WBGam\Engine\LeaderboardEngine;
use WBGam\Engine\LevelEngine;
use WBGam\Engine\Lock;
use WP_Error;

defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, on an owner's request.

/**
 * Loads, counts and removes the demo.
 */
final class DemoService {

	/**
	 * What every demo event's source_key starts with; ImportUndo removes by it.
	 */
	public const KEY_PREFIX = 'wbgam-demo:';

	/**
	 * What every demo badge id starts with; ImportUndo removes by it.
	 */
	public const BADGE_PREFIX = 'wbgam_demo_';

	/**
	 * Demo accounts: login wbgam-demo-1 (see login()), and an address on the reserved .invalid domain.
	 */
	private const LOGIN = 'wbgam-demo-';
	private const EMAIL = '@demo.invalid';

	/**
	 * Kind => array( name, how many by default, most ).
	 *
	 * @return array<string, array{0:string, 1:int, 2:int}>
	 */
	private static function kind_rows(): array {
		return array(
			'members'    => array( __( 'Members with a points history', 'wb-gamification' ), 8, 12 ),
			'activity'   => array( __( 'Earned points', 'wb-gamification' ), 90, 300 ),
			'badges'     => array( __( 'Badges', 'wb-gamification' ), 4, 4 ),
			'kudos'      => array( __( 'Kudos', 'wb-gamification' ), 10, 10 ),
			'challenges' => array( __( 'Challenges', 'wb-gamification' ), 2, 2 ),
		);
	}

	/**
	 * The kinds of demo content.
	 *
	 * @return array<int, array{id:string, label:string, default:int, max:int}>
	 */
	public static function kinds(): array {
		$out = array();
		foreach ( self::kind_rows() as $id => $row ) {
			$out[] = array(
				'id'      => $id,
				'label'   => $row[0],
				'default' => $row[1],
				'max'     => $row[2],
			);
		}
		return $out;
	}

	/**
	 * Is the demo on the site, and how much of each kind.
	 *
	 * @return array{present:bool, complete:bool, next_step:null, counts:array<string,int>, build:string}
	 */
	public static function state(): array {
		$counts  = self::counts();
		$present = array_sum( $counts ) > 0;
		return array(
			'present'   => $present,
			'complete'  => $present,
			'next_step' => null,
			'counts'    => $counts,
			'build'     => $present ? WB_GAM_VERSION : '',
		);
	}

	/**
	 * The bundled portrait of a demo member, numbered as in their made-up address.
	 *
	 * Hooked to `pre_get_avatar_data`; a picture somebody already gave stays.
	 *
	 * @param array $args        Avatar arguments.
	 * @param mixed $id_or_email User id, address, WP_User, WP_Post or WP_Comment.
	 * @return array
	 */
	public static function picture( $args, $id_or_email ) {
		if ( ! empty( $args['url'] ) ) {
			return $args;
		}
		if ( $id_or_email instanceof \WP_Comment ) {
			$id_or_email = $id_or_email->user_id ? $id_or_email->user_id : $id_or_email->comment_author_email;
		} elseif ( $id_or_email instanceof \WP_Post ) {
			$id_or_email = $id_or_email->post_author;
		}
		if ( is_numeric( $id_or_email ) ) {
			$id_or_email = get_userdata( (int) $id_or_email );
		}
		$email = $id_or_email instanceof \WP_User ? $id_or_email->user_email : ( is_string( $id_or_email ) ? $id_or_email : '' );
		if ( preg_match( '/^wbgam-demo-(?:\d+-)?(\d+)@demo\.invalid$/D', $email, $m ) && is_readable( WB_GAM_PATH . 'assets/demo-people/' . $m[1] . '.webp' ) ) {
			$args['url']          = WB_GAM_URL . 'assets/demo-people/' . $m[1] . '.webp';
			$args['found_avatar'] = true;
		}
		return $args;
	}

	/**
	 * How much of each kind is on the site.
	 *
	 * @return array<string, int>
	 */
	private static function counts(): array {
		global $wpdb;
		return array(
			'members'    => count( self::member_ids() ),
			'activity'   => ImportLedger::count_events( self::KEY_PREFIX . 'activity:' ),
			'badges'     => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_badge_defs WHERE id LIKE %s", ImportLedger::like( self::BADGE_PREFIX ) ) ),
			'kudos'      => ImportLedger::count_events( self::KEY_PREFIX . 'kudos:' ),
			'challenges' => count( self::object_ids( 'challenge' ) ),
		);
	}

	/**
	 * How this site's demo logins start. A network shares one users table, so there each site has its own.
	 *
	 * @return string
	 */
	private static function login(): string {
		return self::LOGIN . ( is_multisite() ? get_current_blog_id() . '-' : '' );
	}

	/**
	 * Demo accounts, oldest first. Both the login and the address must be ours, and an account
	 * somebody made an administrator, or took off this site, is not a demo member any more.
	 *
	 * @return int[]
	 */
	private static function member_ids(): array {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->users} WHERE user_email LIKE %s AND user_login LIKE %s ORDER BY ID ASC",
				$wpdb->esc_like( self::login() ) . '%' . $wpdb->esc_like( self::EMAIL ),
				$wpdb->esc_like( self::login() ) . '%'
			)
		);
		return array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => is_user_member_of_blog( $id ) && ! user_can( $id, 'edit_others_posts' ) ) );
	}

	/**
	 * Rows the demo made in a table of ours, read from its events. BINARY because the column's collation
	 * also matches look-alike letters, and these ids are deleted.
	 *
	 * @param string $what 'kudos' or 'challenge'.
	 * @return int[]
	 */
	private static function object_ids( string $what ): array {
		global $wpdb;
		$like = ImportLedger::like( self::KEY_PREFIX . $what . ':' );
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT object_id FROM {$wpdb->prefix}wb_gam_events WHERE source_key LIKE %s AND source_key LIKE BINARY %s AND object_id > 0", $like, $like ) ) );
	}

	/**
	 * Load the demo, or what is missing of it.
	 *
	 * @param array<string, mixed> $input kinds, profile, people, start_date, dry_run (see AdminController::seed_args()).
	 * @return array<string, mixed>|WP_Error
	 */
	public static function seed( array $input ): array|WP_Error {
		$kinds = array();
		foreach ( self::kind_rows() as $id => $row ) {
			$kinds[ $id ] = $row[1];
		}
		foreach ( (array) ( $input['kinds'] ?? array() ) as $id => $many ) {
			if ( ! isset( $kinds[ $id ] ) ) {
				/* translators: 1: kind asked for, 2: comma-separated kinds. */
				return self::refuse( sprintf( __( 'There is no demo kind called %1$s. Kinds: %2$s.', 'wb-gamification' ), $id, implode( ', ', array_keys( $kinds ) ) ) );
			}
			$kinds[ $id ] = max( 0, min( self::kind_rows()[ $id ][2], (int) $many ) );
		}
		$people = array_values( array_unique( array_map( 'intval', (array) ( $input['people'] ?? array() ) ) ) );
		foreach ( $people as $id ) {
			if ( ! get_userdata( $id ) ) {
				/* translators: %d: user id. */
				return self::refuse( sprintf( __( 'There is no user %d.', 'wb-gamification' ), $id ) );
			}
		}
		$day   = (string) ( $input['start_date'] ?? '' );
		$start = '' === $day ? time() - 90 * DAY_IN_SECONDS : strtotime( $day . ' UTC' );
		if ( ( '' !== $day && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) || false === $start || $start > time() ) {
			return self::refuse( __( 'start_date must be a past day, such as 2026-10-01.', 'wb-gamification' ) );
		}

		/**
		 * The people, badges, kudos and challenges of the demo, so a content pack can word it for one business.
		 *
		 * @since 1.7.3
		 * @param array $content The shape of content/demo/en.php.
		 * @param array $profile business, audience, tone and language, as sent to seed-demo.
		 */
		$content = (array) apply_filters( 'wb_gam_demo_content', require WB_GAM_PATH . 'content/demo/en.php', (array) ( $input['profile'] ?? array() ) );
		if ( $people ) {
			$kinds['members'] = 0;
		}
		foreach ( array(
			'members'    => 'people',
			'badges'     => 'badges',
			'kudos'      => 'kudos',
			'challenges' => 'challenges',
		) as $kind => $list ) {
			$content[ $list ] = array_slice( array_values( (array) ( $content[ $list ] ?? array() ) ), 0, $kinds[ $kind ] );
			$kinds[ $kind ]   = count( $content[ $list ] );
		}

		$before = self::counts();
		$notes  = array();
		if ( ! Launch::is_live() ) {
			$notes[] = __( 'Gamification is not live yet, so visitors see none of this until you launch it.', 'wb-gamification' );
		}
		if ( ! empty( $input['dry_run'] ) ) {
			$would = array();
			foreach ( $kinds as $id => $many ) {
				$would[ $id ] = max( 0, $many - $before[ $id ] );
			}
			$who = $people || $kinds['members'] || $before['members'];
			if ( ! $who ) {
				$would   = array_fill_keys( array_keys( $kinds ), 0 );
				$notes[] = self::nobody();
			}
			return self::answer( true, array(), $would, $notes );
		}

		$no_mail = static fn(): bool => false;
		add_filter( 'pre_wp_mail', $no_mail, PHP_INT_MAX ); // Another plugin may greet a new account by email.
		try {
			// Import mode: no toast, bell, email, activity post or webhook for history that never happened.
			$created = Lock::run(
				'demo',
				static fn(): array|WP_Error => ImportMode::run( static fn(): array|WP_Error => self::build( $kinds, $content, $people, (int) $start ) ),
				new WP_Error( 'wb_gam_demo_busy', __( 'The demo is being loaded already. Try again in a moment.', 'wb-gamification' ), array( 'status' => 409 ) )
			);
		} finally {
			remove_filter( 'pre_wp_mail', $no_mail, PHP_INT_MAX );
		}
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		if ( ! array_filter( $created ) ) {
			$notes[] = self::member_ids() || $people ? __( 'Already loaded. Nothing was added.', 'wb-gamification' ) : self::nobody();
		}
		$notes[] = __( 'Members can complete a demo challenge; points they earned from it stay when the demo is removed.', 'wb-gamification' );
		return self::answer( false, $created, self::counts(), $notes );
	}

	/**
	 * Add what is missing.
	 *
	 * @param array<string, int>               $kinds   How many of each.
	 * @param array<string, array<int, mixed>> $content People, badges, kudos and challenges.
	 * @param int[]                            $people  Accounts to use instead of demo members.
	 * @param int                              $start   First moment of the demo, UTC.
	 * @return array<string, array<int, int|string>>|WP_Error Ids added, by kind.
	 */
	private static function build( array $kinds, array $content, array $people, int $start ): array|WP_Error {
		global $wpdb;
		$created = array_fill_keys( array_keys( $kinds ), array() );
		$span    = max( HOUR_IN_SECONDS, time() - $start - MINUTE_IN_SECONDS );
		$at      = static fn( float $part ): int => $start + (int) round( $span * $part );

		foreach ( $content['people'] as $i => $name ) {
			$login = self::login() . ( $i + 1 );
			if ( username_exists( $login ) || email_exists( $login . self::EMAIL ) ) {
				continue;
			}
			$user_id = wp_insert_user(
				array(
					'user_login'      => $login,
					'user_email'      => $login . self::EMAIL,
					'user_pass'       => wp_generate_password( 32 ),
					'display_name'    => (string) $name,
					'nickname'        => (string) $name,
					'first_name'      => strtok( (string) $name, ' ' ),
					'role'            => 'subscriber',
					'user_registered' => gmdate( 'Y-m-d H:i:s', $start ),
				)
			);
			if ( is_wp_error( $user_id ) ) {
				return $user_id;
			}
			$created['members'][] = $user_id;
		}

		$who = $people ? $people : self::member_ids();
		if ( ! $who ) {
			return $created;
		}
		$person = static fn( int $i ): int => $who[ $i % count( $who ) ];

		$actions = array( 'wp_publish_post', 'wp_leave_comment', 'wp_comment_approved', 'wp_post_receives_comment' );
		$points  = array( 25, 10, 5, 5 );
		$rows    = array();
		for ( $i = 0; $i < $kinds['activity']; $i++ ) {
			// Spread unevenly on purpose: a leaderboard where everybody has the same is no leaderboard.
			$share  = ( ( $i * 37 ) % 100 ) / 100;
			$rows[] = array(
				'action_id'   => $actions[ $i % 4 ],
				'user_id'     => $who[ (int) floor( count( $who ) * $share * $share ) ],
				'points'      => $points[ $i % 4 ],
				'occurred_at' => gmdate( 'c', $at( ( $i + 1 ) / ( $kinds['activity'] + 1 ) ) ),
				'source_key'  => self::KEY_PREFIX . 'activity:' . $i,
			);
		}
		$created['activity'] = array_filter( array( ImportService::ingest( $rows, false )['imported'] ) );

		foreach ( $content['badges'] as $i => $badge ) {
			$badge_id = self::BADGE_PREFIX . sanitize_key( (string) $badge['id'] );
			if ( ! BadgeEngine::upsert_def(
				array(
					'id'          => $badge_id,
					'name'        => (string) $badge['name'],
					'description' => (string) $badge['description'],
					'image_url'   => str_contains( (string) $badge['image'], '/' ) ? esc_url_raw( (string) $badge['image'] ) : plugins_url( 'assets/badges/' . $badge['image'], WB_GAM_FILE ),
					'category'    => 'special',
				)
			) ) {
				continue;
			}
			foreach ( array_unique( array_map( $person, (array) $badge['holders'] ) ) as $n => $user_id ) {
				BadgeEngine::award_badge( $user_id, $badge_id, gmdate( 'Y-m-d H:i:s', $at( min( 0.95, 0.3 + 0.12 * $i + 0.05 * $n ) ) ) );
			}
			$created['badges'][] = $badge_id;
		}

		foreach ( $content['kudos'] as $i => list( $from, $to, $message ) ) {
			$from = $person( (int) $from );
			$to   = $person( (int) $to );
			$key  = self::KEY_PREFIX . 'kudos:' . $i;
			if ( $from === $to || \WBGam\Engine\Engine::source_key_exists( $key ) ) {
				continue;
			}
			$when = $at( ( $i + 5 ) / ( count( $content['kudos'] ) + 5 ) );
			$wpdb->insert(
				$wpdb->prefix . 'wb_gam_kudos',
				array(
					'giver_id'    => $from,
					'receiver_id' => $to,
					'message'     => mb_substr( (string) $message, 0, 255 ),
					'created_at'  => gmdate( 'Y-m-d H:i:s', $when ),
				),
				array( '%d', '%d', '%s', '%s' )
			);
			$id = (int) $wpdb->insert_id;
			self::record( $key, 'receive_kudos', $to, 5, $id, $when );
			self::record( self::KEY_PREFIX . 'thanks:' . $i, 'give_kudos', $from, 2, $id, $when );
			$created['kudos'][] = $id;
		}

		foreach ( $content['challenges'] as $i => $challenge ) {
			$key = self::KEY_PREFIX . 'challenge:' . $i . ':0';
			if ( \WBGam\Engine\Engine::source_key_exists( $key ) ) {
				continue;
			}
			$wpdb->insert(
				$wpdb->prefix . 'wb_gam_challenges',
				array(
					'title'        => sanitize_text_field( (string) $challenge['title'] ),
					'action_id'    => sanitize_key( (string) $challenge['action'] ),
					'target'       => max( 1, (int) $challenge['target'] ),
					'bonus_points' => max( 1, (int) $challenge['bonus'] ),
					'starts_at'    => gmdate( 'Y-m-d H:i:s', $at( 0.5 ) ),
					'ends_at'      => gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS ),
					'status'       => 'active',
				),
				array( '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
			);
			$id = (int) $wpdb->insert_id;
			// The first event is also what finds the challenge again, so there is always one.
			foreach ( array_values( array_unique( array_map( $person, (array) $challenge['done'] ? (array) $challenge['done'] : array( 0 ) ) ) ) as $n => $user_id ) {
				$when = $at( 0.8 + 0.05 * $n );
				self::record( self::KEY_PREFIX . 'challenge:' . $i . ':' . $n, 'challenge_completed', $user_id, max( 1, (int) $challenge['bonus'] ), $id, $when );
				$wpdb->insert(
					$wpdb->prefix . 'wb_gam_challenge_log',
					array(
						'user_id'      => $user_id,
						'challenge_id' => $id,
						'progress'     => max( 1, (int) $challenge['target'] ),
						'completed_at' => gmdate( 'Y-m-d H:i:s', $when ),
						'created_at'   => gmdate( 'Y-m-d H:i:s', $at( 0.55 ) ),
					),
					array( '%d', '%d', '%d', '%s', '%s' )
				);
			}
			$created['challenges'][] = $id;
		}
		ChallengeEngine::bust_action_cache();

		foreach ( $who as $user_id ) {
			LevelEngine::get_level_for_user( $user_id ); // Stores the level the points earn.
		}
		LeaderboardEngine::write_snapshot();
		LeaderboardEngine::invalidate_cache();
		return $created;
	}

	/**
	 * Put one demo award in the points history.
	 *
	 * @param string $key    Its source_key.
	 * @param string $action Action id.
	 * @param int    $user   Member.
	 * @param int    $points Points.
	 * @param int    $object Row it belongs to.
	 * @param int    $when   When, UTC.
	 * @return void
	 */
	private static function record( string $key, string $action, int $user, int $points, int $object, int $when ): void {
		ImportService::ingest(
			array(
				array(
					'action_id'   => $action,
					'user_id'     => $user,
					'points'      => $points,
					'object_id'   => $object,
					'occurred_at' => gmdate( 'c', $when ),
					'source_key'  => $key,
				),
			),
			false
		);
	}

	/**
	 * Take out everything the demo added.
	 *
	 * The rows found through events go before the events, so an interrupted removal can run again.
	 *
	 * @return array{removed:array<string,int>, counts:array<string,int>, present:bool}|WP_Error
	 */
	public static function remove(): array|WP_Error {
		global $wpdb;
		$before = self::counts();

		foreach ( self::object_ids( 'kudos' ) as $id ) {
			$wpdb->delete( $wpdb->prefix . 'wb_gam_kudos', array( 'id' => $id ), array( '%d' ) );
		}
		self::remove_challenges();

		// Events, the points they gave and the badges: the same undo an import has.
		$state = array(
			'phase'             => 'undo_levels',
			'status'            => 'running',
			'created_level_ids' => array(),
			'undone'            => array(
				'events'        => 0,
				'points_rows'   => 0,
				'badges'        => 0,
				'levels'        => 0,
				'unrecoverable' => 0,
				'negative'      => array(),
			),
		);
		try {
			while ( ! in_array( $state['status'], array( 'undone', 'failed' ), true ) ) {
				ImportUndo::step( self::class, $state );
			}
		} catch ( \RuntimeException $e ) {
			return new WP_Error( 'wb_gam_demo_not_removed', __( 'Part of the demo could not be removed. Try again.', 'wb-gamification' ), array( 'status' => 500 ) );
		}

		require_once ABSPATH . 'wp-admin/includes/user.php';
		if ( is_multisite() ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
		}
		foreach ( self::member_ids() as $id ) {
			if ( get_current_user_id() === $id ) {
				continue;
			}
			if ( ! is_multisite() ) {
				wp_delete_user( $id );
			} elseif ( array_diff( array_keys( get_blogs_of_user( $id, true ) ), array( get_current_blog_id() ) ) ) {
				remove_user_from_blog( $id, get_current_blog_id() ); // Another site took the account on.
			} else {
				wpmu_delete_user( $id );
			}
		}
		LeaderboardEngine::write_snapshot();
		LeaderboardEngine::invalidate_cache();

		$after   = self::counts();
		$removed = array();
		foreach ( $before as $kind => $many ) {
			$removed[ $kind ] = max( 0, $many - $after[ $kind ] );
		}
		return array(
			'removed' => $removed,
			'counts'  => $after,
			'present' => array_sum( $after ) > 0,
		);
	}

	/**
	 * Take out the demo's challenges and who did them. Before their events go: those are what finds them.
	 *
	 * @return void
	 */
	public static function remove_challenges(): void {
		global $wpdb;
		foreach ( self::object_ids( 'challenge' ) as $id ) {
			$wpdb->delete( $wpdb->prefix . 'wb_gam_challenge_log', array( 'challenge_id' => $id ), array( '%d' ) );
			$wpdb->delete( $wpdb->prefix . 'wb_gam_challenges', array( 'id' => $id ), array( '%d' ) );
		}
		ChallengeEngine::bust_action_cache();
	}

	/**
	 * What seed answers.
	 *
	 * @param bool                                  $dry_run Nothing was written.
	 * @param array<string, array<int, int|string>> $created Ids added, by kind.
	 * @param array<string, int>                    $counts  How much of each kind there is, or would be added.
	 * @param string[]                              $notes   What the owner should know.
	 * @return array<string, mixed>
	 */
	private static function answer( bool $dry_run, array $created, array $counts, array $notes ): array {
		unset( $created['activity'] ); // Events have no number; counts has how many.
		return array(
			'dry_run'   => $dry_run,
			'created'   => array_filter( $created ),
			'counts'    => $counts,
			'next_step' => null,
			'notes'     => $notes,
		);
	}

	/**
	 * The note when nobody is there to earn anything.
	 *
	 * @return string
	 */
	private static function nobody(): string {
		return __( 'There is nobody to give points to. Ask for members, or send people.', 'wb-gamification' );
	}

	/**
	 * A 400.
	 *
	 * @param string $message What is wrong.
	 * @return WP_Error
	 */
	private static function refuse( string $message ): WP_Error {
		return new WP_Error( 'wb_gam_bad_demo', $message . ' ' . __( 'Nothing was added.', 'wb-gamification' ), array( 'status' => 400 ) );
	}
}
