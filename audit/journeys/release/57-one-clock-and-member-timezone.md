---
journey: one-clock-and-member-timezone
plugin: wb-gamification
priority: high
roles: [administrator, member]
covers: [weekly-job-site-clock, member-timezone, date-label, rest-iso-dates, webhook-timestamp, clock-gate]
prerequisites:
  - "Site reachable at $SITE_URL"
  - "WP-CLI available from the site root"
estimated_runtime_minutes: 8
---

# One clock: stored in UTC, scheduled and shown in the right zone

Before 1.7.2 six weekly jobs were armed at fixed UTC instants while the jobs read the SITE week, four display paths
formatted dates their own way, and REST sent zone-less strings.

## Steps

### 1. Weekly jobs sit on site-local slots
- **Action**: `wp cron event list --fields=hook,next_run_gmt | grep wb_gam`, then `wp option update timezone_string America/Los_Angeles`, load wp-admin once (or `wp eval 'WBGam\Engine\WeeklySchedule::ensure_all();'`), list again, then restore the zone.
- **Expect**: `wb_gam_weekly_email` is Monday 08:30 in the site zone (16:30 UTC in Los Angeles in winter); after the change the pending run moves, with exactly one event per hook and none left at the old time.
- **On fail**: `WeeklySchedule::ensure()`, `Clock::next_site_weekday()`.

### 2. Old recurring events are converted
- **Action**: `wp eval 'wp_clear_scheduled_hook("wb_gam_weekly_email"); wp_schedule_event(time()+60,"weekly","wb_gam_weekly_email"); WBGam\Engine\WeeklySchedule::ensure("wb_gam_weekly_email");'` then `wp cron event list`.
- **Expect**: the hook shows no recurrence (single event) at the slot.
- **On fail**: `WeeklySchedule::ensure()` legacy branch.

### 3. A member's own zone
- **Action**: `PUT /members/me/preferences {"timezone":"Asia/Tokyo"}`; `{"timezone":"Mars/Base"}`; `{"timezone":""}`.
- **Expect**: 200; 400; 200. With Tokyo set, a points-history time shown to that member reads JST; leaderboard day boundaries are unchanged.
- **On fail**: `MemberPrefs::normalize_timezone()`, `Clock::display_timezone()`.

### 4. Profile control at 390px
- **Action**: open the member preferences panel at 390px and desktop, dark mode; change **Show times in**.
- **Expect**: select fits one row, saves on change, reverts with a notice on a failed save, reachable by keyboard.
- **On fail**: `assets/js/member-prefs.js`, `MemberPrefs::render_controls()`.

### 5. REST and webhook dates carry a zone
- **Action**: GET `/members/1/events`, `/api-keys`, `/rules`, `/webhooks`, `/challenges`.
- **Expect**: each UTC field has an `_iso` sibling ending in `Z`; a webhook delivery's `timestamp` is ISO 8601 UTC.
- **On fail**: `Clock::iso()`.

### 6. The gate holds
- **Action**: add `strtotime( 'next monday 08:00 UTC' );`, `wp_date( get_option( 'date_format' ), $ts );`, and a REST row `'created_at' => $row['created_at']` with no `_iso` to a scratch file, run `bash bin/check-clock-contract.sh`.
- **Expect**: exit 1, each construct named with file and line; the clean tree exits 0.
- **On fail**: Part 3 of `bin/check-clock-contract.sh`.
