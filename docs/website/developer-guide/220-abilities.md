# Abilities (AI tools and automation)

On WordPress 6.9 and later the plugin registers its actions with the Abilities API, so AI tools and automation can find and run them. Every ID starts with `wb-gamification/`.

**Administrators only.** Every ability needs `manage_options`, reads included. A member, a community manager or a visitor gets a 403. API keys do not work here: use a logged-in administrator or an administrator's WordPress Application Password.

## How to call one

WordPress accepts one HTTP method per ability, the one in the table. A different method returns 405.

```bash
# GET and DELETE: input goes in the query string.
curl -u admin:APP_PASSWORD "https://example.com/wp-json/wp-abilities/v1/abilities/wb-gamification/read-leaderboard/run?input[period]=week"

# POST: input goes in the JSON body.
curl -u admin:APP_PASSWORD -X POST -H "Content-Type: application/json" \
  -d '{"input":{"user_id":42,"points":50,"note":"Helped a newcomer"}}' \
  https://example.com/wp-json/wp-abilities/v1/abilities/wb-gamification/award-points/run
```

Some abilities ask for `confirm: true` because they delete something, take points away, reach many people or open the site to members. Without it nothing changes and the answer says why. Ask the site owner before sending it.

## Lists

A list is a short answer with a link to the rest:

- It returns 10 rows when you send no `per_page` (`limit` for `read-leaderboard` and `list-kudos`), and 100 at most. `list-kudos` returns the latest 50 at most.
- `page` asks for the next rows, `has_more` says whether there are any, and `total` counts them. `read-leaderboard` pages with `cursor` and `next_cursor`. In `read-member-points`, `total` is the points balance.
- `more_url` is the admin screen with the whole list. `list-members` keeps your search in it. The other screens open without the filters you sent, so they can show more. Lists about one member have no such screen and leave it out.
- A row holds only the fields the output schema names. The REST route behind the ability still returns every field.

`get-settings` starts at 10 settings too, and each has `where`, its own admin address. Use `search` or `section` to narrow it.

## Setting up and running the plugin

| Ability | Run with | Confirm needed | What it does |
|---|---|---|---|
| `describe` | GET |  | Describe WB Gamification |
| `get-settings` | GET |  | Find settings |
| `update-settings` | POST |  | Change settings |
| `get-setup-state` | GET |  | Get the setup state |
| `run-setup` | POST |  | Finish the setup |
| `get-demo-state` | GET |  | Get the demo state |
| `seed-demo` | POST |  | Load the demo |
| `remove-demo` | DELETE | Yes | Remove the demo |
| `launch` | DELETE | Yes | Open or close gamification |
| `export-settings` | GET |  | Export settings |
| `import-settings` | POST | Yes | Import settings |

### Settings

`get-settings` finds settings by `search` or `section` and answers each with its `id`, name, current `value`, `default`, limits and admin address. `update-settings` takes those ids:

```bash
curl -u admin:APP_PASSWORD -X POST -H "Content-Type: application/json" \
  -d '{"input":{"settings":{"wb_gam_kudos_daily_limit":8,"wb_gam_weekly_email_enabled":false},"dry_run":true}}' \
  https://example.com/wp-json/wp-abilities/v1/abilities/wb-gamification/update-settings/run
```

- All values are saved, or none: one wrong value gives a 400 that names it.
- `dry_run: true` answers with the old and new values and saves nothing.
- Changes that delete history, expire points or change people's roles need `confirm: true`.
- What each action pays is not in this list. Use `change-action`. For staff permissions use `update-role-permissions`.

### Setup

`get-setup-state` lists each step with what is missing. `run-setup` answers the open questions (`plugins`, `pace`, `leaderboard`, `profile_public`, `email_level_up`, `email_badge_earned`, `email_weekly`) and creates the Gamification page when there is none. Answers the owner already gave are kept and listed under `kept`. Send `launch: true` with `confirm: true` to open gamification to members.

### Demo content

`seed-demo` adds sample members with points, badges, levels, kudos and challenges, spread over the last 90 days. No email is sent and nothing is downloaded. Running it again adds only what is missing. `remove-demo` removes what the demo added and nothing else.

