<?php
/**
 * Refunds, imports, the demo and webhook keys, run for real against a database.
 *
 * It resets all progress and removes members, so only on a throwaway site:
 *   WB_GAM_DISPOSABLE_SITE=1 wp eval-file wp-content/plugins/wb-gamification/tests/Live/money-paths.php
 *
 * @package WB_Gamification
 */

use WBGam\Engine\Engine;
use WBGam\Engine\Event;
use WBGam\Engine\ImportService;
use WBGam\Engine\PointsEngine;
use WBGam\Engine\ProgressReset;
use WBGam\Engine\RedemptionEngine;
use WBGam\Services\DemoService;

if ( ! defined( 'WP_CLI' ) || '1' !== getenv( 'WB_GAM_DISPOSABLE_SITE' ) ) {
	echo "Refusing to run: this deletes site data. Set WB_GAM_DISPOSABLE_SITE=1 on a throwaway site.\n";
	exit( 2 );
}

global $wpdb;
$fail = 0;
$is   = static function ( $want, $got, string $what ) use ( &$fail ): void {
	$fail += $want === $got ? 0 : 1;
	WP_CLI::log( ( $want === $got ? '  PASS: ' : '  FAIL: ' ) . $what . ( $want === $got ? '' : ' - wanted ' . wp_json_encode( $want ) . ', got ' . wp_json_encode( $got ) ) );
};
$call = static function ( string $method, string $route, array $body = array() ): WP_REST_Response {
	$r = new WP_REST_Request( $method, '/wb-gamification/v1' . $route );
	$r->set_body_params( $body );
	return rest_do_request( $r );
};
$member = static fn(): int => (int) wp_insert_user( array( 'user_login' => 'm' . wp_generate_password( 10, false ), 'user_pass' => wp_generate_password(), 'user_email' => wp_generate_password( 10, false ) . '@example.test', 'role' => 'subscriber' ) );
$reward = static function ( string $type = 'custom', string $points = '' ) use ( $wpdb ): int {
	$wpdb->insert( "{$wpdb->prefix}wb_gam_redemption_items", array_filter( array( 'title' => 'Reward', 'points_cost' => 500, 'reward_type' => $type, 'is_active' => 1, 'point_type' => $points ), static fn( $v ) => '' !== $v ) );
	return (int) $wpdb->insert_id;
};
wp_set_current_user( 1 );
WBGam\Engine\Launch::set_live( true ); // Before launch only staff earn.
$rule = static function ( float $by ) use ( $wpdb ): void {
	$wpdb->query( "DELETE FROM {$wpdb->prefix}wb_gam_rules WHERE rule_type = 'points_multiplier'" );
	$wpdb->insert( "{$wpdb->prefix}wb_gam_rules", array( 'rule_type' => 'points_multiplier', 'target_id' => '', 'rule_config' => wp_json_encode( array( 'multiplier' => $by ) ), 'is_active' => 1 ) );
	wp_cache_delete( 'wb_gam_multiplier_rules', 'wb_gamification' );
};
$rule( 1 );

// Refunds.
foreach ( array( 2, 0.5 ) as $by ) {
	$who = $member();
	PointsEngine::award( $who, 'manual', 2000, 0, null, true );
	$had = PointsEngine::get_total( $who );
	$rule( $by );
	$order = RedemptionEngine::redeem( $who, $reward() );
	RedemptionEngine::refund( (int) $order['redemption_id'] );
	RedemptionEngine::refund( (int) $order['redemption_id'] );
	$is( $had, PointsEngine::get_total( $who ), "a refund with {$by}x gives back what was paid, once" );
	$rule( 1 );
}
$who = $member();
PointsEngine::award( $who, 'manual', 2000, 0, null, true );
$had = PointsEngine::get_total( $who );
$rule( 2 );
$order = RedemptionEngine::redeem( $who, $reward( 'free_product' ) );
$is( array( false, $had ), array( $order['success'], PointsEngine::get_total( $who ) ), 'a coupon that cannot be made costs and pays nothing' );
$before = PointsEngine::get_total( $who );
Engine::process( new Event( array( 'action_id' => 'streak_milestone', 'user_id' => $who, 'metadata' => array( 'points' => 10 ) ) ) );
$is( $before + 20, PointsEngine::get_total( $who ), 'what a member earns is still doubled' );

$order = RedemptionEngine::redeem( $who, $reward() );
$no    = static fn(): bool => false;
add_filter( 'wb_gam_user_can_earn', $no );
RedemptionEngine::refund( (int) $order['redemption_id'] );
remove_filter( 'wb_gam_user_can_earn', $no );
$is( $before + 20, PointsEngine::get_total( $who ), 'a member who may not earn still gets a refund' );

