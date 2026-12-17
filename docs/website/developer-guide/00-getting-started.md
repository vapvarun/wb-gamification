# Getting Started for Developers

WB Gamification is built as a platform -- not just a plugin. Choose your path based on what you're building.

## Three Paths

### Path 1: WordPress Plugin Developer

**"I want to add gamification to my plugin"**

The fastest way is a **manifest file** -- a single PHP file that tells WB Gamification what actions your plugin provides.

1. Create `wb-gamification.php` in your plugin's root directory
2. Return an array of action definitions
3. WB Gamification auto-discovers it on activation

[See the full manifest tutorial](20-build-first-integration.md)
[Download the manifest template](https://github.com/vapvarun/wb-gamification/blob/main/docs/website/developer-guide/manifest-template.php)

**For advanced use cases**, use the PHP API directly:

```php
// Register a custom action programmatically.
wb_gam_register_action( array(
    'id'             => 'my_plugin_action',
    'label'          => 'Custom Action',
    'hook'           => 'my_plugin_did_something',
    'user_callback'  => fn() => get_current_user_id(),
    'default_points' => 25,
    'category'       => 'my-plugin',
) );

// Check if a user has earned a badge.
if ( wb_gam_has_badge( $user_id, 'first-post' ) ) {
    // Show special content.
}

// Award points manually.
wb_gam_award_points( $user_id, 50, 'custom_reward' );
```

[See all PHP API functions](40-helper-functions.md)

### Path 2: Theme Developer

**"I want to display gamification data in my theme"**

Use **Gutenberg blocks** or **shortcodes** -- no PHP knowledge needed.

**Blocks (recommended):**
Add any of the 17 blocks in the editor: Leaderboard, Hub, Member Points, Points History, Badge Showcase, Earning Guide, Daily Bonus, Streak, Challenges, Community Challenges, Cohort Rank, Top Members, Kudos Feed, Submit Achievement, Level Progress, Redemption Store, Year Recap.

**Shortcodes (classic themes):**

```
[wb_gam_hub]
[wb_gam_leaderboard period="week" limit="10"]
[wb_gam_member_points]
[wb_gam_badge_showcase show_locked="1"]
[wb_gam_level_progress]
[wb_gam_challenges]
[wb_gam_streak]
[wb_gam_earning_guide]
```

**PHP template tags:**

```php
// In your theme templates:
$points = wb_gam_get_user_points( get_current_user_id() );
$level  = wb_gam_get_user_level( get_current_user_id() );
$badges = wb_gam_get_user_badges( get_current_user_id() );
$streak = wb_gam_get_user_streak( get_current_user_id() );
```

[See all blocks and shortcodes](../shortcodes-blocks/00-blocks-overview.md)

### Path 3: App / Headless Developer

**"I want to build a mobile app or headless frontend"**

Use the **REST API** with API key authentication.

**Setup:**

1. Generate an API key in WP Admin > Gamification > Tools > API keys
2. Use the key in the `X-WB-Gam-Key` header

**JavaScript SDK (recommended):**

```typescript
import { WBGamification } from '@wbcom/wb-gamification';

const client = new WBGamification({
  baseUrl: 'https://your-site.com',
  apiKey: 'your-api-key',
});

const leaders = await client.getLeaderboard('week', 10);
const member  = await client.getMember(42);
await client.submitEvent(42, 'completed_lesson', { lesson_id: 5 });
```

**Direct REST API:**

```bash
# Get leaderboard
curl -H "X-WB-Gam-Key: YOUR_KEY" \
  https://your-site.com/wp-json/wb-gamification/v1/leaderboard?period=week

# Award points
curl -X POST -H "X-WB-Gam-Key: YOUR_KEY" \
  -H "Content-Type: application/json" \
  -d '{"user_id":42,"action_id":"manual","points":50}' \
  https://your-site.com/wp-json/wb-gamification/v1/events
```

**OpenAPI spec:** `GET /wp-json/wb-gamification/v1/openapi.json` -- import into Postman, Swagger UI, or any OpenAPI tool.

**Webhooks** for real-time event notifications to your backend:
[See webhook documentation](190-webhooks-overview.md)

[See full REST API reference](140-rest-overview.md)

---

## Architecture Overview

```
Trigger Sources
  |- WordPress hooks (publish_post, wp_login, etc.)
  |- BuddyPress hooks (bp_activity_posted, etc.)
  |- REST API (POST /events)
  |- WP-CLI (wp wb-gamification points award)
  |- Manifest files (auto-discovered)
       |
Event Normalization -> WB_Gam_Event
       |
Rule Evaluation Engine
  |- PointsEngine  -> append-only points ledger
  |- BadgeEngine   -> rule-based badge awards
  |- LevelEngine   -> threshold-based progression
  |- ChallengeEngine -> time-bound goals
  |- StreakEngine   -> daily/weekly tracking
  |- KudosEngine   -> peer recognition
       |
Output Consumers
  |- Gutenberg blocks (17 blocks)
  |- BuddyPress (profile, directory, activity)
  |- REST API (18 controllers)
  |- Webhooks (Zapier, Make, n8n)
  |- Toast notifications
  |- Your custom code (hooks + PHP API)
```

---

## Building a Third-Party Integration

Stay on these surfaces. They are the ones meant for outside code.

| You need | Use | Avoid |
|---|---|---|
| Read a member's points, level, badges, streak | [Helper functions](40-helper-functions.md) | Calling `WBGam\Engine\*` classes or querying the tables |
| Award for something your plugin does | [Manifest file](30-manifest-files.md) or `wb_gam_register_action()` | Writing to the points table |
| React or change a value | [Actions](120-actions-reference.md) and [filters](130-filters-reference.md) | Editing plugin files |
| Let an AI tool or automation act | [Abilities](220-abilities.md) | Screen scraping the admin |
| Talk to another server or app | [REST API](140-rest-overview.md) with an API key, and [webhooks](190-webhooks-overview.md) | Cookie auth from outside WordPress |

- **Dates.** REST and webhook payloads keep the old `Y-m-d H:i:s` UTC field and add an `_iso` sibling ending in `Z`. Read the `_iso` one.
- **API keys.** Send the key in the `X-WB-Gam-Key` header. A key acts as the user who created it and reaches only `wb-gamification/v1` routes. A browser app on another site can send that header too, so never put a key with award rights in public JavaScript.
- **Importing history.** `POST /events/import` needs the "award points manually" capability.
- **Your add-on's settings.** Options named `wb_gam_*` are included in the settings export. A name containing `license`, `secret`, `token`, `password` or `api_key` is left out, so name secrets that way.
- **Your add-on's counted rows.** If it counts points history rows, protect them from pruning with `wb_gam_prune_protected_actions`.

---

## Extension Points

| Layer | How to extend | Documentation |
|-------|--------------|---------------|
| **Add actions** | Manifest file or `wb_gam_register_action()` | [Manifest tutorial](20-build-first-integration.md) |
| **Modify points** | `wb_gam_points_for_action` filter | [Hooks reference](110-hooks-overview.md) |
| **Custom badge rules** | `wb_gam_should_award_badge` filter | [Hooks reference](110-hooks-overview.md) |
| **React to events** | `wb_gam_after_points_award` action | [Hooks reference](110-hooks-overview.md) |
| **React to badges** | `wb_gam_after_badge_award` action | [Hooks reference](110-hooks-overview.md) |
| **React to levels** | `wb_gam_level_changed` action | [Hooks reference](110-hooks-overview.md) |
| **Custom display** | Shortcodes, blocks, or PHP API | [Blocks & shortcodes](../shortcodes-blocks/00-blocks-overview.md) |
| **External systems** | Webhooks or REST API | [Webhooks](190-webhooks-overview.md), [REST API](140-rest-overview.md) |
