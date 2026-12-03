# Leaderboard

The leaderboard ranks members by points earned over a selected time period. It updates automatically and can be embedded on any page.

Points a member spends (on a reward, a currency exchange, or a membership paid in points) do not count against them: spending never costs a member their place. Points taken away (an admin deduction, decay, a reversed award) do.

## Time Periods

The leaderboard supports four time periods:

| Period | What It Shows |
|---|---|
| All-time | Points earned since the member joined |
| Monthly | Points earned in the current calendar month |
| Weekly | Points earned in the current calendar week (Monday to Sunday) |
| Daily | Points earned today |

Each period is a separate leaderboard snapshot. Members who are active today appear on the daily leaderboard even if they rank lower on the all-time board.

## Group Scoping

When BuddyPress is active, you can scope the leaderboard to a single BuddyPress group. Members outside that group are excluded from the ranking. This lets you create group-specific leaderboards for course cohorts, team challenges, or private communities.

To scope a leaderboard to a group, set `scope_type="group"` and `scope_id` to the BuddyPress group ID in the block settings or shortcode.

## How Rankings Are Calculated

Leaderboard positions are calculated from the points ledger and stored in a snapshot cache. The cache is refreshed automatically on a schedule. This means:

- Very recent activity may take a short time to appear on the leaderboard
- Page loads are fast because the ranking query runs against the cached snapshot rather than recounting points from scratch

If you award points manually and need the leaderboard to update immediately, you can rebuild it from **Gamification > Tools > Export and maintenance**.

## Browsing the Whole Leaderboard

Themes and apps can page through a board with **Next** links instead of stopping at the top 10 or 100. The all-time board can be browsed all the way down, however large the community. The day, week and month boards go down to rank 500.

Paging only moves forward, and "Page X of Y" is informational: there is no jump-to-page, because reaching page 3,000 of a large board directly would be slow for every visitor. Members tied on points share one rank, even when the tie falls across two pages.

For developers: `wb_gam_get_leaderboard_page()` and `wb_gam_get_leaderboard_total()` (see the [helper functions](../developer-guide/40-helper-functions.md)), and the `cursor` parameter of the REST leaderboard route. Reading beyond the first page over REST needs a logged-in caller by default; the `wb_gam_leaderboard_anon_paging` filter opens it to visitors on sites that want that, because deep paging lets anyone read every member's name, avatar and points.

## The "Your Rank" Section

When a logged-in member views the leaderboard, the block highlights their current rank below the top list even if they are not in the visible top section. This way every member can see where they stand regardless of their position. A member who has no points in the period yet is shown as not ranked yet, never as "#0".

## Member Opt-Out

Members can opt out of appearing on the leaderboard by unticking **Show me on leaderboards** under **Your gamification choices** on their own profile. An opted-out member is excluded from all leaderboard snapshots, and the leaderboard's member count follows the change at once. Admins cannot override a member's opt-out choice.

See the Privacy documentation for more details on how to access preference settings.

## Adding the Leaderboard to a Page

**Using the Gutenberg block:**

1. Edit any page.
2. Click the block inserter (+) and search for **WB Gamification Leaderboard**.
3. Add the block. Use the sidebar panel to set the period, limit, and group scope.
4. Publish or update the page.

**Using a shortcode:**

```
[wb_gam_leaderboard period="week" limit="10"]
[wb_gam_leaderboard period="all" limit="20" scope_type="group" scope_id="5"]
```

Available `period` values: `all`, `month`, `week`, `day`

## Top Members Block

For a compact podium-style display of the top 3 members, use the **Top Members block** instead. It shows avatars in a visual podium layout and is well-suited for homepage sections or sidebars.

```
[wb_gam_top_members limit="3" layout="podium"]
[wb_gam_top_members limit="5" layout="list" show_badges="1"]
```
