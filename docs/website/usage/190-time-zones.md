# Time Zones

Every moment this plugin stores is kept in UTC, so nothing shifts when you move host or change the site time zone. What people see, and when the weekly jobs run, follow time zones as described here. Added in 1.7.2.

## What members see

Each member can pick **Show times in** in their Gamification preferences (the same panel as notification and privacy choices). Choose a city or a UTC offset. Leave it on **The site's time zone** to follow the site. Dates and times across the Hub, points history, kudos, badges and emails then read in that member's own zone. Leaderboard periods and daily limits still follow the site's calendar, so every member competes in the same day and week.

Developers can change the zone for one person or site with the `wb_gam_display_timezone` filter. See [Filters Reference](../developer-guide/130-filters-reference.md).

## When the weekly jobs run

Weekly jobs run at a time on your **site's** clock (Settings > General), not UTC:

| Job | Default |
|---|---|
| Leaderboard cohort promotion | Sunday 23:00 |
| New cohort assignment | Monday 00:05 |
| Leaderboard nudge | Monday 08:00 |
| Weekly email | Monday 08:30 |
| Badge expiry check | Friday 06:00 |
| Status retention check | Wednesday 18:00 |

If you change the site time zone, the next run moves to the new slot. Change a slot with the `wb_gam_weekly_job_slot` filter. WordPress runs scheduled jobs when someone visits the site, so on a very quiet site a job can start a little after its time.

## For API users

Date fields in REST responses keep their old `Y-m-d H:i:s` UTC value. Each also has an `_iso` sibling such as `created_at_iso` in ISO 8601 with a `Z` (for example `2026-10-17T19:09:21Z`), which clients should read. Webhook payloads use the same ISO form for `timestamp`.
