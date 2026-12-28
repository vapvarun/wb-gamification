<?php
/**
 * Abilities for what a site owner does on the Gamification admin screens.
 *
 * Each row runs the REST route its screen uses, so the rules, checks and hooks are the same.
 *
 * @package WB_Gamification
 * @since   1.7.3
 */

namespace WBGam\API;

defined( 'ABSPATH' ) || exit;

/**
 * Rows for AbilitiesRegistration.
 */
final class OwnerAbilities {

	// What a row does to the site: readonly, destructive, idempotent, open_world (it can lead to an email or a webhook call).
	private const READ    = array( true, false, true, false );
	private const CREATE  = array( false, false, false, false );
	private const UPDATE  = array( false, false, true, false );
	private const REMOVE  = array( false, true, true, false );
	private const NOTIFY  = array( false, false, true, true );
	private const OUTSIDE = array( false, false, false, true );

	/**
	 * Every row, without the "wb-gamification/" prefix.
	 *
	 * `ask` makes confirm: true required on a row that removes nothing. `route_confirm` passes it on to a route that has its own.
	 *
	 * @return array<string, array{label:string, description:string, path:string, method:string, parameters:array<string,mixed>, notes:array<int,bool>, output:array<string,mixed>, ask?:bool, route_confirm?:bool}>
	 */
	public static function all(): array {
		$text   = array( 'type' => 'string' );
		$maybe  = array( 'type' => array( 'string', 'null' ) );
		$int    = array( 'type' => 'integer' );
		$count  = array(
			'type'    => 'integer',
			'minimum' => 0,
		);
		$flag   = array( 'type' => 'boolean' );
		$map    = array( 'type' => array( 'object', 'array' ) ); // PHP sends an empty map as [].
		$must   = array( 'required' => true );
		$date   = $text + array(
			'maxLength'   => 32,
			'description' => 'UTC, such as 2026-10-01 09:30.',
		);
		$id     = static fn( string $from ): array => array(
			'id' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => $from,
				'required'    => true,
			),
		);
		$type   = $text + array( 'description' => 'Currency id, from list-point-types. The main one when left out.' );
		$page   = array(
			'page'     => $int + array( 'minimum' => 1 ),
			'per_page' => $int + array(
				'minimum' => 1,
				'maximum' => 100,
			),
		);
		$member = $id( 'WordPress user ID.' );

		$level      = array(
			'name'       => $text,
			'min_points' => $count + array( 'description' => 'Points a member needs to reach it.' ),
			'icon_url'   => $text,
		);
		$rule       = array(
			'rule_type'   => $text + array( 'enum' => array( 'badge_condition', 'points_multiplier' ) ),
			'target_id'   => $text + array( 'description' => 'Badge id for badge_condition, action id for points_multiplier.' ),
			'rule_config' => array(
				'type'        => 'object',
				'description' => 'The condition or multiplier. See list-rules for examples on this site.',
			),
			'is_active'   => $flag,
		);
		$currency   = array(
			'label'          => $text,
			'label_singular' => $text,
			'description'    => $text,
			'icon'           => $text,
			'is_default'     => $flag,
			'position'       => $int,
		);
		$slug       = array(
			'slug' => $text + $must + array(
				'pattern'     => '^[a-z0-9_-]+$',
				'description' => 'Currency id.',
			),
		);
		$conversion = array(
			'from_type'        => $text,
			'to_type'          => $text,
			'from_amount'      => $int + array( 'minimum' => 1 ),
			'to_amount'        => $int + array( 'minimum' => 1 ),
			'min_convert'      => $int + array( 'minimum' => 1 ),
			'cooldown_seconds' => $count,
			'max_per_day'      => $count + array( 'description' => '0 means no limit.' ),
		);
		$webhook    = array(
			'url'       => $text + array( 'description' => 'Full https:// address that receives the events.' ),
			'events'    => array(
				'type'  => 'array',
				'items' => $text,
			),
			'secret'    => $text + array( 'description' => 'Signing key. Made for you when left out.' ),
			'is_active' => $flag,
		);
		$challenge  = array(
			'title'        => $text,
			'bonus_points' => $count,
			'starts_at'    => $date,
			'ends_at'      => $date,
			'status'       => $text + array( 'enum' => array( 'active', 'inactive' ) ),
		);
		$solo       = $challenge + array(
			'action_id' => $text,
			'target'    => $int + array( 'minimum' => 1 ),
		);
		$together   = $challenge + array(
			'description'   => $text,
			'target_count'  => $int + array( 'minimum' => 1 ),
			'target_action' => $text + array( 'description' => 'Action id, or * for any action.' ),
		);
		$reward     = array(
			'title'         => $text,
			'description'   => $text,
			'points_cost'   => $int + array( 'minimum' => 1 ),
			'point_type'    => $type,
			'reward_type'   => $text + array( 'enum' => array( 'discount_pct', 'discount_fixed', 'free_shipping', 'free_product', 'wbcom_credits', 'custom' ) ),
			'reward_config' => array( 'type' => 'object' ),
			'stock'         => array( 'type' => array( 'integer', 'null' ) ),
			'stock_mode'    => $text + array( 'enum' => array( 'unlimited', 'limited' ) ),
			'is_active'     => $flag,
		);
		$notes      = array( 'notes' => $text + array( 'description' => 'Kept with the review.' ) );
		$source     = array(
			'source' => $text + $must + array(
				'pattern'     => '^[a-z]+$',
				'description' => 'Plugin to import from, from list-import-sources.',
			),
		);
		$needs      = static function ( array $fields, array $names ): array {
			foreach ( $names as $name ) {
				$fields[ $name ]['required'] = true;
			}
			return $fields;
		};

