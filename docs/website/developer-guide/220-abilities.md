# Abilities (AI tools and automation)

On WordPress 6.9 and later the plugin registers its actions with the Abilities API, so AI tools and automation can find and run them. Every ID starts with `wb-gamification/`. Permissions are the same as on the admin screens. API keys do not work here: use a logged-in user or a WordPress Application Password.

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

## Abilities

| Ability | Run with | Who | What it does |
|---|---|---|---|
| `read-leaderboard` | GET | Anyone | Read gamification leaderboard |
| `read-member` | GET | Anyone | Read member gamification profile |
| `read-badges` | GET | Anyone | List badge definitions |
| `read-challenges` | GET | Anyone | List active challenges |
| `read-actions` | GET | Anyone | List registered gamification actions |
| `read-member-badges` | GET | Anyone | Get member earned badges |
| `read-member-streak` | GET | Anyone | Get member streak data |
| `submit-event` | POST | Logged in | Submit a gamification event |
| `award-points` | POST | `wb_gam_award_manual` | Manually award points |
| `give-kudos` | POST | Logged in | Give kudos to another member |
| `read-member-points` | GET | Anyone | Get member points |
| `read-member-level` | GET | Anyone | Get member level and next level |
| `read-member-history` | GET | Logged in | Get member points history |
| `read-my-rank` | GET | Logged in | Get my leaderboard rank |
| `read-my-kudos` | GET | Logged in | Get my kudos |
| `read-my-visibility` | GET | Logged in | Read my visibility choices |
| `set-my-visibility` | POST | Logged in | Change my visibility choices |
| `list-rewards` | GET | Anyone | List rewards in the store |
| `redeem-reward` | POST | Logged in | Redeem a reward |
| `read-my-redemptions` | GET | Logged in | Get my redemptions |
| `read-levels` | GET | Anyone | List levels |
| `create-badge` | POST | `wb_gam_manage_badges` | Create a badge |
| `update-badge` | POST | `wb_gam_manage_badges` | Update a badge |
| `delete-badge` | DELETE | `wb_gam_manage_badges` | Delete a badge |
| `list-api-keys` | GET | Administrator | List API keys |
| `create-api-key` | POST | Administrator | Create an API key |
| `revoke-api-key` | POST | Administrator | Revoke an API key |
| `delete-api-key` | DELETE | Administrator | Delete an API key |
| `change-action` | POST | `wb_gam_manage_rules` | Change how an action pays |
| `reset-action` | DELETE | `wb_gam_manage_rules` | Restore how an action pays |
| `deduct-points` | POST | `wb_gam_award_manual` | Deduct points from a member |
| `award-badge` | POST | `wb_gam_manage_badges` | Award a badge to a member |
| `create-challenge` | POST | `wb_gam_manage_challenges` | Create a challenge |
| `end-challenge` | DELETE | `wb_gam_manage_challenges` | Delete a challenge |

## Deprecated IDs

These keep working for existing clients. Use the single-purpose IDs above in new code.

| Ability | Run with | Who | What it does |
|---|---|---|---|
| `manage-my-visibility` | POST | Logged in | Deprecated: use read-my-visibility and set-my-visibility. Read (input.method GET) or change (POST) the member's choices. |
| `manage-badges` | POST | `wb_gam_manage_badges` | Deprecated: use read-badges, create-badge, update-badge and delete-badge. List (input.method GET) or create (POST) badges. |
| `manage-api-keys` | POST | Administrator | Deprecated: use list-api-keys, create-api-key, revoke-api-key and delete-api-key. List (input.method GET) or create (POST) keys. |
| `set-action` | DELETE | `wb_gam_manage_rules` | Deprecated: use change-action and reset-action. Run with DELETE; input.method POST (the default) changes the settings, DELETE restores the defaults. |

## Changed in 1.7.2

- `manage-badges`, `manage-api-keys`, `manage-my-visibility` and `set-action` were split into one ability per action.
- `end-challenge` now runs with `DELETE`. A `POST` no longer deletes a challenge.
