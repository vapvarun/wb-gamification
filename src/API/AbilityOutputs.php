<?php
/**
 * What each ability answers, as JSON schemas.
 *
 * What is named has the type given here. A row of a list holds only the named fields.
 *
 * @package WB_Gamification
 * @since   1.7.3
 */

namespace WBGam\API;

defined( 'ABSPATH' ) || exit;

/**
 * Output schemas for AbilitiesRegistration.
 */
final class AbilityOutputs {

	/**
	 * Output schema per ability, without the "wb-gamification/" prefix.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		$text      = array( 'type' => 'string' );
		$maybe     = array( 'type' => array( 'string', 'null' ) );
		$int       = array( 'type' => 'integer' );
		$maybe_int = array( 'type' => array( 'integer', 'null' ) );
		$number    = array( 'type' => array( 'number', 'null' ) );
		$flag      = array( 'type' => 'boolean' );
		$any_map   = array( 'type' => array( 'object', 'array' ) ); // PHP sends an empty map as [].
		$words     = self::items( $text );
		$counts    = array(
			'type'                 => 'object',
			'additionalProperties' => $int,
		);
		$value     = array( 'type' => array( 'boolean', 'integer', 'string', 'array', 'null' ) );

		$level       = array(
			'id'         => $int,
			'name'       => $text,
			'min_points' => $int,
			'icon_url'   => $maybe,
		);
		$maybe_level = array( 'type' => array( 'object', 'null' ) ) + self::of( $level );
		$badge       = array(
			'id'            => $text,
			'name'          => $text,
			'description'   => $maybe,
			'image_url'     => $maybe,
			'category'      => $maybe,
			'is_credential' => $flag,
			'validity_days' => $maybe_int,
			'closes_at'     => $maybe,
			'max_earners'   => $maybe_int,
			'earned_at'     => $maybe,
			'expires_at'    => $maybe,
			'rarity_pct'    => $number,
		);
		$badge       = self::of( $badge, array( 'id', 'name' ) );
		$challenge   = self::of(
			array(
				'id'           => $int,
				'title'        => $text,
				'action_id'    => $text,
				'target'       => $int,
				'bonus_points' => $int,
				'starts_at'    => $maybe,
				'ends_at'      => $maybe,
				'status'       => $text,
				'progress'     => $int,
				'completed'    => $flag,
			),
			array( 'id', 'title', 'action_id', 'target' )
		);
		$preferences = self::of(
			array(
				'leaderboard_opt_out' => $flag,
				'show_rank'           => $flag,
				'notification_mode'   => $text,
				'timezone'            => $text,
			),
			array( 'leaderboard_opt_out', 'show_rank', 'notification_mode' )
		);
		$pay         = self::of(
			array(
				'action_id'  => $text,
				'enabled'    => $flag,
				'points'     => $int,
				'point_type' => $text,
				'previous'   => $any_map,
			)
		);
		$award       = self::of(
			array(
				'awarded'    => $flag,
				'debited'    => $flag,
				'user_id'    => $int,
				'points'     => $int,
				'point_type' => $text,
				'reason'     => $text,
			),
			array( 'awarded', 'user_id', 'points' )
		);
		$keys        = self::of(
			array(
				'items'    => self::items(
					self::of(
						array(
							'id'        => $int,
							'label'     => $text,
							'site_id'   => $maybe,
							'last_used' => $maybe,
						),
						array( 'id', 'label' )
					)
				),
				'total'    => $int,
				'pages'    => $int,
				'has_more' => $flag,
			)
		);
		$deleted     = self::of( array( 'deleted' => $flag ) );
		$setup       = array(
			'complete' => $flag,
			'steps'    => self::items(
				self::of(
					array(
						'id'       => $text,
						'label'    => $text,
						'required' => $flag,
						'done'     => $flag,
						'missing'  => $text,
						'where'    => $text,
					),
					array( 'id', 'label', 'required', 'done' )
				)
			),
		);
		$named       = array(
			'id'    => $text,
			'label' => $text,
		);

		return array(
			'read-leaderboard'     => self::of(
				array(
					'period'      => $text,
					'rows'        => self::items(
						self::of(
							array(
								'rank'         => $int,
								'user_id'      => $int,
								'display_name' => $text,
								'avatar_url'   => $text,
								'points'       => $int,
							),
							array( 'rank', 'user_id', 'points' )
						)
					),
					'total'       => $maybe_int,
					'has_more'    => $flag,
					'next_cursor' => $maybe,
				),
				array( 'period', 'rows' )
			),
			'read-member'          => self::of(
				array(
					'id'             => $int,
					'display_name'   => $text,
					'points'         => $int,
					'level'          => $maybe_level,
					'badges_count'   => $int,
					'points_by_type' => $any_map,
					'preferences'    => $preferences,
				),
				array( 'id', 'display_name', 'points' )
			),
			'read-badges'          => self::listing( $badge ),
			'read-challenges'      => self::listing( $challenge ),
			'read-actions'         => self::listing(
				self::of(
					array(
						'id'             => $text,
						'label'          => $text,
						'description'    => $text,
						'category'       => $text,
						'points'         => $int,
						'default_points' => $int,
						'enabled'        => $flag,
						'cooldown'       => $int,
						'daily_cap'      => $int,
						'weekly_cap'     => $int,
					),
					array( 'id', 'label', 'points', 'enabled' )
				)
			),
			'read-member-badges'   => self::listing( $badge ),
			'read-member-streak'   => self::of(
				array(
					'current_streak' => $int,
					'longest_streak' => $int,
					'last_active'    => $maybe,
					'milestones'     => self::items( $int ),
				),
				array( 'current_streak', 'longest_streak' )
			),
			'submit-event'         => self::of(
				array(
					'processed' => $flag,
					'event_id'  => $maybe,
				)
			),
			'award-points'         => $award,
			'deduct-points'        => $award,
			'give-kudos'           => self::of(
				array(
					'success'         => $flag,
					'receiver_id'     => $int,
					'daily_remaining' => $int,
					'can_send'        => $flag,
				),
				array( 'success', 'receiver_id' )
			),
			'read-member-points'   => self::of(
				array(
					'total'   => $int,
					'by_type' => $any_map,
					'history' => self::items(
						self::of(
							array(
								'id'         => $int,
								'action_id'  => $text,
								'label'      => $maybe,
								'message'    => $maybe,
								'points'     => $int,
								'point_type' => $maybe,
								'created_at' => $text,
							)
						)
					),
				),
				array( 'total' )
			),
			'read-member-level'    => self::of(
				array(
					'points'        => $int,
					'earned_points' => $int,
					'current'       => $maybe_level,
					'next'          => $maybe_level,
					'progress_pct'  => $number,
				),
				array( 'points', 'current', 'next' )
			),
			'read-member-history'  => self::listing(
				self::of(
					array(
						'id'         => $text,
						'action_id'  => $text,
						'label'      => $text,
						'object_id'  => $maybe_int,
						'created_at' => $text,
					),
					array( 'id', 'action_id', 'created_at' )
				)
			),
			'read-my-rank'         => self::of(
				array(
					'user_id'        => $int,
					'period'         => $text,
					'rank'           => $maybe_int,
					'points'         => $int,
					'points_to_next' => $maybe_int,
				),
				array( 'user_id', 'rank', 'points' )
			),
			'read-my-kudos'        => self::of(
				array(
					'user_id'         => $int,
					'received_total'  => $int,
					'daily_limit'     => $int,
					'sent_today'      => $int,
					'daily_remaining' => $int,
					'can_send'        => $flag,
				),
				array( 'user_id', 'received_total' )
			),
			'read-my-visibility'   => $preferences,
			'set-my-visibility'    => $preferences,
			'manage-my-visibility' => $preferences,
			'list-rewards'         => self::of(
				array(
					'items'            => self::items(
						self::of(
							array(
								'id'          => $int,
								'title'       => $text,
								'points_cost' => $int,
								'point_type'  => $maybe,
								'reward_type' => $text,
								'stock'       => $maybe_int,
								'is_active'   => $flag,
							),
							array( 'id', 'title', 'points_cost' )
						)
					),
					'current_balance'  => $int,
					'balances_by_type' => $any_map,
				),
				array( 'items' )
			),
			'redeem-reward'        => self::of(
				array(
					'success'       => $flag,
					'redemption_id' => $maybe_int,
					'coupon_code'   => $maybe,
				)
			),
			'read-my-redemptions'  => self::listing(
				self::of(
					array(
						'id'          => $int,
						'title'       => $text,
						'reward_type' => $text,
						'points_cost' => $int,
						'status'      => $text,
						'coupon_code' => $maybe,
						'created_at'  => $text,
					),
					array( 'id' )
				)
			),
			'read-levels'          => self::listing( self::of( $level + array( 'sort_order' => $int ), array( 'id', 'name', 'min_points' ) ) ),
			'create-badge'         => $badge,
			'update-badge'         => $badge,
			'delete-badge'         => $deleted,
			'manage-badges'        => self::either( $badge ),
			'list-api-keys'        => $keys,
			'create-api-key'       => self::of( array( 'label' => $text ) ),
			'revoke-api-key'       => self::of(
				array(
					'id'     => $int,
					'active' => $flag,
				),
				array( 'id', 'active' )
			),
			'delete-api-key'       => $deleted,
			'manage-api-keys'      => self::of( array( 'label' => $text ) ),
			'change-action'        => $pay,
			'reset-action'         => $pay,
			'set-action'           => $pay,
			'award-badge'          => self::of(
				array(
					'awarded'  => $flag,
					'badge_id' => $text,
					'user_id'  => $int,
					'message'  => $text,
				),
				array( 'awarded', 'badge_id', 'user_id' )
			),
			'create-challenge'     => $challenge,
			'end-challenge'        => $deleted,

			'describe'             => self::of(
				array(
					'name'              => $text,
					'summary'           => $text,
					'version'           => $text,
					'pro_active'        => $flag,
					'license'           => array(
						'type' => 'string',
						'enum' => array( 'not_needed', 'valid', 'missing' ),
					),
					'does'              => $words,
					'demo_kinds'        => self::items(
						self::of(
							$named + array(
								'default' => $int,
								'max'     => $int,
							),
							array( 'id', 'label', 'default' )
						)
					),
					'settings_sections' => self::items( self::of( $named, array( 'id', 'label' ) ) ),
					'needs'             => $words,
				),
				array( 'name', 'summary', 'version', 'pro_active', 'license', 'does', 'demo_kinds', 'settings_sections', 'needs' )
			),
			'get-settings'         => self::of(
				array(
					'settings' => self::items(
						self::of(
							$named + array(
								'description' => $text,
								'section'     => $text,
								'where'       => $text,
								'type'        => $text,
								'value'       => $value,
								'default'     => $value,
								'editable'    => $flag,
								'choices'     => self::items(
									self::of(
										array(
											'value' => $text,
											'label' => $text,
										)
									)
								),
								'min'         => $int,
								'max'         => $int,
							),
							array( 'id', 'label', 'section', 'where', 'type', 'value', 'editable' )
						)
					),
					'total'    => $int,
					'pages'    => $int,
					'has_more' => $flag,
					'sections' => self::items( self::of( $named + array( 'count' => $int ) ) ),
				),
				array( 'settings', 'total', 'sections' )
			),
			'update-settings'      => self::of(
				array(
					'dry_run'  => $flag,
					'changed'  => $int,
					'settings' => self::items(
						self::of(
							$named + array(
								'old'     => $value,
								'new'     => $value,
								'changed' => $flag,
								'confirm' => $flag,
							),
							array( 'id', 'old', 'new', 'changed' )
						)
					),
				),
				array( 'dry_run', 'changed', 'settings' )
			),
			'get-setup-state'      => self::of( $setup, array( 'complete', 'steps' ) ),
			'run-setup'            => self::of(
				array(
					'dry_run'  => $flag,
					'saved'    => $words,
					'kept'     => $words,
					'page'     => $flag,
					'launched' => $flag,
				) + $setup,
				array( 'dry_run', 'saved', 'kept', 'complete', 'steps' )
			),
			'get-demo-state'       => self::of(
				array(
					'present'   => $flag,
					'complete'  => $flag,
					'next_step' => $maybe,
					'counts'    => $counts,
					'build'     => $text,
				),
				array( 'present', 'complete', 'next_step', 'counts' )
			),
			'seed-demo'            => self::of(
				array(
					'dry_run'   => $flag,
					'created'   => array(
						'type'                 => 'object',
						'additionalProperties' => self::items( array( 'type' => array( 'integer', 'string' ) ) ),
					),
					'counts'    => $counts,
					'next_step' => $maybe,
					'notes'     => $words,
				),
				array( 'dry_run', 'created', 'counts', 'next_step', 'notes' )
			),
			'remove-demo'          => self::of(
				array(
					'removed' => $counts,
					'counts'  => $counts,
					'present' => $flag,
				),
				array( 'removed', 'counts', 'present' )
			),
			'launch'               => self::of(
				array(
					'ok'   => $flag,
					'live' => $flag,
				),
				array( 'ok', 'live' )
			),
			'export-settings'      => self::of(
				array(
					'plugin'      => $text,
					'version'     => $text,
					'exported_at' => $text,
					'options'     => $any_map,
				),
				array( 'plugin', 'options' )
			),
			'import-settings'      => self::of(
				array(
					'ok'      => $flag,
					'applied' => $int,
					'skipped' => $int,
				),
				array( 'ok', 'applied' )
			),
		);
	}

	/**
	 * An object.
	 *
	 * @param array<string, array<string, mixed>> $properties What it holds.
	 * @param string[]                            $required   What is always there.
	 * @return array<string, mixed>
	 */
	public static function of( array $properties, array $required = array() ): array {
		$schema = array(
			'type'       => 'object',
			'properties' => $properties,
		);
		if ( $required ) {
			$schema['required'] = $required;
		}
		return $schema;
	}

	/**
	 * A list of one kind of thing.
	 *
	 * @param array<string, mixed> $schema One of them.
	 * @return array<string, mixed>
	 */
	public static function items( array $schema ): array {
		return array(
			'type'  => 'array',
			'items' => $schema,
		);
	}

	/**
	 * What a route that answers a bare list becomes: items, and the total when the route counts.
	 *
	 * @param array<string, mixed> $schema One item.
	 * @return array<string, mixed>
	 */
	public static function listing( array $schema ): array {
		return self::of(
			array(
				'items' => self::items( $schema ),
				'total' => array( 'type' => 'integer' ),
			),
			array( 'items' )
		);
	}

	/**
	 * One of them, or a listing: what a deprecated ability that reads and writes answers.
	 *
	 * @param array<string, mixed> $schema One item.
	 * @return array<string, mixed>
	 */
	private static function either( array $schema ): array {
		return self::of( self::listing( $schema )['properties'] + $schema['properties'] );
	}
}
