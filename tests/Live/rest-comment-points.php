<?php
/**
 * A comment sent through the REST API earns what a website comment earns, once, and only
 * for the person who wrote it. Run on a test site: wp eval-file tests/Live/rest-comment-points.php
 *
 * @package WB_Gamification
 */

defined( 'ABSPATH' ) || exit( 1 );

$wb_gam_fail = array();
$wb_gam_ids  = array();
foreach ( array( 'writer', 'author', 'other' ) as $wb_gam_who ) {
	$wb_gam_ids[ $wb_gam_who ] = wp_insert_user( array( 'user_login' => 'live_' . $wb_gam_who . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => wp_rand() . '@example.test', 'role' => 'author' === $wb_gam_who ? 'administrator' : 'subscriber' ) );
}
$wb_gam_post = wp_insert_post( array( 'post_title' => 'Live', 'post_status' => 'publish', 'post_author' => $wb_gam_ids['author'] ) );
$wb_gam_sum  = static function ( int $user ): array {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare( "SELECT action_id, COUNT(*) AS n FROM {$wpdb->prefix}wb_gam_points WHERE user_id = %d AND action_id IN ( 'wp_leave_comment', 'wp_comment_approved', 'wp_post_receives_comment' ) GROUP BY action_id ORDER BY action_id", $user ), OBJECT_K ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
};
$wb_gam_send = static function ( int $as, array $params ) use ( $wb_gam_post ): int {
	wp_set_current_user( $as );
	$request = new WP_REST_Request( 'POST', '/wp/v2/comments' );
	$request->set_body_params( $params + array( 'post' => $wb_gam_post, 'content' => 'Live ' . wp_rand() ) );
	return rest_do_request( $request )->get_status();
};
$wb_gam_want = static function ( string $what, array $want, int $user ) use ( $wb_gam_sum, &$wb_gam_fail ): void {
	$got = array_map( static fn( $row ) => (int) $row->n, $wb_gam_sum( $user ) );
	if ( $got !== $want ) {
		$wb_gam_fail[] = $what . ': ' . wp_json_encode( $got );
	}
};

add_filter( 'comment_flood_filter', '__return_false', 99 );
add_filter( 'pre_comment_approved', static fn() => 0 );
$wb_gam_send( $wb_gam_ids['writer'], array() );
$wb_gam_want( 'a held comment earns nothing', array(), $wb_gam_ids['writer'] );

remove_all_filters( 'pre_comment_approved' );
add_filter( 'pre_comment_approved', static fn() => 1 );
$wb_gam_send( $wb_gam_ids['writer'], array() );
$wb_gam_want( 'the writer earns once', array( 'wp_leave_comment' => 1 ), $wb_gam_ids['writer'] );
$wb_gam_want( 'the post author earns once', array( 'wp_post_receives_comment' => 1 ), $wb_gam_ids['author'] );

$wb_gam_send( $wb_gam_ids['author'], array( 'author' => $wb_gam_ids['other'] ) );
$wb_gam_want( 'a comment written for someone else earns nothing', array(), $wb_gam_ids['other'] );

echo $wb_gam_fail ? 'FAIL ' . implode( "\nFAIL ", $wb_gam_fail ) . "\n" : "PASS\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_post( $wb_gam_post, true );
foreach ( $wb_gam_ids as $wb_gam_id ) {
	wp_delete_user( $wb_gam_id );
}
exit( $wb_gam_fail ? 1 : 0 );