		$level_out                           = AbilityOutputs::of( array( 'id' => $int ) + $level, array( 'id', 'name', 'min_points' ) );
		$level_out['properties']['icon_url'] = $maybe;
		$rule_out                            = AbilityOutputs::of(
			array(
				'id'          => $int,
				'rule_type'   => $text,
				'target_id'   => $maybe,
				'rule_config' => $map,
				'is_active'   => $flag,
			),
			array( 'id', 'rule_type', 'is_active' )
		);
		$currency_out                        = AbilityOutputs::of(
			array(
				'slug'        => $text,
				'label'       => $text,
				'description' => $maybe,
				'icon'        => $maybe,
				'is_default'  => $flag,
				'position'    => $int,
			),
			array( 'slug', 'label' )
		);
		$conversion_out                      = AbilityOutputs::of( array( 'id' => $int ) + $conversion, array( 'id', 'from_type', 'to_type' ) );
		$webhook_out                         = AbilityOutputs::of(
			array(
				'id'        => $int,
				'url'       => $text,
				'events'    => AbilityOutputs::items( $text ),
				'is_active' => $flag,
				'secret'    => $text,
			),
			array( 'id', 'url', 'events' )
		);
		$solo_out                            = AbilityOutputs::of(
			array(
				'id'        => $int,
				'title'     => $text,
				'action_id' => $text,
				'target'    => $int,
				'status'    => $text,
			),
			array( 'id', 'title' )
		);
		$together_out                        = AbilityOutputs::of(
			array(
				'id'              => $int,
				'title'           => $text,
				'target_count'    => $int,
				'target_action'   => $text,
				'global_progress' => $int,
				'bonus_points'    => $int,
				'starts_at'       => $maybe,
				'ends_at'         => $maybe,
				'status'          => $text,
			),
			array( 'id', 'title' )
		);
		$reward_out                          = AbilityOutputs::of(
			array(
				'id'          => $int,
				'title'       => $text,
				'points_cost' => $int,
				'reward_type' => $text,
				'stock'       => array( 'type' => array( 'integer', 'null' ) ),
				'is_active'   => $flag,
			),
			array( 'id', 'title', 'points_cost' )
		);
		$order_out                           = AbilityOutputs::of(
			array(
				'success'       => $flag,
				'reason'        => $maybe,
				'redemption_id' => $int,
			),
			array( 'success', 'redemption_id' )
		);
		$review_out                          = AbilityOutputs::of(
			array(
				'user_id'   => array( 'type' => array( 'integer', 'string' ) ),
				'action_id' => $text,
				'status'    => $text,
			)
		);
		$streak_out                          = AbilityOutputs::of(
			array(
				'user_id'        => $int,
				'current_streak' => $int,
				'longest_streak' => $int,
			),
			array( 'user_id', 'current_streak' )
		);
		$roles_out                           = AbilityOutputs::of(
			array(
				'capabilities' => AbilityOutputs::items( $text ),
				'roles'        => $map,
			),
			array( 'capabilities', 'roles' )
		);
		$run_out                             = AbilityOutputs::of(
			array(
				'source'  => $text,
				'status'  => $text,
				'phase'   => $text,
				'percent' => $int,
				'totals'  => $map,
				'error'   => $text,
			)
		);
		$gone                                = AbilityOutputs::of( array( 'deleted' => $flag ), array( 'deleted' ) );

