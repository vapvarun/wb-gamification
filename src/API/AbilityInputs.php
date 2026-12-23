<?php
/**
 * What each ability input means, for the AI tool that fills it in.
 *
 * @package WB_Gamification
 * @since   1.7.3
 */

namespace WBGam\API;

defined( 'ABSPATH' ) || exit;

/**
 * One sentence per input name. An input that describes itself keeps its own text.
 */
final class AbilityInputs {

	/** By input name, or "ability input" where the name means something else there. */
	private const HELP = array(
		'page'                              => 'Page number, starting at 1.',
		'per_page'                          => 'Rows per page.',
		'limit'                             => 'How many rows to return.',
		'cursor'                            => 'next_cursor from the previous answer. Empty for the first page.',
		'search'                            => 'Part of a name, username or email.',
		'period'                            => 'Time span the points are counted over. all is since the beginning.',
		'method'                            => 'GET reads. POST saves.',
		'set-action method'                 => 'POST saves the values. DELETE restores the defaults.',
		'user_id'                           => 'WordPress user ID of the member.',
		'receiver_id'                       => 'WordPress user ID of the member who gets the kudos.',
		'message'                           => 'The thank-you text. Other members can see it.',
		'show_rank'                         => 'Show the member\'s level and points on their profile.',
		'leaderboard_opt_out'               => 'true keeps the member off leaderboards.',
		'notification_mode'                 => 'smart sends emails about rewards, none sends no email.',
		'item_id'                           => 'Reward id, from list-rewards.',
		'manage-badges id'                  => 'Badge id. Needed to create one, left out to list them.',
		'end-challenge id'                  => 'Challenge id, from read-challenges.',
		'badge_id'                          => 'Badge id, from read-badges.',
		'name'                              => 'Name members see.',
		'title'                             => 'Title members see.',
		'description'                       => 'Short text members see under the name.',
		'image_url'                         => 'Address of the badge picture.',
		'icon_url'                          => 'Address of the level picture.',
		'category'                          => 'Group the badge belongs to, lowercase, such as community.',
		'is_credential'                     => 'true lets members share it as a verifiable credential.',
		'validity_days'                     => 'Days the badge stays valid after it is earned. 0 or null means it never expires.',
		'max_earners'                       => 'Most members who can earn it. null means no limit.',
		'label'                             => 'Name of the currency, plural, such as Coins.',
		'create-api-key label'              => 'What the key is for, so the site owner recognises it.',
		'manage-api-keys label'             => 'What the key is for, so the site owner recognises it.',
		'label_singular'                    => 'Name for one, such as Coin.',
		'icon'                              => 'Lucide icon name, such as star or coins.',
		'is_default'                        => 'true makes it the main currency.',
		'position'                          => 'Place in the list, lowest first.',
		'site_id'                           => 'Name of the outside site that uses the key. Optional.',
		'action_id'                         => 'Action id, from read-actions.',
		'enabled'                           => 'false stops the action from giving points.',
		'points'                            => 'Points given each time.',
		'award-points-bulk points'          => 'Points each member gets.',
		'cooldown'                          => 'Seconds before the same member can earn it again. 0 means no wait.',
		'daily_cap'                         => 'Most times a member earns it per day. 0 means no limit.',
		'weekly_cap'                        => 'Most times a member earns it per week. 0 means no limit.',
		'target'                            => 'How many times the action has to be done.',
		'target_count'                      => 'How many times the whole community has to do it together.',
		'bonus_points'                      => 'Points for completing it.',
		'rule_type'                         => 'badge_condition decides who gets a badge, points_multiplier raises the points of an action.',
		'is_active'                         => 'false pauses or hides it.',
		'from_type'                         => 'Currency id members pay with, from list-point-types.',
		'to_type'                           => 'Currency id members receive, from list-point-types.',
		'from_amount'                       => 'How much is paid for each to_amount.',
		'to_amount'                         => 'How much is received for each from_amount.',
		'min_convert'                       => 'Smallest amount a member can exchange at once.',
		'cooldown_seconds'                  => 'Seconds before a member can exchange again. 0 means no wait.',
		'events'                            => 'Events to send: points_awarded, badge_earned, level_changed, streak_milestone, challenge_completed, kudos_given, redemption.',
		'status'                            => 'Only rows with this status. All when left out.',
		'list-community-challenges status'  => 'Which challenges to list.',
		'update-challenge status'           => 'inactive pauses it.',
		'create-community-challenge status' => 'inactive keeps it hidden until it is switched on.',
		'update-community-challenge status' => 'inactive pauses it.',
		'points_cost'                       => 'Points a member pays for it.',
		'reward_type'                       => 'What the member receives. custom is handed over by the site owner.',
		'reward_config'                     => 'discount_pct and discount_fixed need amount, free_product needs product_id, wbcom_credits needs slug and credits. The others need nothing.',
		'stock'                             => 'How many are left. 0 means sold out, null means unlimited.',
		'stock_mode'                        => 'limited uses stock, unlimited ignores it.',
		'note'                              => 'Why the points are given back.',
		'current_streak'                    => 'Days in the running streak.',
		'longest_streak'                    => 'Days in the best streak.',
		'reason'                            => 'Why, for the site\'s records.',
	);

	/**
	 * Add the missing descriptions to an ability's inputs.
	 *
	 * @param string               $name   Ability name without the prefix.
	 * @param array<string, array> $inputs Inputs by name.
	 * @return array<string, array>
	 */
	public static function describe( string $name, array $inputs ): array {
		foreach ( $inputs as $key => $input ) {
			$help = self::HELP[ "$name $key" ] ?? self::HELP[ $key ] ?? '';
			if ( '' !== $help && empty( $input['description'] ) ) {
				$inputs[ $key ]['description'] = $help;
			}
		}
		return $inputs;
	}
}
