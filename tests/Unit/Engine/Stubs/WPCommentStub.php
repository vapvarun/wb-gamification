<?php
/**
 * Minimal WP_Comment for unit tests that read a comment's type and approval.
 *
 * @package WB_Gamification
 */

if ( ! class_exists( 'WP_Comment' ) ) {
	/**
	 * Test double for core's WP_Comment.
	 */
	final class WP_Comment {

		/**
		 * Comment id, a string as core keeps it.
		 *
		 * @var string
		 */
		public $comment_ID = '0';

		/**
		 * Post the comment is on.
		 *
		 * @var string
		 */
		public $comment_post_ID = '0';

		/**
		 * Author's user id.
		 *
		 * @var string
		 */
		public $user_id = '0';

		/**
		 * Comment type.
		 *
		 * @var string
		 */
		public $comment_type = 'comment';

		/**
		 * Approval status.
		 *
		 * @var string
		 */
		public $comment_approved = '1';
	}
}