$order = RedemptionEngine::redeem( $who, $reward() );
add_filter( 'wb_gam_before_evaluate', $no );
$done = RedemptionEngine::refund( (int) $order['redemption_id'] );
remove_filter( 'wb_gam_before_evaluate', $no );
$again = RedemptionEngine::refund( (int) $order['redemption_id'] );
$is( array( false, true, $before + 20 ), array( $done['success'], $again['success'], PointsEngine::get_total( $who ) ), 'a refund that could not pay says so, and can be tried again' );

( new WBGam\Services\PointTypeService() )->create( array( 'slug' => 'coins', 'label' => 'Coins' ) );
PointsEngine::award( $who, 'manual', 1, 0, 'coins', true );
$coins = PointsEngine::get_total( $who, 'coins' );
$item  = $reward();
$order = RedemptionEngine::redeem( $who, $item );
$wpdb->update( "{$wpdb->prefix}wb_gam_redemption_items", array( 'point_type' => 'coins' ), array( 'id' => $item ) );
wp_cache_flush();
RedemptionEngine::refund( (int) $order['redemption_id'] );
$is( array( $before + 20, $coins ), array( PointsEngine::get_total( $who ), PointsEngine::get_total( $who, 'coins' ) ), 'a refund goes to the balance it was paid from' );

// Imports.
$rows = array( array( 'action_id' => 'wp_publish_post', 'user_id' => $who, 'points' => 25, 'occurred_at' => '2024-01-01T00:00:00Z', 'source_key' => 'live:1' ) );
$add  = static fn( array $meta ): array => $meta + array( 'remote' => 'a' );
add_filter( 'wb_gam_event_metadata', $add );
ImportService::ingest( $rows, false );
ImportService::ingest( $rows, false );
remove_filter( 'wb_gam_event_metadata', $add );
$is( $before + 45, PointsEngine::get_total( $who ), 'imported points are not multiplied, and a second import adds nothing' );

// The demo.
$demo = "SELECT COUNT(*) FROM {$wpdb->prefix}wb_gam_challenges";
$had  = (int) $wpdb->get_var( $demo );
DemoService::seed( array() );
$is( $had + 2, (int) $wpdb->get_var( $demo ), 'the demo adds two challenges' );
$held = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$held->get_var( "SELECT GET_LOCK('wb_gam_demo', 0)" );
$busy = DemoService::seed( array() );
$held->query( "SELECT RELEASE_LOCK('wb_gam_demo')" );
$is( 'wb_gam_demo_busy', is_wp_error( $busy ) ? $busy->get_error_code() : '', 'a second load at the same moment is refused' );
DemoService::remove();
$is( $had, (int) $wpdb->get_var( $demo ), 'and removing takes them out' );
$mine = wp_insert_user( array( 'user_login' => 'wbgam-demo-' . wp_rand( 1000, 999999 ), 'user_pass' => wp_generate_password(), 'user_email' => wp_generate_password( 10, false ) . '@example.test', 'role' => 'subscriber' ) );
DemoService::seed( array() );
ProgressReset::reset();
$is( $had, (int) $wpdb->get_var( $demo ), 'a progress reset takes the demo challenges out' );
DemoService::remove();
$is( array( false, true ), array( DemoService::state()['present'], is_int( $mine ) && (bool) get_userdata( $mine ) ), 'nothing is left, and an account that is not ours stays' );

// A webhook's key.
$hook = $call( 'POST', '/webhooks', array( 'url' => 'https://example.com/hook', 'events' => array( 'points_awarded' ), 'secret' => 'first-key-1234567' ) )->get_data();
$key  = static fn(): string => (string) $wpdb->get_var( "SELECT secret FROM {$wpdb->prefix}wb_gam_webhooks ORDER BY id DESC LIMIT 1" );
$id   = (int) ( $hook['id'] ?? 0 );
$call( 'POST', "/webhooks/{$id}", array( 'secret' => 'second-key-1234567' ) );
$is( 'second-key-1234567', $key(), 'a new key replaces the old one' );
$is( 400, $call( 'POST', "/webhooks/{$id}", array( 'secret' => 'short' ) )->get_status(), 'a short key is refused' );
$call( 'POST', "/webhooks/{$id}", array( 'secret' => '', 'is_active' => false ) );
$is( 'second-key-1234567', $key(), 'a blank key keeps the one there is' );