| Input | What it does |
|---|---|
| `kinds` | How many of each, for example `{"members":12,"activity":200}`. Kinds: `members`, `activity`, `badges`, `kudos`, `challenges` |
| `people` | User ids to give the demo activity to, for example another plugin's sample members |
| `start_date` | The first day of the demo activity, for example `2026-10-01` |

Members can complete a demo challenge while it is there. Points they earned from it stay when the demo is removed.

## Points, badges and the rest

| Ability | Run with | Confirm needed | What it does |
|---|---|---|---|
| `read-leaderboard` | GET |  | Read gamification leaderboard |
| `read-member` | GET |  | Read member gamification profile |
| `read-badges` | GET |  | List badge definitions |
| `read-challenges` | GET |  | List active challenges |
| `read-actions` | GET |  | List registered gamification actions |
| `read-member-badges` | GET |  | Get member earned badges |
| `read-member-streak` | GET |  | Get member streak data |
| `submit-event` | POST |  | Submit a gamification event |
| `award-points` | POST |  | Manually award points |
| `give-kudos` | POST |  | Give kudos to another member |
| `read-member-points` | GET |  | Get member points |
| `read-member-level` | GET |  | Get member level and next level |
| `read-member-history` | GET |  | Get member points history |
| `read-my-rank` | GET |  | Get my leaderboard rank |
| `read-my-kudos` | GET |  | Get my kudos |
| `read-my-visibility` | GET |  | Read my visibility choices |
| `set-my-visibility` | POST |  | Change my visibility choices |
| `list-rewards` | GET |  | List rewards in the store |
| `redeem-reward` | POST | Yes | Redeem a reward |
| `read-my-redemptions` | GET |  | Get my redemptions |
| `read-levels` | GET |  | List levels |
| `create-badge` | POST |  | Create a badge |
| `update-badge` | POST |  | Update a badge |
| `delete-badge` | DELETE | Yes | Delete a badge |
| `list-api-keys` | GET |  | List API keys |
| `create-api-key` | POST |  | Create an API key |
| `revoke-api-key` | DELETE | Yes | Revoke an API key |
| `delete-api-key` | DELETE | Yes | Delete an API key |
| `change-action` | POST |  | Change how an action pays |
| `reset-action` | DELETE | Yes | Restore how an action pays |
| `deduct-points` | POST | Yes | Deduct points from a member |
| `award-badge` | POST |  | Award a badge to a member |
| `create-challenge` | POST |  | Create a challenge |
| `end-challenge` | DELETE | Yes | Delete a challenge |

## Running the site day to day

Everything on the Gamification admin screens. Each ability uses the same route as its screen, so the same rules apply. When you change something, the fields you leave out stay as they are.

| Ability | Run with | Confirm needed | What it does |
|---|---|---|---|
| `create-level` | POST |  | Create a level |
| `update-level` | POST |  | Change a level |
| `delete-level` | DELETE | Yes | Delete a level |
| `list-rules` | GET |  | List rules |
| `create-rule` | POST |  | Create a rule |
| `update-rule` | POST |  | Change a rule |
| `delete-rule` | DELETE | Yes | Delete a rule |
| `list-point-types` | GET |  | List currencies |
| `create-point-type` | POST |  | Create a currency |
| `update-point-type` | POST |  | Change a currency |
| `delete-point-type` | DELETE | Yes | Delete a currency |
| `list-conversions` | GET |  | List conversion rates |
| `create-conversion` | POST |  | Create a conversion rate |
| `update-conversion` | POST |  | Change a conversion rate |
| `delete-conversion` | DELETE | Yes | Delete a conversion rate |
| `list-webhooks` | GET |  | List webhooks |
| `create-webhook` | POST | Yes | Create a webhook |
| `update-webhook` | POST | Yes | Change a webhook |
| `delete-webhook` | DELETE | Yes | Delete a webhook |
| `read-webhook-log` | GET |  | Read a webhook's delivery log |
| `clear-webhook-log` | DELETE | Yes | Clear a webhook's delivery log |
| `list-submissions` | GET |  | List submissions |
| `approve-submission` | POST |  | Approve a submission |
| `reject-submission` | POST |  | Reject a submission |
| `delete-submission` | DELETE | Yes | Delete a submission |
| `update-challenge` | POST |  | Change a challenge |
| `list-community-challenges` | GET |  | List community challenges |
| `create-community-challenge` | POST |  | Create a community challenge |
| `update-community-challenge` | POST |  | Change a community challenge |
| `delete-community-challenge` | DELETE | Yes | Delete a community challenge |
| `create-reward` | POST |  | Create a reward |
| `update-reward` | POST |  | Change a reward |
| `delete-reward` | DELETE | Yes | Delete a reward |
| `list-redemptions` | GET |  | List reward orders |
| `fulfill-redemption` | POST |  | Mark a reward order as done |
| `refund-redemption` | POST | Yes | Refund a reward order |
| `list-members` | GET |  | List members |
| `exclude-member` | POST |  | Exclude or include a member |
| `reset-member-points` | POST | Yes | Reset a member's points |
| `set-member-streak` | POST |  | Correct a member's streak |
| `reset-member-streak` | DELETE | Yes | Reset a member's streak |
| `remove-points-entry` | DELETE | Yes | Remove a points entry |
| `award-points-bulk` | POST | Yes | Award points to many members |
| `list-kudos` | GET |  | List kudos |
| `delete-kudos` | DELETE | Yes | Delete kudos |
| `get-role-permissions` | GET |  | See who may manage gamification |
| `update-role-permissions` | POST | Yes | Change who may manage gamification |
| `list-import-sources` | GET |  | List import sources |
| `run-import` | POST |  | Import from another plugin |
| `get-import-progress` | GET |  | See how an import is going |
| `resume-import` | POST |  | Continue a stopped import |
| `undo-import` | POST | Yes | Undo an import |
| `recompute-leaderboard` | POST |  | Rebuild the leaderboard |
| `reset-all-progress` | POST | Yes | Reset every member's progress |
| `retry-failed-task` | POST |  | Retry a failed background task |

