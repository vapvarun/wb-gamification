# What's New in 1.7.1

**Included in Free.** Version 1.7.1 makes privacy and exclusion mean one thing everywhere, tightens the admin screens, and fixes the cases where points, ranks or pages did not match what you set. Nothing you set before is lost.

## What you should do

- **Nothing is required.** Every setting carries over.
- **Renamed your points?** Set both the display name and the name for one under **Earning > Point types**, so member text reads "1 Star" and "5 Stars". See [Multi-currency points](../features/10-multi-currency-points.md).
- **Using Rank automation to add roles?** Check your rules. A rule that adds a role able to manage the site or its people, or a role with staff permissions, no longer runs. See [Rank automation](../usage/50-rank-automation.md).
- **Developers:** three new hooks, `wb_gam_module_toggled`, `wb_gam_nudge_close_gap` and `wb_gam_hub_excluded_notice`. See the [Actions reference](../developer-guide/120-actions-reference.md) and [Filters reference](../developer-guide/130-filters-reference.md).

## For members

- **"Show my level and points" hides it everywhere.** When a member unticks it, other people no longer see their level and points on the profile, the Hub, the blocks, the member directory, the REST API, GraphQL or the profile's share preview. See [Privacy](../features/200-privacy.md).
- **Your site's point name everywhere.** The Hub, blocks, toasts and emails use the name you chose, with the right singular and plural.
- **A clearer Hub.** Visitors get **Sign up** when registration is open. A member with no points this week reads "Not ranked yet this week". An excluded member is told their points are not being recorded. See [Gamification Hub block](../shortcodes-blocks/160-hub.md).
- **Submissions.** Sending the same thing twice while it waits is refused with a clear message. See [Submissions](../features/120-submissions.md).
- **Pages fit your theme.** Profile and badge share pages use your theme's header and footer on block themes too, and work with Plain permalinks. See [Public profile pages](../features/150-public-profile-pages.md).

## For site owners

- **Exclusion has one meaning.** An excluded member is off every leaderboard and count, and gets nothing from bulk awards, badges, the login bonus or approved submissions. Saving Access refreshes the boards at once. See [Member Access](../usage/90-member-access.md).
- **Hand awards keep their note.** The note you write appears in the member's history. Single, bulk and REST awards are limited to 10,000 points per member, so a mistyped extra zero is refused. See [Award points](../usage/60-manual-awards.md).
- **Reset covers every point type,** and is recorded even when the balance is already zero. See [Member management](../features/220-member-management.md).
- **Submissions explain themselves.** An approval that can't pay tells you why, and pending or rejected submissions can be deleted.
- **Streaks screen** has a Rank column, a history of admin changes, and dates in your site's time zone. See [Streaks](../features/70-streaks.md).
- **Multipliers** explain how they stack, and the Condition column shows only when a multiplier has one. See [Point multipliers](../usage/130-point-multipliers.md).
- **Setup** lists the daily login bonus and your real badge count, and **Send me a test toast** is now a preview that awards nothing. See [Setup wizard](../getting-started/20-setup-wizard.md).
- **Admin forms** show the reason under the field that caused it, and actions like **Revoke** ask before they run. API keys and webhooks update in place, including your first key and the empty state after the last delete.
- **Leagues** form this week's groups as soon as you switch them on. See [Modules](../usage/100-modules.md).

## Fixes

- A comment held for moderation pays once, when approved.
- The leaderboard count follows opt-outs and suspensions straight away.
- Rank automation never grants a role that can manage the site, or a staff role.
- Revoking a reward purchase no longer adds to a member's earned total, and the conversion preview matches the result.
- A badge's closing date is kept as you set it, in your site's time zone.
- Deleting a Jetonomy poll, or the topic that holds it, takes voters' poll points back.

## Security

- REST arguments are checked against their limits.
- A member's hidden standing is never returned to another viewer.