// A community challenge whose dates are emptied counts again (card 10634818268).
$table = "{$wpdb->prefix}wb_gam_community_challenges";
$wpdb->insert( $table, array( 'title' => 'No dates', 'target_count' => 5, 'target_action' => '*', 'bonus_points' => 10, 'status' => 'active' ) );
$id    = (int) $wpdb->insert_id;
$dates = static fn(): array => $wpdb->get_row( "SELECT starts_at, ends_at, bonus_points FROM {$table} WHERE id = {$id}", ARRAY_A );
$call( 'POST', "/community-challenges/{$id}", array( 'title' => 'Named', 'starts_at' => '', 'ends_at' => '' ) );
$now = $dates();
$is( array( true, 14, '10' ), array( abs( time() - strtotime( $now['starts_at'] . ' UTC' ) ) < 60, (int) round( ( strtotime( $now['ends_at'] . ' UTC' ) - time() ) / DAY_IN_SECONDS ), (string) $now['bonus_points'] ), 'empty dates become now and 14 days on' );
$call( 'POST', "/community-challenges/{$id}", array( 'starts_at' => '2026-01-01 00:00:00', 'ends_at' => '' ) );
$is( array( '2026-01-01 00:00:00', true ), array( $dates()['starts_at'], strtotime( $dates()['ends_at'] . ' UTC' ) > time() ), 'an early start does not end it at once' );
$was = $dates();
$call( 'POST', "/community-challenges/{$id}", array( 'title' => 'Only the name' ) );
$is( $was, $dates(), 'a new name keeps the dates' );

// A badge that would already have expired.
$badge = 'lasts-30-days';
$wpdb->insert( "{$wpdb->prefix}wb_gam_badge_defs", array( 'id' => $badge, 'name' => 'Lasts 30 days', 'validity_days' => 30 ) );
$who  = $member();
$told = 0;
add_action( 'wb_gam_badge_awarded', static function () use ( &$told ): void {
	++$told;
} );
$give = static fn( int $days ): int => $call( 'POST', "/badges/{$badge}/award", array( 'user_id' => $who, 'earned_at' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) )->get_status();
$is( array( 400, 0 ), array( $give( 365 ), $told ), 'a badge that has expired by then is refused and not announced' );
$is( array( 200, 1 ), array( $give( 10 ), $told ), 'one that still runs is given' );

// The list of excluded members says who is wrong.
$gone   = 99999999;
$answer = \WBGam\Services\SettingsService::update( array( 'wb_gam_excluded_users' => array( $who, $gone ) ) );
$is( array( true, false ), is_wp_error( $answer ) ? array( str_contains( $answer->get_error_message(), (string) $gone ), str_contains( $answer->get_error_message(), ": {$who}" ) ) : array(), 'the message names the missing member only' );

// Points an admin gives are the number they typed, also while points are doubled; what a member earns still doubles.
$who = $member();
$row = static fn( string $action ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM( points ) FROM {$wpdb->prefix}wb_gam_points WHERE user_id = %d AND action_id = %s", $who, $action ) );
$rule( 2 );
$call( 'POST', '/points/award', array( 'user_id' => $who, 'points' => 100 ) );
$is( 100, $row( 'manual_award' ), 'an admin gives 100 while points are doubled: 100 arrive' );
foreach ( array( 'my_campaign', 'wp_publish_post' ) as $name ) {
	( new \WBGam\CLI\PointsCommand() )->award( array( (string) $who ), array( 'points' => 100, 'action' => $name ) );
}
$is( 200, $row( 'manual' ), 'the points award command gives the number typed, also with the name of a real action' );
PointsEngine::award( $who, 'wb_gam_test_bonus', 10, 0, null, true );
$is( 20, $row( 'wb_gam_test_bonus' ), 'a bonus of 10 is still doubled' );
$rule( 1 );

// A kudos sent in a member's name keeps who sent it, also past the points limit; a member's own names nobody.
$giver = $member();
$other = $member();
$sends = static fn( int $as, array $body ): int => array( wp_set_current_user( $as ), $call( 'POST', '/kudos', $body )->get_status() )[1];
$last  = static fn(): array => \WBGam\Engine\KudosEngine::admin_list( 1 )[0];
$is( array( 201, 0 ), array( $sends( $giver, array( 'receiver_id' => $other ) ), $last()['sent_by'] ), 'a member sends their own kudos: nobody else is named' );
$wpdb->query( "UPDATE {$wpdb->prefix}wb_gam_kudos SET created_at = created_at - INTERVAL 1 MINUTE" );
$is( array( 201, 1, $giver ), array( $sends( 1, array( 'user_id' => $giver, 'receiver_id' => $other ) ), $last()['sent_by'], $last()['giver_id'] ), 'an admin sends one in their name, a repeat that earns no points: the admin is named' );
$is( 403, $sends( $other, array( 'user_id' => $giver, 'receiver_id' => 1 ) ), 'a member cannot send in another name' );
wp_set_current_user( 1 );
$is( false, str_contains( (string) wp_json_encode( $call( 'GET', '/kudos' )->get_data() ), 'sent_by' ), 'the public kudos list does not tell' );

WP_CLI::log( $fail ? "{$fail} failed" : 'All passed' );
exit( $fail ? 1 : 0 );
