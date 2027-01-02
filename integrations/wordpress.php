<?php
/**
 * WB Gamification - WordPress Core Integration Manifest
 *
 * Auto-loaded by ManifestLoader. No dependency on WB Gamification at load time.
 *
 * Trigger flags:
 *   standalone_only: false - always active regardless of BuddyPress.
 *   standalone_only: true  - skipped when BuddyPress is active (BP covers the same event).
 *   supersedes: [id, ...]  - when this trigger is registered, the listed trigger
 *                            ids are dropped from the registry so the same
 *                            real-world event isn't awarded twice. Resolved by
 *                            ManifestLoader regardless of manifest load order.
 *
 * Design note (badge auto-award on BuddyPress sites):
 *   Publishing a blog post and commenting on a post are CORE WordPress events.
 *   BuddyPress activity-stream updates/comments (`bp_activity_update`,
 *   `bp_activity_comment`) are a DIFFERENT event class and do NOT cover them.
 *   Marking these triggers `standalone_only: true` left the default badges that
 *   count `wp_publish_post` / `wp_leave_comment` (first_post, prolific_writer,
 *   content_creator, first_comment, engaged_reader) permanently dead on every
 *   BuddyPress site, because the actions they count were never registered.
 *   These triggers are therefore always-on. The only genuine overlap is BP
 *   Member Blog's `bp_publish_post` (also on a published `post`), resolved via
 *   `wp_publish_post`'s `supersedes` so there is no double-award.
 *
 * @package WB_Gamification
 */

defined( 'ABSPATH' ) || exit;

// A comment is approved when it is posted or later from moderation, and a trigger listens to one hook.
// Back from the trash or spam is not an approval: the award taken on the way out is given back
// (restore_on), so it is not paid a second time.
add_action(
	'comment_post',
	static function ( $comment_id, $approved ): void {
		do_action( 'wb_gam_comment_posted', (int) $comment_id, $approved );
		if ( 1 === (int) $approved ) {
			do_action( 'wb_gam_comment_approved', (int) $comment_id );
		}
	},
	10,
	2
);
// A comment sent through the REST API (an app, a headless site) never fires comment_post.
// Only the writer's own comment counts: an import or an admin writing for someone else earns nothing.
add_action(
	'rest_after_insert_comment',
	static function ( $comment, $request, $creating ): void {
		$comment = $creating && $comment instanceof \WP_Comment ? get_comment( (int) $comment->comment_ID ) : null;
		if ( ! $comment || (int) $comment->user_id !== get_current_user_id() || 1 !== (int) $comment->comment_approved ) {
			return;
		}
		// Approved by the request itself: paid as approved from moderation, not a second time.
		if ( ! \WBGam\Engine\PointsEngine::was_paid_for_object( (int) $comment->user_id, 'wp_comment_approved', (int) $comment->comment_ID ) ) {
			do_action( 'wb_gam_comment_posted', (int) $comment->comment_ID, 1 );
		}
		do_action( 'wb_gam_comment_approved', (int) $comment->comment_ID );
	},
	10,
	3
);
add_action(
	'transition_comment_status',
	static function ( $new_status, $old_status, $comment ): void {
		if ( 'approved' === $new_status && ! in_array( $old_status, [ 'approved', 'trash', 'spam' ], true ) ) {
			do_action( 'wb_gam_comment_approved', (int) $comment->comment_ID );
		}
	},
	10,
	3
);