- `run-import` and `undo-import` only preview the result. Send `dry_run: false` to do it.
- `create-webhook`, `update-webhook` and `award-points-bulk` need `confirm: true` because they reach an outside address or many members at once.
- `list-webhooks` does not show the signing key.
- `remove-points-entry` takes the `id` of a line in the `history` that `read-member-points` answers with.

`read-my-*`, `set-my-visibility` and `redeem-reward` act for the administrator who is signed in. `give-kudos` and `submit-event` accept a `user_id` to act for a member.

Every ability is offered to AI tools that sign in as an administrator. `create-api-key` answers with the new key once, as the API keys screen does; saved keys are never shown again.

## Hiding an ability

```php
// Keep an ability away from outside AI tools. Administrators can still run it over REST.
add_filter(
	'wb_gam_ability_public',
	static function ( bool $public, string $name ): bool {
		return 'wb-gamification/import-settings' === $name ? false : $public;
	},
	10,
	2
);
```

## Deprecated IDs

These keep working for existing clients. Use the single-purpose IDs above in new code.

| Ability | Run with | Confirm needed | What it does |
|---|---|---|---|
| `manage-my-visibility` | POST |  | Deprecated: use read-my-visibility and set-my-visibility. Read (input.method GET) or change (POST) the member's choices. |
| `manage-badges` | POST |  | Deprecated: use read-badges, create-badge, update-badge and delete-badge. List (input.method GET) or create (POST) badges. |
| `manage-api-keys` | POST |  | Deprecated: use list-api-keys, create-api-key, revoke-api-key and delete-api-key. List (input.method GET) or create (POST) keys. |
| `set-action` | DELETE | Yes | Deprecated: use change-action and reset-action. Run with DELETE; input.method POST (the default) changes the settings, DELETE restores the defaults. |

## Changed in 1.7.3

- Abilities are for administrators only. Before, several reads were open to anyone and staff with a `wb_gam_*` capability could run others. The REST routes behind them are unchanged.
- `revoke-api-key` now runs with `DELETE`, and every ability that deletes or takes something needs `confirm: true`.
- `manage-badges` and `manage-api-keys` list and create only.
- New: settings, setup, demo, launch, export and import.
- New: levels, rules, currencies, conversion rates, webhooks, submissions, community challenges, rewards and orders, members, kudos, staff permissions, plugin imports and tools.
- Reads that answered with a bare list now answer with `items`.

## Changed in 1.7.2

- `manage-badges`, `manage-api-keys`, `manage-my-visibility` and `set-action` were split into one ability per action.
- `end-challenge` now runs with `DELETE`. A `POST` no longer deletes a challenge.