		return array(
			'create-level'               => self::row( __( 'Create a level', 'wb-gamification' ), 'Add a level members reach at a number of points.', '/levels', 'POST', $needs( $level, array( 'name', 'min_points' ) ), self::CREATE, $level_out ),
			'update-level'               => self::row( __( 'Change a level', 'wb-gamification' ), 'Change a level. Fields left out stay as they are.', '/levels/{id}', 'POST', $id( 'Level id, from read-levels.' ) + $level, self::UPDATE, $level_out ),
			'delete-level'               => self::row( __( 'Delete a level', 'wb-gamification' ), 'Delete a level. Members drop to the level below it. The starting level cannot be deleted.', '/levels/{id}', 'DELETE', $id( 'Level id, from read-levels.' ), self::REMOVE, $gone ),

			'list-rules'                 => self::row( __( 'List rules', 'wb-gamification' ), 'Badge conditions and point multipliers, paused ones included.', '/rules', 'GET', array_diff_key( $rule, array( 'rule_config' => 1 ) ), self::READ, AbilityOutputs::listing( $rule_out ) ),
			'create-rule'                => self::row( __( 'Create a rule', 'wb-gamification' ), 'Add a badge condition or a point multiplier.', '/rules', 'POST', $needs( $rule, array( 'rule_type', 'rule_config' ) ), self::CREATE, $rule_out ),
			'update-rule'                => self::row( __( 'Change a rule', 'wb-gamification' ), 'Change or pause a rule. Fields left out stay as they are.', '/rules/{id}', 'POST', $id( 'Rule id, from list-rules.' ) + $rule, self::UPDATE, $rule_out ),
			'delete-rule'                => self::row( __( 'Delete a rule', 'wb-gamification' ), 'Delete a rule. Badges and points already given stay.', '/rules/{id}', 'DELETE', $id( 'Rule id, from list-rules.' ), self::REMOVE, $gone ),

			'list-point-types'           => self::row( __( 'List currencies', 'wb-gamification' ), 'The kinds of points on this site.', '/point-types', 'GET', array(), self::READ, AbilityOutputs::listing( $currency_out ) ),
			'create-point-type'          => self::row( __( 'Create a currency', 'wb-gamification' ), 'Add a kind of points.', '/point-types', 'POST', $slug + $needs( $currency, array( 'label' ) ), self::CREATE, $currency_out ),
			'update-point-type'          => self::row( __( 'Change a currency', 'wb-gamification' ), 'Rename a currency, move it, or make it the main one. Fields left out stay as they are.', '/point-types/{slug}', 'POST', $slug + $currency, self::UPDATE, $currency_out ),
			'delete-point-type'          => self::row( __( 'Delete a currency', 'wb-gamification' ), 'Delete a currency. The main one cannot be deleted.', '/point-types/{slug}', 'DELETE', $slug, self::REMOVE, $gone ),

			'list-conversions'           => self::row( __( 'List conversion rates', 'wb-gamification' ), 'Which currencies members can exchange, and at what rate.', '/point-type-conversions', 'GET', array(), self::READ, AbilityOutputs::listing( $conversion_out ) ),
			'create-conversion'          => self::row( __( 'Create a conversion rate', 'wb-gamification' ), 'Let members exchange one currency for another.', '/point-type-conversions', 'POST', $needs( $conversion, array( 'from_type', 'to_type', 'from_amount', 'to_amount' ) ), self::CREATE, AbilityOutputs::of( array( 'id' => $int ), array( 'id' ) ) ),
			'update-conversion'          => self::row(
				__( 'Change a conversion rate', 'wb-gamification' ),
				'Change the amounts or limits of a rate. Fields left out stay as they are.',
				'/point-type-conversions/{id}',
				'POST',
				$id( 'Conversion id, from list-conversions.' ) + array_diff_key(
					$conversion,
					array(
						'from_type' => 1,
						'to_type'   => 1,
					)
				),
				self::UPDATE,
				AbilityOutputs::of( array( 'updated' => $flag ), array( 'updated' ) )
			),
			'delete-conversion'          => self::row( __( 'Delete a conversion rate', 'wb-gamification' ), 'Members can no longer make this exchange. Points already exchanged stay.', '/point-type-conversions/{id}', 'DELETE', $id( 'Conversion id, from list-conversions.' ), self::REMOVE, $gone ),

			'list-webhooks'              => self::row( __( 'List webhooks', 'wb-gamification' ), 'Outside addresses that receive gamification events. The signing key is not shown.', '/webhooks', 'GET', array(), self::READ, AbilityOutputs::listing( $webhook_out ) ),
			'create-webhook'             => self::row( __( 'Create a webhook', 'wb-gamification' ), 'Send gamification events, with member details, to an outside address.', '/webhooks', 'POST', $needs( $webhook, array( 'url', 'events' ) ), self::OUTSIDE, $webhook_out, array( 'ask' => true ) ),
			'update-webhook'             => self::row( __( 'Change a webhook', 'wb-gamification' ), 'Change the address, the events or the signing key, or pause it. Fields left out stay as they are.', '/webhooks/{id}', 'POST', $id( 'Webhook id, from list-webhooks.' ) + $webhook, self::NOTIFY, $webhook_out, array( 'ask' => true ) ),
			'delete-webhook'             => self::row( __( 'Delete a webhook', 'wb-gamification' ), 'Stop sending events to an address.', '/webhooks/{id}', 'DELETE', $id( 'Webhook id, from list-webhooks.' ), self::REMOVE, $gone ),
			'read-webhook-log'           => self::row(
				__( 'Read a webhook\'s delivery log', 'wb-gamification' ),
				'The latest deliveries to one address and whether they arrived.',
				'/webhooks/{id}/log',
				'GET',
				$id( 'Webhook id, from list-webhooks.' ),
				self::READ,
				AbilityOutputs::of(
					array(
						'webhook_id' => $int,
						'entries'    => AbilityOutputs::items(
							AbilityOutputs::of(
								array(
									'event'       => $text,
									'status_code' => $int,
									'success'     => $flag,
									'timestamp'   => $text,
								)
							)
						),
						'count'      => $int,
					),
					array( 'entries' )
				)
			),
			'clear-webhook-log'          => self::row( __( 'Clear a webhook\'s delivery log', 'wb-gamification' ), 'Empty the delivery log of one address.', '/webhooks/{id}/log', 'DELETE', $id( 'Webhook id, from list-webhooks.' ), self::REMOVE, AbilityOutputs::of( array( 'cleared' => $flag ), array( 'cleared' ) ) ),

			'list-submissions'           => self::row(
				__( 'List submissions', 'wb-gamification' ),
				'What members sent in for review, newest first.',
				'/submissions',
				'GET',
				array(
					'status' => $text + array( 'enum' => array( 'pending', 'approved', 'rejected' ) ),
				) + $page,
				self::READ,
				AbilityOutputs::of(
					array(
						'rows'  => AbilityOutputs::items(
							AbilityOutputs::of(
								array(
									'id'           => $int,
									'user_id'      => $int,
									'action_id'    => $text,
									'evidence'     => $maybe,
									'evidence_url' => $maybe,
									'status'       => $text,
									'notes'        => $maybe,
									'created_at'   => $text,
								),
								array( 'id', 'user_id', 'action_id', 'status' )
							)
						),
						'total' => $int,
					),
					array( 'rows', 'total' )
				)
			),
			'approve-submission'         => self::row( __( 'Approve a submission', 'wb-gamification' ), 'Accept what a member sent in and give the points.', '/submissions/{id}/approve', 'POST', $id( 'Submission id, from list-submissions.' ) + $notes, self::OUTSIDE, $review_out ),
			'reject-submission'          => self::row( __( 'Reject a submission', 'wb-gamification' ), 'Turn down what a member sent in. No points are given.', '/submissions/{id}/reject', 'POST', $id( 'Submission id, from list-submissions.' ) + $notes, self::OUTSIDE, $review_out ),
			'delete-submission'          => self::row( __( 'Delete a submission', 'wb-gamification' ), 'Delete a waiting or rejected submission.', '/submissions/{id}', 'DELETE', $id( 'Submission id, from list-submissions.' ), self::REMOVE, $gone ),

			'update-challenge'           => self::row( __( 'Change a challenge', 'wb-gamification' ), 'Change or pause a challenge. Fields left out stay as they are.', '/challenges/{id}', 'POST', $id( 'Challenge id, from read-challenges.' ) + $solo, self::UPDATE, $solo_out ),
			'list-community-challenges'  => self::row( __( 'List community challenges', 'wb-gamification' ), 'Goals the whole community works on together.', '/community-challenges', 'GET', array( 'status' => $text + array( 'enum' => array( 'active', 'inactive', 'all' ) ) ), self::READ, AbilityOutputs::listing( $together_out ) ),
			'create-community-challenge' => self::row( __( 'Create a community challenge', 'wb-gamification' ), 'Add a goal the whole community works on together.', '/community-challenges', 'POST', $needs( $together, array( 'title', 'target_count' ) ), self::CREATE, $together_out ),
			'update-community-challenge' => self::row( __( 'Change a community challenge', 'wb-gamification' ), 'Change or pause a community challenge. Fields left out stay as they are.', '/community-challenges/{id}', 'POST', $id( 'Id, from list-community-challenges.' ) + $together, self::UPDATE, $together_out ),
			'delete-community-challenge' => self::row( __( 'Delete a community challenge', 'wb-gamification' ), 'Delete a community challenge and what each member added to it. Points already earned stay.', '/community-challenges/{id}', 'DELETE', $id( 'Id, from list-community-challenges.' ), self::REMOVE, $gone ),

			'create-reward'              => self::row( __( 'Create a reward', 'wb-gamification' ), 'Add a reward members can spend points on.', '/redemptions/items', 'POST', $needs( $reward, array( 'title', 'points_cost', 'reward_type' ) ), self::CREATE, $reward_out ),
			'update-reward'              => self::row( __( 'Change a reward', 'wb-gamification' ), 'Change or hide a reward. Fields left out stay as they are.', '/redemptions/items/{id}', 'POST', $id( 'Reward id, from list-rewards.' ) + $reward, self::UPDATE, $reward_out ),
			'delete-reward'              => self::row( __( 'Delete a reward', 'wb-gamification' ), 'Delete a reward from the store.', '/redemptions/items/{id}', 'DELETE', $id( 'Reward id, from list-rewards.' ), self::REMOVE, $gone ),
			'list-redemptions'           => self::row(
				__( 'List reward orders', 'wb-gamification' ),
				'Rewards members spent points on, and which still have to be handed over.',
				'/redemptions',
				'GET',
				array( 'status' => $text + array( 'enum' => array( 'pending', 'pending_fulfillment', 'fulfilled', 'refunded' ) ) ) + $page,
				self::READ,
				AbilityOutputs::listing(
					AbilityOutputs::of(
						array(
							'id'          => $int,
							'user_id'     => $int,
							'item_id'     => $int,
							'title'       => $text,
							'reward_type' => $text,
							'points_cost' => $int,
							'status'      => $text,
							'coupon_code' => $maybe,
							'created_at'  => $text,
						),
						array( 'id', 'user_id', 'status' )
					)
				)
			),
			'fulfill-redemption'         => self::row( __( 'Mark a reward order as done', 'wb-gamification' ), 'The member has received the reward.', '/redemptions/{id}/fulfill', 'POST', $id( 'Order id, from list-redemptions.' ), self::NOTIFY, $order_out ),
			'refund-redemption'          => self::row( __( 'Refund a reward order', 'wb-gamification' ), 'Give the points back and put the reward back in stock.', '/redemptions/{id}/refund', 'POST', $id( 'Order id, from list-redemptions.' ) + array( 'note' => $text ), array( false, true, false, true ), $order_out ),

			'list-members'               => self::row(
				__( 'List members', 'wb-gamification' ),
				'Members with their points, level and badge count. Search by name.',
				'/members',
				'GET',
				array( 'search' => $text ) + $page,
				self::READ,
				AbilityOutputs::listing(
					AbilityOutputs::of(
						array(
							'id'          => $int,
							'name'        => $text,
							'login'       => $text,
							'points'      => $int,
							'level'       => $text,
							'badges'      => $int,
							'excluded'    => $flag,
							'profile_url' => $text,
						),
						array( 'id', 'name', 'points' )
					)
				)
			),
			'exclude-member'             => self::row(
				__( 'Exclude or include a member', 'wb-gamification' ),
				'An excluded member earns nothing and is not on the leaderboard. Points already earned stay.',
				'/members/{id}/exclude',
				'POST',
				$member + array( 'excluded' => $flag + array( 'description' => 'false includes the member again. Default true.' ) ),
				self::UPDATE,
				AbilityOutputs::of(
					array(
						'user_id'  => $int,
						'excluded' => $flag,
					),
					array( 'user_id', 'excluded' )
				)
			),
			'reset-member-points'        => self::row(
				__( 'Reset a member\'s points', 'wb-gamification' ),
				'Set a member\'s points to 0, in every currency or in one.',
				'/members/{id}/reset-points',
				'POST',
				$member + array( 'type' => $text + array( 'description' => 'Currency id. Every currency when left out.' ) ),
				array( false, true, false, false ),
				AbilityOutputs::of(
					array(
						'user_id'     => $int,
						'new_balance' => $int,
					),
					array( 'user_id', 'new_balance' )
				)
			),
			'set-member-streak'          => self::row(
				__( 'Correct a member\'s streak', 'wb-gamification' ),
				'Set the current or longest streak, for example after an outage.',
				'/members/{id}/streak',
				'POST',
				$member + array(
					'current_streak' => $count,
					'longest_streak' => $count,
					'reason'         => $text,
				),
				self::UPDATE,
				$streak_out
			),
			'reset-member-streak'        => self::row( __( 'Reset a member\'s streak', 'wb-gamification' ), 'Set the current streak to 0. The longest streak stays.', '/members/{id}/streak', 'DELETE', $member + array( 'reason' => $text ), self::REMOVE, $streak_out ),
			'remove-points-entry'        => self::row( __( 'Remove a points entry', 'wb-gamification' ), 'Delete one line from a member\'s points history and take those points back.', '/points/{id}', 'DELETE', $id( 'Entry id, from the history in read-member-points.' ), self::REMOVE, $gone ),
			'award-points-bulk'          => self::row(
				__( 'Award points to many members', 'wb-gamification' ),
				'Give the same points to every member, or to everyone with one role.',
				'/points/bulk',
				'POST',
				array(
					'target'     => $text + $must + array( 'description' => '"all" for every member, or a role such as subscriber.' ),
					'points'     => $int + $must + array( 'minimum' => 1 ),
					'point_type' => $type,
				),
				self::OUTSIDE,
				AbilityOutputs::of(
					array(
						'awarded' => $int,
						'target'  => $text,
					),
					array( 'awarded' )
				),
				array( 'ask' => true )
			),

			'list-kudos'                 => self::row(
				__( 'List kudos', 'wb-gamification' ),
				'The latest kudos members gave each other, with their message.',
				'/kudos',
				'GET',
				array(
					'limit' => $int + array(
						'minimum' => 1,
						'maximum' => 50,
					),
				),
				self::READ,
				AbilityOutputs::listing(
					AbilityOutputs::of(
						array(
							'id'            => $int,
							'giver_id'      => $int,
							'giver_name'    => $text,
							'receiver_id'   => $int,
							'receiver_name' => $text,
							'message'       => $maybe,
							'created_at'    => $text,
						),
						array( 'id', 'giver_id', 'receiver_id' )
					)
				)
			),
			'delete-kudos'               => self::row(
				__( 'Delete kudos', 'wb-gamification' ),
				'Take back kudos and the points it gave.',
				'/kudos/{id}',
				'DELETE',
				$id( 'Kudos id, from list-kudos.' ) + array( 'reason' => $text ),
				self::REMOVE,
				array(
					'type'       => 'object',
					'properties' => array( 'id' => $int ),
				)
			),

			'get-role-permissions'       => self::row( __( 'See who may manage gamification', 'wb-gamification' ), 'Which site roles hold which gamification permission.', '/settings/capabilities', 'GET', array(), self::READ, $roles_out ),
			'update-role-permissions'    => self::row(
				__( 'Change who may manage gamification', 'wb-gamification' ),
				'Set the gamification permissions of one or more site roles. Roles left out stay as they are.',
				'/settings/capabilities',
				'POST',
				array(
					'roles' => array(
						'type'                 => 'object',
						'additionalProperties' => AbilityOutputs::items( $text ),
						'required'             => true,
						'description'          => 'Role => every permission it should have, such as { "editor": ["wb_gam_award_manual"] }. An empty list takes them all away.',
					),
				),
				array( false, true, false, false ),
				$roles_out
			),

			'list-import-sources'        => self::row( __( 'List import sources', 'wb-gamification' ), 'Other points plugins whose data can be brought over.', '/import/sources', 'GET', array(), self::READ, AbilityOutputs::of( array( 'sources' => array( 'type' => 'array' ) ), array( 'sources' ) ) ),
			'run-import'                 => self::row( __( 'Import from another plugin', 'wb-gamification' ), 'Bring points, badges and levels over in the background. Only previews it unless dry_run is false.', '/import/{source}', 'POST', $source + array( 'dry_run' => $flag + array( 'description' => 'Default true: only say what would come over.' ) ), self::CREATE, $run_out ),
			'get-import-progress'        => self::row( __( 'See how an import is going', 'wb-gamification' ), 'Progress, counts and differences of the latest import.', '/import/{source}/progress', 'GET', $source, self::READ, $run_out ),
			'resume-import'              => self::row( __( 'Continue a stopped import', 'wb-gamification' ), 'Start a stalled import again where it stopped.', '/import/{source}/resume', 'POST', $source, self::UPDATE, $run_out ),
			'undo-import'                => self::row( __( 'Undo an import', 'wb-gamification' ), 'Take imported data out again. Only previews it unless dry_run is false.', '/import/{source}/undo', 'POST', $source + array( 'dry_run' => $flag + array( 'description' => 'Default true: only say what would go.' ) ), array( false, true, false, false ), $run_out, array( 'route_confirm' => true ) ),

			'recompute-leaderboard'      => self::row( __( 'Rebuild the leaderboard', 'wb-gamification' ), 'Count the leaderboard again from the points history.', '/tools/recompute-leaderboard', 'POST', array(), self::UPDATE, AbilityOutputs::of( array( 'ok' => $flag ), array( 'ok' ) ) ),
			'reset-all-progress'         => self::row( __( 'Reset every member\'s progress', 'wb-gamification' ), 'Delete all points, badges, streaks and kudos of every member. Settings, badges and levels themselves stay.', '/tools/reset-progress', 'POST', array(), array( false, true, false, false ), AbilityOutputs::of( array( 'ok' => $flag ), array( 'ok' ) ), array( 'route_confirm' => true ) ),
			'retry-failed-task'          => self::row(
				__( 'Retry a failed background task', 'wb-gamification' ),
				'Run one failed background task again. The ids are on the Gamification dashboard.',
				'/tools/retry-side-effect/{id}',
				'POST',
				$id( 'Task id.' ),
				self::OUTSIDE,
				AbilityOutputs::of(
					array(
						'success' => $flag,
						'reason'  => $maybe,
					),
					array( 'success' )
				)
			),
		);
	}

	/**
	 * One row.
	 *
	 * @param string               $label       Name.
	 * @param string               $description What it does.
	 * @param string               $path        Route under wb-gamification/v1.
	 * @param string               $method      HTTP method.
	 * @param array<string, mixed> $parameters  Inputs.
	 * @param array<int, bool>     $notes       What it does to the site.
	 * @param array<string, mixed> $output      What it answers.
	 * @param array<string, bool>  $extra       `ask` or `route_confirm`.
	 * @return array<string, mixed>
	 */
	private static function row( string $label, string $description, string $path, string $method, array $parameters, array $notes, array $output, array $extra = array() ): array {
		return compact( 'label', 'description', 'path', 'method', 'parameters', 'notes', 'output' ) + $extra;
	}
}