return [
	'plugin'   => 'WordPress',
	'version'  => '1.0.0',
	'triggers' => [

		// ── Always-on triggers (Standalone + Community + Full) ──────────────

		[
			'id'              => 'wp_user_register',
			'label'           => static fn(): string => __( 'Join the site', 'wb-gamification' ),
			'description'     => static fn(): string => __( 'Awarded once when a user registers.', 'wb-gamification' ),
			'hook'            => 'user_register',
			'user_callback'   => fn( int $user_id ) => $user_id,
			'permanent'       => 'A sign-up. Deleting the member removes their points with them.',
			'default_points'  => 15,
			'category'        => 'wordpress',
			'icon'            => 'icon-users',
			'repeatable'      => false,
			'standalone_only' => false,
		],

		[
			'id'              => 'wp_first_login',
			'label'           => static fn(): string => __( 'Log in for the first time', 'wb-gamification' ),
			'description'     => static fn(): string => __( 'Awarded once on the very first login.', 'wb-gamification' ),
			'hook'            => 'wp_login',
			'user_callback'   => fn( string $user_login, \WP_User $user ) => $user->ID,
			'permanent'       => 'A first login cannot be undone.',
			'default_points'  => 10,
			'category'        => 'wordpress',
			'icon'            => 'icon-lock',
			'repeatable'      => false,
			'standalone_only' => false,
		],

		[
			'id'              => 'wp_profile_complete',
			'label'           => static fn(): string => __( 'Complete WordPress profile', 'wb-gamification' ),
			'description'     => static fn(): string => __( 'Awarded once when a member adds a bio to their WordPress profile.', 'wb-gamification' ),
			// personal_options_update fires before the bio is saved; this fires after.
			'hook'            => 'profile_update',
			'user_callback'   => function ( int $user_id ): int {
				return get_user_meta( $user_id, 'description', true ) ? $user_id : 0;
			},
			'permanent'       => 'A one-time profile milestone.',
			'default_points'  => 10,
			'category'        => 'wordpress',
			'icon'            => 'icon-user',
			'repeatable'      => false,
			'standalone_only' => false,
		],

		[
			'id'              => 'wp_post_receives_comment',
			'label'           => static fn(): string => __( 'Receive a comment on a post', 'wb-gamification' ),
			'description'     => static fn(): string => __( 'Post author earns points when a comment on their content is approved.', 'wb-gamification' ),
			'hook'            => 'wb_gam_comment_approved',
			'once_per_object' => static fn( int $comment_id ): int => $comment_id,
			'user_callback'   => function ( int $comment_id ): int {
				$comment = get_comment( $comment_id );
				if ( ! $comment ) {
					return 0;
				}
				// Skip product reviews - WooCommerce manifest handles those separately.
				$post = get_post( (int) $comment->comment_post_ID );
				if ( ! $post ) {
					return 0;
				}
				if ( 'product' === $post->post_type ) {
					return 0;
				}
				// Commenting on your own post earns nothing.
				if ( (int) $comment->user_id === (int) $post->post_author ) {
					return 0;
				}
				// Member Blog pays the author for comments on its posts (bpmb_post_commented),
				// with its own eligibility filter. Paying here too doubled every such comment.
				// It listens to comment_post only, so it pays only a comment approved as it is
				// posted; one approved later from moderation is paid here, or by no one.
				if ( doing_action( 'comment_post' )
					&& \WBGam\Engine\Registry::get_action( 'bpmb_post_commented' )
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Member Blog's own eligibility filter, read so both triggers agree on which posts it covers.
					&& apply_filters( 'bpmb_gamification_award_comment_for_post', 'post' === $post->post_type, $post ) ) {
					return 0;
				}
				return (int) $post->post_author;
			},
			'default_points'  => 3,
			'category'        => 'wordpress',
			'icon'            => 'icon-message-circle',
			'repeatable'      => true,
			// Rate-limit: comment_post can be spammed by a single commenter
			// hitting the same post repeatedly. Cap at 10 comment awards/day
			// per author so a coordinated comment-spam ring can't grind.
			'cooldown'        => 0,
			'daily_cap'       => 10,
			'async'           => false, // Awarded before a delete can arrive, so it can be reversed.
			...\WBGam\Engine\Registry::comment_object_hooks(),
			'standalone_only' => false,
		],

		// ── Core WordPress content triggers (always-on) ─────────────────────
		//
		// Core WordPress events with no BuddyPress equivalent (BP covers
		// activity-stream updates/comments, not blog posts or post comments),
		// so they register on BuddyPress sites too - otherwise the default
		// badges that count them (first_post, prolific_writer, content_creator,
		// first_comment, engaged_reader) are permanently dead on BP sites.

		[
			'id'              => 'wp_publish_post',
			'label'           => static fn(): string => __( 'Publish a blog post', 'wb-gamification' ),
			'description'     => static fn(): string => __( 'Awarded when the author publishes a post. Editing a published post earns nothing.', 'wb-gamification' ),
			// `transition_post_status` (not `publish_post`) because the
			// latter fires on every save where status ends as `publish` -
			// including edits - so authors re-earned 25pts on every
			// Update click. The transition hook gives us $new + $old so
			// we can scope to "left an unpublished state to become
			// published". Caught by audit/manifest.json (the awarded-points pipeline) §G9.
			'hook'            => 'transition_post_status',
			'user_callback'   => function ( string $new_status, string $old_status, $post ): int {
				if ( 'publish' !== $new_status || 'publish' === $old_status ) {
					return 0;
				}
				if ( ! ( $post instanceof \WP_Post ) || 'post' !== $post->post_type ) {
					return 0;
				}
				return (int) $post->post_author;
			},
			// One award per post while it is live: trashing or deleting it takes the points back, and
			// publishing it again (untrash returns a post to draft) earns again.
			'once_per_object' => static fn( string $new_status, string $old_status, $post ): int => $post instanceof \WP_Post ? (int) $post->ID : 0,
			...\WBGam\Engine\Registry::post_object_hooks( 'post' ),
			'default_points'  => 25,
			'category'        => 'wordpress',
			'icon'            => 'icon-file-text',
			'repeatable'      => true,
			'async'           => false,
			'standalone_only' => false,
			// BP Member Blog's `bp_publish_post` awards on the same published
			// `post`. This canonical core trigger supersedes it so a publish
			// on a BuddyPress site awards once, not twice.
			'supersedes'      => array( 'bp_publish_post' ),
		],

		[
			'id'              => 'wp_first_post',
			'label'           => static fn(): string => __( 'Publish your first post', 'wb-gamification' ),
			'description'     => static fn(): string => __( 'Awarded once, when the author publishes their first post.', 'wb-gamification' ),
			// Same transition_post_status pattern as wp_publish_post.
			// Without this fix, the first-post check also re-ran on every
			// update because `count_user_posts` returned 1 for a single
			// post under repeated edits, so the engine would attempt to
			// award again - `repeatable: false` would correctly veto
			// after the first, but every subsequent update wasted a
			// rate-limit/manifest evaluation cycle. The transition gate
			// stops the wasted work at the integration boundary.
			'hook'            => 'transition_post_status',
			'user_callback'   => function ( string $new_status, string $old_status, $post ): int {
				if ( 'publish' !== $new_status || 'publish' === $old_status ) {
					return 0;
				}
				if ( ! ( $post instanceof \WP_Post ) || 'post' !== $post->post_type ) {
					return 0;
				}
				$author_id  = (int) $post->post_author;
				$post_count = (int) count_user_posts( $author_id, 'post' );
				return 1 === $post_count ? $author_id : 0;
			},
			'once_per_object' => static fn( string $new_status, string $old_status, $post ): int => $post instanceof \WP_Post ? (int) $post->ID : 0,
			...\WBGam\Engine\Registry::post_object_hooks( 'post' ),
			'async'           => false,
			'default_points'  => 20,
			'category'        => 'wordpress',
			'icon'            => 'icon-star',
			'repeatable'      => false,
			'standalone_only' => false,
		],

		[
			'id'              => 'wp_leave_comment',
			'label'           => static fn(): string => __( 'Leave a comment', 'wb-gamification' ),
			'description'     => static fn(): string => __( 'Commenter earns points when their approved comment is posted.', 'wb-gamification' ),
			'hook'            => 'wb_gam_comment_posted',
			'user_callback'   => function ( int $comment_id, int|string $approved ): int {
				if ( 1 !== (int) $approved ) {
					return 0;
				}
				$comment = get_comment( $comment_id );
				if ( ! $comment || empty( $comment->user_id ) ) {
					return 0;
				}
				// Skip product reviews - WooCommerce manifest handles those separately.
				$post = get_post( (int) $comment->comment_post_ID );
				if ( $post && 'product' === $post->post_type ) {
					return 0;
				}
				return (int) $comment->user_id;
			},
			'once_per_object' => static fn( $comment_id ): int => (int) $comment_id,
			...\WBGam\Engine\Registry::comment_object_hooks(),
			// Commenting on your own post earns nothing.
			'owner_callback'  => static fn( $comment_id ): int => (int) get_post_field( 'post_author', (int) get_comment( (int) $comment_id )?->comment_post_ID ),
			'default_points'  => 5,
			'category'        => 'wordpress',
			'icon'            => 'icon-message-square',
			'repeatable'      => true,
			'cooldown'        => 60,
			'async'           => false,
			'standalone_only' => false,
		],

		[
			'id'              => 'wp_comment_approved',
			'label'           => static fn(): string => __( 'Get a comment approved from moderation', 'wb-gamification' ),
			'description'     => static fn(): string => __( 'Awarded when a previously pending comment gets approved.', 'wb-gamification' ),
			'hook'            => 'transition_comment_status',
			// A comment approved from moderation is still a comment: it counts toward the
			// comment badges and challenges that name wp_leave_comment (card 10570384309).
			'counts_as'       => 'wp_leave_comment',
			'user_callback'   => function ( string $new_status, string $old_status, \WP_Comment $comment ): int {
				// Back from the trash or spam is a restore (restore_on), not a moderation approval.
				if ( 'approved' !== $new_status || in_array( $old_status, [ 'approved', 'trash', 'spam' ], true ) ) {
					return 0;
				}
				// Skip product reviews - WooCommerce manifest handles those separately.
				$post = get_post( (int) $comment->comment_post_ID );
				if ( $post && 'product' === $post->post_type ) {
					return 0;
				}
				// Paid when it was posted, then unapproved: that award comes back (restore_on), not a second one.
				if ( \WBGam\Engine\PointsEngine::was_paid_for_object( (int) $comment->user_id, 'wp_leave_comment', (int) $comment->comment_ID ) ) {
					return 0;
				}
				return (int) $comment->user_id;
			},
			'once_per_object' => static fn( string $new_status, string $old_status, \WP_Comment $comment ): int => (int) $comment->comment_ID,
			...\WBGam\Engine\Registry::comment_object_hooks(),
			'owner_callback'  => static fn( $new_status, $old_status, $comment ): int => $comment instanceof \WP_Comment ? (int) get_post_field( 'post_author', (int) $comment->comment_post_ID ) : 0,
			'default_points'  => 5,
			'category'        => 'wordpress',
			'icon'            => 'icon-circle-check',
			'repeatable'      => true,
			'async'           => false,
			'standalone_only' => false,
		],

	],
];
