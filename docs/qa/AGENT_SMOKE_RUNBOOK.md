# Agent Smoke Runbook — WB Gamification Pre-Release

**Audience:** a browser-capable agent (Claude Sonnet) with Playwright MCP + WP-CLI Bash + MySQL access, OR a human QA person with the same access. Both should be able to execute every step of this runbook.

## How to read this runbook

Each **C** and **E** step describes a **customer contract**: what the feature promises, why it matters, the surfaces it touches, and what "working" looks like in customer terms. It does NOT prescribe Playwright selectors, REST paths, or DB queries. Read the relevant plugin code, pick the right mechanism, and verify the contract.

Where a **journey file** already exists under `audit/journeys/`, the step lists it as the **deterministic skeleton** — execute the journey verbatim first; if it passes, the contract is satisfied. If the journey passes but the contract still feels broken (a corner the journey doesn't cover), record the deviation as a failure.

**D** (regression guards) stays specific — those are repros of past incidents; the exact fixture IS the contract.

Infrastructure sections (preconditions, output contract, debug-log protocol, fixture cleanup, failure protocol) stay specific because they are the stable machinery the walk rides on.

## Global preconditions

- Working directory: `/Users/varundubey/Local Sites/wb-gamification/app/public`
- Site URL: `http://wb-gamification.local`
- WP path: `/Users/varundubey/Local Sites/wb-gamification/app/public`
- WP-CLI template: `wp --path="$WP_PATH" <cmd>`
- Admin auto-login: `?autologin=1` on any front-end URL (admin = user 1)
- Per-user auto-login: `?autologin=<user_login>` (e.g. `?autologin=qa_member`)
- Playwright: reuse one Chromium session. Restart with `browser_close` + `browser_navigate` if it dies.
- Debug log: `wp-content/debug.log`
- Release target: value of the `WB_GAM_VERSION` constant (read with `wp eval 'echo WB_GAM_VERSION;'`)
- Plugin path: `wp-content/plugins/wb-gamification`
- Manifest: `audit/manifest.json` — canonical inventory of REST routes, blocks, tables, hooks
- Role matrix: `audit/ROLE_MATRIX.md` — which routes are public, member-only, admin-only

## Agent output contract

At the end of the walk, write exactly one JSON file to
`wp-content/plugins/wb-gamification/docs/qa/.last-smoke-pass.json`:

```json
{
  "release_version": "<WB_GAM_VERSION>",
  "ran_at": "<ISO 8601 UTC>",
  "site": "http://wb-gamification.local",
  "agent": "sonnet",
  "sections": {
    "A_fresh_install":     { "pass": N, "fail": N, "skipped": N },
    "B_upgrade":           { "pass": N, "fail": N, "skipped": N },
    "C_core_flows":        { "pass": N, "fail": N, "skipped": N },
    "D_regression_guards": { "pass": N, "fail": N, "skipped": N },
    "E_integrations":      { "pass": N, "fail": N, "skipped": N },
    "F_cross_browser":     { "pass": N, "fail": N, "skipped": N }
  },
  "journey_runs": [
    {
      "slug": "<journey-slug>",
      "path": "audit/journeys/customer/01-earn-points-via-rest.md",
      "outcome": "PASS | FAIL",
      "duration_seconds": N,
      "failure_step": null,
      "expected": null,
      "actual": null
    }
  ],
  "failures": [
    {
      "id": "C.member.earn-points",
      "origin": "from | for",
      "triage_note": "one line on why you classified it that way",
      "expected": "...",
      "actual": "...",
      "url": "...",
      "screenshot": "...",
      "journey": "<slug or null>"
    }
  ],
  "debug_log_issues": [
    {
      "section": "C.member.earn-points",
      "level": "fatal | warning | notice | deprecated",
      "origin": "from | for",
      "line": "<verbatim debug.log line>",
      "file": "<path>:<lineno>"
    }
  ],
  "manual_required": [
    "Firefox Desktop: composer time picker on community-challenges block",
    "Safari iOS 390px: leaderboard block rows"
  ]
}
```

Also emit a Basecamp draft for every failure using the template in the **Failure protocol** section. The calling Opus session files them as real cards in the Bugs column of project `47162271`.

## Fixture cleanup (before every walk)

Delete leftover test data from prior runs. Exact WP-CLI eval is permitted here because this is infrastructure, not a feature check.

Cleanup is keyed on the **fixture users**, not on a marker string in the row.

`wb_gam_points` is `(id, event_id, user_id, action_id, points, point_type, object_id,
created_at)` — it has no `reason` and no `metadata` column, so there is nothing in a
ledger row to pattern-match on. (Until 1.6.4 this block tried to `DELETE ... WHERE reason
LIKE '%journey_smoke%'`, which matched nothing, cleaned nothing, and logged a
`Unknown column 'reason'` database error on every single run.)

Do NOT "fix" that by deleting ledger rows whose `event_id` no longer resolves. Event
retention prunes `wb_gam_events` on a live site while the points stay — orphan-deleting
would destroy real member balances.

```bash
# Set WP_PATH to whichever site the plugin is installed in on THIS machine.
WP_PATH="/Users/vapvarun/Local Sites/buddynext-dev/app/public"
wp --path="$WP_PATH" eval '
global $wpdb;

// Every table this walk writes to is user-scoped, so the fixture users are the key.
$logins = array( "qa_admin", "qa_editor", "qa_member", "qa_member2", "qa_external" );
$ids    = array();
foreach ( $logins as $login ) {
    $u = get_user_by( "login", $login );
    if ( $u ) {
        $ids[] = (int) $u->ID;
    }
}

if ( $ids ) {
    $in = implode( ",", array_map( "intval", $ids ) );

    // These are all keyed on user_id.
    $tables = array(
        "wb_gam_points",
        "wb_gam_events",
        "wb_gam_user_totals",
        "wb_gam_user_badges",
        "wb_gam_streaks",
        "wb_gam_notifications_queue",
    );
    foreach ( $tables as $t ) {
        $wpdb->query( "DELETE FROM {$wpdb->prefix}{$t} WHERE user_id IN ({$in})" );
    }

    // Kudos is NOT keyed on user_id — it is (giver_id, receiver_id). Clean both sides.
    $wpdb->query( "DELETE FROM {$wpdb->prefix}wb_gam_kudos WHERE giver_id IN ({$in}) OR receiver_id IN ({$in})" );
}

wp_cache_flush();
echo "fixtures cleaned for " . count( $ids ) . " user(s)\n";
'
```

If `qa_admin` / `qa_editor` / `qa_member` / `qa_external` users do not exist, seed them (per `plan/QA-MANUAL-TEST-PLAN.md` § Setup B):

```bash
for u in "qa_admin:administrator" "qa_editor:editor" "qa_member:subscriber"; do
  login="${u%%:*}"
  role="${u##*:}"
  wp --path="$WP_PATH" user create "$login" "$login@example.test" --role="$role" --user_pass="$login" 2>/dev/null || true
done
```

## Debug log protocol

Enable WP_DEBUG + WP_DEBUG_LOG + WP_DEBUG_DISPLAY=false for the entire walk. Baseline `wp-content/debug.log` byte count. After every section, diff new lines and record `Fatal error:` / `Warning:` / `Notice:` / `Deprecated:` entries into `debug_log_issues[]`. Treat any new non-info line as a failure unless explicitly whitelisted.

Whitelist (`origin: for`, do not block):
- BuddyPress / WooCommerce / bbPress notices that fire whether or not gamification is loaded
- Theme deprecations from Reign / Twenty-Twenty-Five
- Action Scheduler "Scheduled action ... was unable to be triggered" only if the schedule was deleted by fixture cleanup

```bash
BASELINE_SIZE=$(wc -c < "$WP_PATH/wp-content/debug.log" 2>/dev/null || echo 0)
# after each section:
tail -c +$((BASELINE_SIZE + 1)) "$WP_PATH/wp-content/debug.log" 2>/dev/null \
  | grep -vE "^\s*$|^\[cli\]" \
  | grep -E "PHP (Fatal|Warning|Notice|Deprecated)"
```

At walk end, archive the diff window to `docs/qa/.debug-log-<release_version>-<ran_at>.txt`.

## Sibling-plugin masking — deactivate before any "did OUR package ship this?" check

**A `class_exists()` check about a bundled library passes on a dirty site whether
or not our copy shipped.** Other Wbcom plugins bundle the same libraries —
`wpmediaverse` vendors the identical EDD SL SDK — and whichever loads first
satisfies the class for everyone else.

Not hypothetical: it is why **1.6.2 shipped broken**. The batch Docker test
reported the SDK present because a sibling had already loaded
`EasyDigitalDownloads\Updater\Versions`; on a clean single-plugin install it hard
fatalled. During the 1.6.4 walk the same masking produced a false PASS **twice in
one session** — once on SDK presence, once on the degrade check, which read
200 / 200 / 0 fatals while the isolated truth was 500 / 500 / 3 fatals.

For any check whose question is *"did our package ship this?"*:

```bash
# 1. Deactivate every other plugin. Masking is silent, so this is not optional.
wp plugin deactivate $(wp plugin list --status=active --field=name \
  | grep -v '^wb-gamification$') --allow-root

# 2. Assert the file the class came FROM, not merely that it exists.
wp eval 'echo (new ReflectionClass("\\EasyDigitalDownloads\\Updater\\Versions"))->getFileName();'
#    must resolve under wb-gamification/, not another plugin

# 3. Reactivate afterwards — the sandbox is shared.
```

Applies to bundled-SDK presence, the degrade check (hide `libs/*/src`, expect a
soft admin notice and never a fatal), and anything asserting an autoloader or
vendor tree. **`class_exists()` alone is never sufficient evidence** — resolve the
defining file.

## Journey-aware execution model

This runbook leverages the existing journey corpus under `audit/journeys/`. For each C / E step that lists a `**Journey:**` pointer:

1. **Run the journey verbatim** — read the markdown, execute every step against `$SITE_URL`, write `audit/journey-runs/<run-id>/<slug>.json`. Append the result to `journey_runs[]` in the smoke report.
2. **If the journey passes**, the contract is satisfied for the steps the journey covers.
3. **Cross-check the contract** for surfaces the journey doesn't touch (UI presence, mobile breakpoint, dark-mode contrast). Record any deviations as failures with `journey: <slug>` set.

For C / E steps without a journey pointer, walk the contract from scratch — exercise the UI as a user would AND confirm the server-side effect (DB row, REST response, email queued, action scheduler queued).

---

## A — Fresh install (skip on live dev sites)

### A1 — Activation routing
**What to verify:** after a clean activation, the plugin's REST routes respond 200 on the very first request, the hub page exists, and the rewrite rules contain the plugin's routes.
**Why it matters:** activation hooks not firing means a customer's first impression after install is a 404.
**Acceptance:** `GET /wp-json/wb-gamification/v1/openapi.json` returns 200 on first request after activating; `wp option get wb_gam_hub_page_id` returns a numeric ID; `rewrite_rules` option contains `wb-gamification`.

### A2 — Database schema in place
**What to verify:** every custom table listed in `audit/manifest.json` `.tables` exists (count it there; it changes between releases) and the stored db-version option matches `DbUpgrader::TARGET`.
**Acceptance:** `wp wb-gamification doctor` reports schema OK; `SHOW TABLES LIKE 'wp_wb_gam_%'` returns as many rows as `counts.tables` in `audit/manifest.summary.json` (26 in 1.6.8).

### A3 — Setup renders + auto-redirects
**What to verify:** the activation hook arms a persistent redirect signal (option `wb_gam_pending_setup_redirect`); the next admin page load consumes it and lands the admin on **Gamification Setup** (Tools > Setup). Setup renders four steps in one form: Your community, How members earn, What members get, Review and launch. Nothing is saved before **Launch gamification**. Launch writes only existing options (`wb_gam_enabled_{id}`, `wb_gam_points_{id}`, `wb_gam_action_overrides` daily_cap/weekly_cap only, `wb_gam_leaderboard_authority` when Jetonomy is active, `wb_gam_profile_public_enabled` unless the host decides privacy, `wb_gam_email_level_up`, `wb_gam_email_badge_earned`, `wb_gam_weekly_email_enabled`), then `wb_gam_wizard_complete = true`, and redirects to `?page=wb-gamification&setup=complete`. The Setup URL stays reachable after completion and opens with the site's current values.
**Why it matters:** broken first-run = customer leaves before configuring anything; broken re-run = admins can't change plugins or pace without editing every action by hand.
**Acceptance:** after `deactivate → activate → load any /wp-admin/* URL`, user lands on `?page=wb-gamification-setup` with four step panels in the DOM. `wb_gam_pending_setup_redirect` is deleted post-redirect. Step 1 lists one card per plugin with actions ("+ Pro" add-ons merged into their plugin) plus "WordPress basics are always included". Launch writes only the options above (no `wb_gam_template`), and Overview > Dashboard shows "Finish setting up". **Skip setup, I'll configure it myself** writes only `wb_gam_wizard_complete`. On a re-run the pace defaults to **Keep my limits** (leaves `wb_gam_action_overrides` untouched) and the skip link reads **Leave without changes**. The "Welcome to WB Gamification!" admin notice (**Open setup** / **No thanks**) appears on plugin admin pages until completion, never after.

---

## B — Upgrade from previous version (skip if no prior version)

### B1 — Migration runs quietly, existing data still works
**What to verify:** bumping from the prior stable version to this build completes with zero debug.log entries during the activation HTTP request; pre-existing events / points / badges / challenges still render and function; denormalized totals (`wb_gam_user_totals`) remain in sync.
**Acceptance:** new debug.log lines during upgrade = 0; sample three pre-existing users and confirm `MembersController::get_points` returns the same total as the sum of their ledger rows.

### B2 — v1.0 → v1.1 cosmetic-table drop
**What to verify:** the `upgrade_to_1_1_0()` migration drops `wb_gam_cosmetics` and `wb_gam_user_cosmetics` tables AND no orphan references survive.
**Reference:** `plan/QA-MANUAL-TEST-PLAN.md` § Persona 6.3.
**Acceptance:** `SHOW TABLES LIKE 'wp_wb_gam_cosmetic%'` returns 0 rows on a v1.0 → v1.1 site.

### B3 — Granular-cap registration on upgrade
**What to verify:** the upgrade registers the eleven `wb_gam_*` capabilities on the administrator role (count as of 1.6.6; read `Capabilities` for the list).
**Reference:** `plan/QA-MANUAL-TEST-PLAN.md` § Persona 6.4.
**Acceptance:** `wp eval 'print_r((array) get_role("administrator")->capabilities);' | grep wb_gam_` returns one line per key of `Capabilities::CAPS` in `src/Engine/Capabilities.php` (11 in 1.6.8).

---

## C — Core customer flows

Persona ladder: **Anonymous → Member → Editor (granular cap) → Admin**. Pick a real test user from each persona. Cover desktop 1280px and mobile 390px where relevant. Cover light + dark theme where the surface themes (every block does).

Each step is a contract — exercise it from the UI AND confirm the server-side effect. Where a journey is listed, run it first.

### C.anon.hub-renders
**Customer contract:** the Member Hub page is publicly viewable and shows a logged-out visitor a clear
invitation to log in. The hub is a member's personal dashboard -- points, streak, nudges, their own
badges -- so there is nothing in it to render for someone who is not a member. It deliberately returns
a single "Join the community" card with a login link, and nothing else.
**Why it matters:** a 200 with a working login path. A fatal or a blank page here is the failure.
**Acceptance:** hub URL returns 200 anonymously; the guest card renders (`.gam-page--guest`,
`.gam-nudge`) with a login link pointing back to the hub. NO leaderboard/badge tiles are expected inside
the Hub block. Other blocks the owner placed on the same page (the model site has a Top Members list)
are page content, not the Hub: judge them under their own rows.

> This contract previously claimed the anonymous hub renders "leaderboard preview, recent badges, top
> members" tiles. It never did -- the guest early-return has been there since the hub block shipped
> (c2de2af). Two smoke runs dutifully reported the mismatch as a bug against code that was doing
> exactly what it was written to do. **The doc was the defect.**
>
> Whether the anonymous hub *should* show a public preview (a leaderboard top-3 is public data anyway,
> and an empty "log in" page is a wasted acquisition surface) is a fair product question -- but it is a
> feature, and it belongs on a card, not in an acceptance criterion that fails every release.

### C.anon.leaderboard-block
**Customer contract:** the leaderboard block renders for logged-out visitors, shows real ranks, and the period selector switches the dataset without page reload.
**Journey:** `audit/journeys/customer/02-view-leaderboard-block.md`
**Acceptance:** journey passes; AND on mobile 390px every row stays inside the viewport (the block has no period switcher; the period is a block attribute); AND in dark mode the contrast ratio of rank text vs background ≥ 4.5:1.

### C.anon.public-rest-allowlist
**Customer contract:** every route in the documented public allowlist (21 `__return_true` routes as of 1.6.6; the security journey holds the list) serves anonymously; the 7 auth-required endpoints reject anonymously; the 6 admin-required endpoints reject both anonymous and subscriber.
**Journey:** `audit/journeys/security/01-rest-public-allowlist.md`
**Why it matters:** silent permission drift on these endpoints exposes the entire engine to abuse.
**Acceptance:** journey passes with 0 failures.

### C.anon.member-private-allowlist
**Customer contract:** member-private routes (`/members/me/...`, `/leaderboard/me`, `/kudos/me`, `/redemptions/me`, `/challenges/<id>/complete`) reject anonymous AND reject reads-of-other-users from a logged-in non-admin.
**Journey:** `audit/journeys/security/02-rest-member-private-allowlist.md`
**Acceptance:** journey passes.

### C.member.earn-points
**Customer contract:** a logged-in member triggering a registered action (e.g. publish a post, leave a comment) earns the action's configured points within one async cycle. The total reflects on `/members/<id>/points` and on the Hub page.
**Journey:** `audit/journeys/customer/01-earn-points-via-rest.md`
**Why it matters:** if this regresses, every other engine (badges, levels, streaks, leaderboard, recap) silently breaks because they all read off the same ledger.
**Acceptance:** journey passes; AND a manual UI walk (publish a real post, and comment on another member's post, as `qa_member`) produces the configured +N points within 5s; AND the Hub page reflects it on next reload; AND the same comment on the member's OWN post earns nothing; AND `POST /events` as `qa_member` answers 403 (since 1.6.8 points come only from observed activity: the route needs `wb_gam_manage_members`).

### C.member.first-badge-unlock
**Customer contract:** a member's first qualifying action unlocks the relevant badge within 60s, the toast notification fires, and the badge appears on their profile + on the public badge share URL.
**Reference:** `plan/QA-MANUAL-TEST-PLAN.md` § Persona 4.2.
**Acceptance:** badge row appears in `wb_gam_user_badges`; toast renders client-side; share URL `/?wb-gam-share=<badge_slug>` returns 200 with OG tags.

### C.member.kudos
**Customer contract:** a member can give kudos to another member with a message; the recipient's kudos feed updates; a repeat kudos to the same receiver is still recorded but earns no points, and the giver's daily ceiling stops further sends.
**Acceptance:** POST `/kudos` returns 201 with `{success, receiver_id, daily_remaining, can_send}` (`daily_remaining` counts kudos that still earn points, default 5 a day); a second POST to the same receiver also returns 201, the giver's ledger gains no second award, and `daily_remaining` stays where the first POST left it (2 to one member leaves 4 of 5, not 3); past the daily ceiling (default 50, filter `wb_gam_kudos_daily_ceiling`) POST returns 429 with code `wb_gam_kudos_daily_ceiling`; the kudos block on the recipient's profile shows the new entry.

### C.member.streak
**Customer contract:** a member who completes a daily-tagged action on consecutive days sees their streak counter increment; missing a day resets the counter; the streak block renders the right state across desktop and mobile.
**Acceptance:** seed two consecutive day events; `wb_gam_streaks` shows `current_streak = 2`; streak block renders "🔥 2 day streak"; skipping a day, the next event resets to 1.

### C.member.challenge-complete
**Customer contract:** a member working on an individual challenge sees their progress update after each qualifying event; on completion, the reward (points / badge) is granted and the challenge moves to "completed" state on the challenges block.
**Acceptance:** challenge progress increments after each event; completion fires the `wb_gamification_challenge_completed` action; reward grant verifiable via the points ledger.

### C.member.community-challenge
**Customer contract:** a community challenge with a group target shows aggregate progress on the community-challenges block; once the target hits, every contributing member gets the configured reward and the challenge transitions to "won".
**Reference:** `plan/QA-MANUAL-TEST-PLAN.md` § Persona 4.4.
**Acceptance:** seed three users contributing to one community challenge; aggregate progress equals the sum of their contributions; reward grants land in each user's ledger.

### C.member.cohort-rank
**Customer contract:** the cohort-rank block on a member's profile shows their rank within their cohort (signup-week / role / custom group), with an honest empty state if the cohort has fewer than 3 members.
**Reference:** `plan/QA-MANUAL-TEST-PLAN.md` § Persona 4.5.
**Acceptance:** block renders rank for a populated cohort; renders the configured empty state for a cohort of 1.

### C.member.year-recap
**Customer contract:** the year recap block produces a shareable summary (top earned action, top badges, longest streak) for any member who has any events in the year.
**Reference:** `plan/QA-MANUAL-TEST-PLAN.md` § Persona 4.7.
**Acceptance:** recap renders for `qa_member` after the earlier earning steps; share URL works; empty state renders for users with zero events.

### C.member.redemption
**Customer contract:** a member with sufficient points can redeem a configured reward; their balance debits exactly once; the redemption shows on `/redemptions/me`; insufficient balance produces a clean error, not a fatal.
**Acceptance:** POST `/redemptions` with sufficient balance returns 201; balance decrements by `points_cost`; insufficient-balance attempt returns 400 with code `wb_gam_redemption_insufficient`.

### C.member.bp-achievements-tab
**Customer contract:** with BuddyPress active, a logged-in member's profile shows an "Achievements" tab (nav slug `achievements`) with four sub-tabs - Overview, Badges, Points, Streak. Each sub-tab renders the matching member surface (Overview = points + streak summary, Badges = earned + locked badges, Points = points history, Streak = streak block) reusing existing blocks through `WBGam\Engine\MemberSurface`, with no duplicated display logic.
**Why it matters:** this is the primary member-facing surface on BuddyPress sites; broken means members can't see their own progress.
**Acceptance:** visit a member's BP profile - the Achievements tab is present with `item_css_id` `wb-gam-achievements`; navigating to `/members/<user>/achievements/badges/`, `/points/`, `/streak/` each renders its surface without a PHP Notice/Warning/Fatal; the default sub-action is `overview`. Confirm the rendered HTML passes through the `wb_gam_member_surface_html` filter (the same markup appears on the mapped Hub page surface).

### C.member.wc-account-achievements
**Customer contract:** with WooCommerce active, a logged-in customer sees an "Achievements" item in the My Account nav that resolves at `/my-account/achievements/` and renders the self-scoped Hub surface plus a link to the mapped Hub page. The endpoint exists ONLY when WooCommerce is active.
**Why it matters:** stores running WooCommerce without BuddyPress still need a member-facing gamification surface.
**Acceptance:** with WooCommerce active and permalinks flushed, `/my-account/achievements/` returns 200 for the logged-in account owner and renders the member surface; the "Achievements" menu item appears in the My Account nav; with WooCommerce deactivated the endpoint is absent (no `achievements` query var registered, the URL 404s) and no fatal fires anywhere.

### C.member.learndash-profile-link
**Customer contract:** the LearnDash profile "My Achievements" hub link is OFF by default - it only appears when a site returns true from the `wb_gam_learndash_profile_link` filter. When enabled it links to the mapped Hub page.
**Why it matters:** the opt-in default prevents an unwanted nav item on every LearnDash install; the contract is "silent unless asked for".
**Acceptance:** with LearnDash active and no filter override, the LearnDash profile shows NO "My Achievements" link. After `add_filter( 'wb_gam_learndash_profile_link', '__return_true' )`, the link appears on the LearnDash profile and points at the Hub page. No fatal in either state.

### C.member.public-profile-default-on
**Customer contract:** a member's public profile at `/u/{username}` is viewable by default - it returns the profile page (200), NOT a 404. A member opts OUT by setting the per-user privacy flag to `'0'`; only that explicit value makes the profile private. The `wb_gam_profile_publicly_visible` filter can override per user.
**Why it matters:** before 1.5.2 every `/u/` profile 404'd because the gate required a flag nobody ever wrote (`D.public-profile-default-on`); the share/recap/OG surfaces all depend on this page resolving.
**Acceptance:** `/u/<existing_user_login>` returns 200 anonymously and renders the member profile with OG + Schema.org JSON-LD; setting that user's privacy pref to `'0'` makes `/u/<user>` answer 403 for anonymous visitors with the same "This profile is private" page an unknown login gets (so profiles cannot be enumerated), while the owner viewing their own page still gets 200; an unset/empty pref resolves to visible.

### C.member.toast-placement
**Customer contract:** toast notifications appear in the corner configured by the admin in Settings > Realtime (option `wb_gam_toast_position`, default `bottom-right`); the slide-in direction is corner-aware; the toast names what the points were for and never overlaps the theme header.
**Why it matters:** a toast pinned under a sticky header is invisible feedback; the placement setting lets each site avoid its own chrome.
**Acceptance:** Settings > Realtime exposes a placement selector with five positions (`bottom-center`, the default, plus `bottom-right`, `bottom-left`, `top-right`, `top-center`); changing it persists `wb_gam_toast_position`; triggering a points award renders the toast in the selected corner with award context text and no overlap of the theme's top nav/sticky header (verify at the top-* positions specifically). The `wb_gam_toast_position` filter overrides the saved option. On pages where BuddyNext renders its own toast stack (`bnToast`), wb-gamification toasts join that stack and BuddyNext decides the corner; verify the setting on a page outside BuddyNext.

### C.editor.granular-cap
**Customer contract:** an editor with `wb_gam_manage_badges` granted can create/list badges via REST, but is gated out of every other admin endpoint (rules, webhooks, manual award, redemption-store admin).
**Reference:** `plan/QA-MANUAL-TEST-PLAN.md` § Persona 3.
**Acceptance:** with cap granted, POST `/badges` returns 201 for editor; without cap, 403; cap holder still 403 on `/points/award`, `/rules`, `/webhooks`.

### C.admin.manual-award
**Customer contract:** an admin can manually award points to a member from the Award Points admin page AND via REST; a subscriber attempting the same is rejected (cap-drift sentinel).
**Journey:** `audit/journeys/admin/01-manual-award-points.md`
**Acceptance:** journey passes; AND the admin UI page renders without notice; AND the form's "user picker" autocomplete returns 200 with results.

### C.admin.13-pages-render
**Customer contract:** every Gamification admin page renders without a PHP Notice / Warning / Fatal AND every tab/AJAX surface on those pages loads without console error.
**Journey:** `audit/journeys/release/05-admin-9-pages-rest.md` (covers 9 of 13; the four remaining — Webhooks, Cohort Settings, Submissions, Point Type Conversions — are walked manually).
**Acceptance:** journey passes; AND a manual visit to each remaining admin page returns 200 + no debug.log entries.

### C.admin.api-keys
**Customer contract:** an admin can mint an API key, revoke it, and see usage stats; calls to `/events` with `X-WB-Gam-Key: <key>` succeed for active keys and 401 for revoked ones.
**Reference:** `plan/QA-MANUAL-TEST-PLAN.md` § Persona 5.5.
**Acceptance:** key creation persists to `wb_gam_api_keys`; revoked-key requests return 401 with code `wb_gam_invalid_api_key`.

### C.admin.webhooks
**Customer contract:** an admin can register an outbound webhook bound to one or more events; triggering the event fires a real HTTP POST to the configured URL with the documented JSON shape; the test-fire button delivers a parseable payload.
**Reference:** `plan/QA-MANUAL-TEST-PLAN.md` § Persona 2.6.
**Acceptance:** stand up a `webhook.site` URL; trigger `wb_gamification_points_awarded`; the webhook receives a POST with `event_id`, `user_id`, `action_id`, `points`.

### C.admin.recount
**Customer contract:** running `wp wb-gamification doctor --recompute-leaderboard` (or the admin UI button) restores any drift between the cached leaderboard snapshot and the live-query value.
**Acceptance:** corrupt the cache (`TRUNCATE wb_gam_leaderboard_cache`); recount restores it to a value matching the live SUM.

### C.notifications
**Customer contract:** every notification-triggering event (badge unlock, kudos received, challenge completion, level up) produces a BuddyPress notification (if BP active) AND/OR an email per the user's preference. The bell badge count updates without page reload.
**Acceptance:** on a BuddyPress site without BuddyNext, trigger a badge, level-up, challenge completion, kudos received and streak milestone for `qa_member`; each adds one `bp_notifications` row with `component_name = wb_gamification` and shows in the header bell and on Members > Notifications as its own sentence ("You earned a new badge: …", "You reached …", "You completed …", "7-day streak …", "… gave you kudos."), never a blank row; the "filter by" menu lists Badges earned, Level-ups, Kudos and the rest; a member with notifications set to None gets no row; with BuddyNext active no BuddyPress row is written. Emails per the member's preference in Mailpit (or the configured trap).

### C.cron
**Customer contract:** after activation, every expected cron / Action Scheduler event is registered; orphaned events are absent after deactivation; cron actually executes when triggered manually.
**Acceptance:** `wp cron event list | grep wb_gam_` returns the expected schedules; `wp action-scheduler run` processes any pending async events without fataling.

### C.realtime-transport-default
**Customer contract:** the shipped realtime transport is WP Heartbeat, NOT the SSE long-poll. Heartbeat ticks at 15s steady-state, bursts to 5s for ~30s right after an action, and near-suspends (120s) while the tab is backgrounded. SSE is opt-in only - it activates solely when a site returns true from the `wb_gam_sse_allowed` filter (default false).
**Why it matters:** the SSE long-poll pinned a PHP-FPM worker per logged-in page and did not scale to 100k users; the Heartbeat default is the scale fix for 1.5.2 (`D.heartbeat-default-not-SSE`).
**Acceptance:** on a logged-in front-end page, the realtime layer loads `assets/js/heartbeat.js` and the network trace shows Heartbeat admin-ajax ticks (no persistent `text/event-stream` SSE connection); `SSEController` permission resolves to false by default (`wb_gam_sse_allowed` returns false). After an award, ticks accelerate to ~5s briefly then settle back to 15s; backgrounding the tab drops the tick rate. Returning true from `wb_gam_sse_allowed` is the only way the SSE stream opens.

---

## D — Known-regression guards

Each row repros a past bug that caused customer pain. These rows stay specific on purpose: the exact fixture IS the contract.

| ID | Bug | Fixture + assertion |
|----|-----|---------------------|
| D.activation-rewrite | Activation hook didn't flush rewrite rules; first `/wp-json/wb-gamification/v1/leaderboard` request 404'd on a fresh site | Clean reactivate; first REST request returns 200 without manual permalink flush |
| D.cap-drift-manual-award | A change registered `wb_gam_award_manual` and granted it to subscribers, letting any logged-in user mint points | As `qa_member`, POST `/points/award` returns 403 with `code: rest_forbidden` |
| D.cosmetic-orphan-tables | v1.0 → v1.1 migration left `wb_gam_cosmetics` rows referenced by foreign-key from `wb_gam_user_badges` | After upgrade, `wb_gam_user_badges` has no rows referencing the dropped cosmetic tables |
| D.leaderboard-cache-drift | Cached leaderboard ranking diverged from the live SUM after an event burst | Snapshot cache; `TRUNCATE wb_gam_leaderboard_cache`; recompute returns identical ordering |
| D.streak-tz-offset | Streak counter reset across midnight in the user's local TZ, not site TZ — daily streak broke for east-coast users at 9pm site-time | Seed an event at 11:55 site-TZ; seed another at 00:05 site-TZ next day; `wb_gam_streaks.current_streak` increments to 2, does not reset |
| D.zero-points-rejected | POST `/points/award` with `points: 0` silently no-op'd instead of returning 400 | POST with `{points:0}` returns 400 code `rest_points_zero` |
| D.negative-points-debit | POST `/points/award` with negative points wrote a positive row instead of debiting | POST `{points:-50}` returns 201 with `debited:true`; ledger SUM decreases by 50 |
| D.events-no-points-column | The events table briefly grew a `points` column that drifted from the points ledger | `DESCRIBE wp_wb_gam_events` does not list a `points` column |
| D.kudos-cooldown-bypass | Sending two kudos in quick succession via parallel requests skipped the cooldown check | Two parallel POSTs to `/kudos` from the same user — exactly one returns 201, the other 429 |
| D.openapi-stale | OpenAPI spec endpoint returned an older schema after a routes change because the spec was cached | `paths` count from `/openapi.json` ≥ 30 and includes routes added in the current branch |
| D.dark-mode-block-contrast | Block tokens didn't re-derive in dark mode, producing low-contrast text on every block | Enter dark mode through the theme's own toggle (Reign: `.bx-color-mode-toggle__btn` until `html[data-bx-mode="dark"]`; there is no `body.wb-gam-dark` class). Every block's primary text passes WCAG AA (≥ 4.5:1, 3:1 for large text) against its computed background. The live guard gate (`wppqa_run_checks --mode full`) runs this on every presentation surface |
| D.mobile-tabs-clipped | Hub tabs at 390px scrolled off-screen with the active tab hidden | At 390px on `/wb-gam-hub`, the active tab is within the viewport on initial load |
| D.cli-replay-idempotent | `wp wb-gamification replay` re-awarded points for events already awarded | Run replay twice on the same event; ledger SUM is identical after both runs |
| D.public-allowlist-drift | A new admin route shipped without a `permission_callback`, accidentally going public | All routes outside the documented allowlist reject anonymous (covered by the security journey) |
| D.action-scheduler-orphan | Deactivation didn't unregister cron events; reactivation duplicated them | After deactivate-then-activate, `wp cron event list \| grep -c wb_gam_` matches the documented schedule count exactly |
| D.granular-cap-merge | An update overwrote the administrator's `capabilities` array instead of merging, dropping unrelated caps | After upgrade, `get_role("administrator")->capabilities` contains every pre-existing cap PLUS the eleven `wb_gam_*` caps |
| D.wizard-redirect-30s-too-short | Activation set a 30s `wb_gam_do_redirect` transient; any WP-CLI activate followed by minutes-later browser navigation silently dropped the redirect — admins never saw the wizard | After `wp plugin deactivate wb-gamification && wp plugin activate wb-gamification`, wait 5 minutes (or any duration > 30s), then load `/wp-admin/`. Expect HTTP 302 to `?page=wb-gamification-setup`. Verify `wb_gam_pending_setup_redirect` option is set immediately after activation and deleted after the redirect fires. The legacy `wb_gam_do_redirect` transient must NOT exist. |
| D.wizard-skip-applies-toggles | Old wizard's "Skip & configure manually" button still wrote the email + privacy toggle options, surprising admins who expected skip to mean "leave defaults alone" | Click **Skip setup, I'll configure it myself** (1.7.0 label); verify `wb_gam_email_level_up`, `wb_gam_email_badge_earned`, `wb_gam_email_challenge_completed`, `wb_gam_profile_public_enabled` options remain unset (engine ship-defaults stay in force) |
| D.wizard-rerun-blocked | Once `wb_gam_wizard_complete` was true, the wizard submenu was never registered, so visiting `?page=wb-gamification-setup` 404'd — no way to switch templates without a WP-CLI option-delete dance | After completing Setup, visit `/wp-admin/admin.php?page=wb-gamification-setup`. Page renders titled "Setup", every step shows the site's current values, the pace defaults to **Keep my limits**, and the skip link reads **Leave without changes**. Launching again rewrites the Setup options only; no `wb_gam_template` option is written (removed in 1.7.0). |
| D.kudos-double-fire-fatal | `KudosEngine::send()` fired `wb_gam_kudos_given` twice — once with 4 args, once with 3 args. `NotificationBridge::on_kudos_given` registered `accepted_args=4`; the 3-arg fire triggered `TypeError: missing $kudos_id` on every kudos send | Send a kudos via `KudosEngine::send( $giver, $receiver, 'msg' )`. Expect single `do_action('wb_gam_kudos_given', ...)` call with all 4 params, no PHP fatal in `wp-content/debug.log` |
| D.leaderboard-is-eventually-consistent (rewritten 1.6.8) | Until 1.6.8 the all-time board had two sources: REST pages read the live totals table, while the block, `/leaderboard/me` and BuddyNext's profile rank read the 5-minute snapshot, so one member saw two ranks (card 10389379202). Owner decision 2026-10-30: all-time is live everywhere. The 1.6.4 guard still stands: the `wb_gam_leaderboard_invalidated_at` option must not come back. | **All-time board and rank are live; day/week/month boards stay on the snapshot.** Award +900 to a mid-table member via REST, then immediately check the leaderboard block, hub leaderboard card, top-members block, `GET /leaderboard?period=all`, `GET /leaderboard/me` and BuddyNext's leaderboard page and profile rank: all show the same new rank and points. GET `/leaderboard?period=week` is expected NOT to move until the snapshot rebuild (`wp wb-gamification doctor --recompute-leaderboard`), and that is a pass. `wp option get wb_gam_leaderboard_invalidated_at` returns nothing. |
| D.kudos-cooldown-status | Kudos cooldown errors returned HTTP 422 with code `wb_gam_kudos_limit`; per-receiver cooldown was never implemented (giver could spam-kudos one receiver) | POST `/kudos` past the daily limit → expect HTTP 429 + code `wb_gam_kudos_daily_ceiling` (not 422). Send a kudos to receiver A; immediately send again to A → expect 201, and no second points row for the giver (since 1.6.8 a repeat is recorded but earns nothing; there is no per-receiver 429) |
| D.leaderboard-mobile-overflow | `.wb-gam-leaderboard__name` was a flex child without `min-width: 0`, so a long display-name pushed the row past 390px viewport — horizontal scroll on mobile | At 390px viewport on a page with the leaderboard block, every row stays inside the container (no horizontal scroll) even when names exceed 20 characters; `.wb-gam-leaderboard__name` has `min-width: 0` and `text-overflow: ellipsis` resolves correctly. The `@media (max-width: 640px)` block in `src/Blocks/leaderboard/style.css` tightens the row spacing and font-size |
| D.level-changed-double-fire | `LevelEngine::on_user_level_changed()` fired `wb_gam_level_changed` twice — once with `(user_id, int, int)`, once with `(user_id, ?array, ?array)`. Listeners typed for the array signature (`WebhookDispatcher::on_level_changed`, `TransactionalEmailEngine::on_level_up`, `NotificationBridge::on_level_changed`) crashed with `TypeError: Argument #2 must be of type ?array, int given` on every level-up | Award enough points to a user to cross a level threshold. Expect single `do_action('wb_gam_level_changed', $uid, ?array $new, ?array $old)`; no PHP fatal in `wp-content/debug.log` |
| D.leaderboard-snapshot-survives-rebuild (rewritten 1.6.4) | `write_snapshot()` stamped its rows with `current_time('mysql')` (site-local) and then deleted rows older than a `NOW()`-based cutoff (database UTC). On any site whose timezone is **ahead of UTC**, every row it had just written looked "old" and was deleted immediately — the rebuild wiped the snapshot it had just built, leaving the board permanently empty and every request falling through to a live aggregate. | Set the site to a timezone ahead of UTC (`wp option update timezone_string Asia/Kolkata`), run `wp wb-gamification doctor --recompute-leaderboard`, then assert `SELECT COUNT(*) FROM wp_wb_gam_leaderboard_cache` is **> 0** and `[wb_gam_leaderboard]` renders populated. Both the write stamp and the retention cutoff must come from the same clock (`SELECT NOW()`), never from `current_time()`. Restore the original timezone afterwards. |
| D.level-changed-listener-int-sig | After fixing `D.level-changed-double-fire` (engine side), the `TransactionalEmailEngine::on_level_up` and `NotificationBridge::on_level_changed` listeners still expected `int $old_level_id, int $new_level_id` — the legacy signature. Every level-up event triggered `TypeError: Argument #2 must be of type int, array given` in those listeners | Both listeners now accept `?array $new_level, ?array $old_level` matching the engine's canonical fire. Award enough points to cross a level threshold; expect zero PHP fatal in `wp-content/debug.log` from any of the three downstream listeners (WebhookDispatcher, TransactionalEmailEngine, NotificationBridge) |
| D.kudos-cooldown-bypass | Two parallel POST `/kudos` requests with the same `(giver, receiver)` pair both passed the `has_recent_kudos_to_receiver` read-check before either had written its row, then both INSERTed — bypassing the per-receiver cooldown gate via TOCTOU race | KudosEngine acquires an atomic `wp_cache_add()` lock keyed `kudos_lock_<giver>_<receiver>` for the cooldown window before the INSERT. Object cache `add` is atomic on Redis/Memcached; second concurrent caller gets `false` from `wp_cache_add` and returns the cooldown error. Test: send two parallel POSTs to `/kudos` (same giver+receiver); exactly one returns 201, the other 429 with code `wb_gam_kudos_busy` (the lock holder is mid-write; a sequential repeat answers 201 and earns nothing) |
| C.member.redemption-error-code | All redemption failures returned the generic `redemption_failed` error code — runbook contract specifies `wb_gam_redemption_insufficient` for insufficient-balance, `wb_gam_redemption_out_of_stock` for stock-zero, etc. Functional behavior was correct; the API contract was not | `RedemptionController::redeem()` now maps the engine's `result['reason']` (or matched substring of `result['error']`) to specific codes: `wb_gam_redemption_insufficient`, `wb_gam_redemption_out_of_stock`, `wb_gam_redemption_inactive`. Unknown reasons keep `redemption_failed` so future engine errors don't surprise clients |
| D.public-profile-default-on (v1.5.2) | Public profiles at `/u/{username}` 404'd for everyone - the visibility gate required a per-user flag that nothing ever wrote, so every member profile returned not-found | `ProfilePage::is_publicly_visible()` defaults ON: only an explicit `'0'` privacy pref makes a profile private. Test: `/u/<existing_user_login>` returns 200 (not 404) anonymously; setting the user's pref to `'0'` makes it 403 for anonymous, identical to an unknown login, while the owner still gets 200; unset/empty pref resolves to visible. Filter `wb_gam_profile_publicly_visible` can override per user |
| D.jetonomy-leaderboard-defer (v1.5.2) | On a Jetonomy site wb-gam's leaderboard is a duplicate ranking (wb-gam mirrors Jetonomy reputation 1:1 into points), so two competing leaderboards showed the same members in the same order | Deferral is OPT-IN since it became an owner choice: with Jetonomy active AND Settings > Leaderboard authority set to Jetonomy (`wb_gam_leaderboard_authority = jetonomy`; default `gamification`), `DisplayDefer` suppresses the `wb-gamification/leaderboard` + `wb-gamification/top-members` blocks and the `wb_gam_leaderboard` + `wb_gam_top_members` shortcodes (both render blank), AND the Hub block drops its `leaderboard` card (`render.php` `unset($wb_gam_cards['leaderboard'])`). Badges are NOT deferred - the badge-showcase block and badge surfaces still render. Override via `wb_gam_defer_leaderboard_to_jetonomy`. Test: with Jetonomy active, a page with the leaderboard block renders blank where the leaderboard was, the Hub has no Leaderboard card, but badge blocks/surfaces still render |
| D.toast-no-header-overlap (v1.5.2) | Toast notifications overlapped the theme's sticky header / top nav, hiding the points feedback | Admin-set placement via Settings > Realtime (option `wb_gam_toast_position`, default `bottom-center` since 1.6.5, corner-aware slide-in, filter same name). Test: set placement to a top-* corner; trigger a points award; the toast renders in that corner, names what the points were for, and does NOT overlap the theme's top nav / sticky header |
| D.heartbeat-default-not-SSE (v1.5.2) | The SSE long-poll was the default realtime transport - each connection pinned a PHP-FPM worker for its lifetime, which does not scale on a standard pool (100k-user sites exhausted workers) | Default transport is WP Heartbeat (`assets/js/heartbeat.js`): 15s steady, 5s burst for ~30s after an action, 120s near-suspend on hidden tabs. SSE is opt-in only - `SSEController` permission resolves to false unless `wb_gam_sse_allowed` returns true (default false). Test: on a logged-in front-end page the network trace shows Heartbeat admin-ajax ticks and NO persistent `text/event-stream` connection; SSE stream opens only after the filter returns true |
| D.membership-once-per-plan (v1.6.6) | "Activate a membership" paid 25 points again on every renewal, admin date change and monthly/yearly switch, because adapters re-announce the membership each time | `do_action('jetonomy_membership_activated', $uid, 5, 'qa')` three times: ledger gains +25 once. Then level `55`: +25 once (the `level_id` needle must not match `5`). With `add_filter('wb_gam_membership_level_earns', fn($e,$l)=>77==$l?false:$e,10,2)`, level `77` pays 0. The action is `async => false`, so each check is immediate |
| D.membership-not-a-course (v1.7.3) | "Activate a membership" paid 25 points for every free course enrolment (LearnDash, Tutor, Sensei, LifterLMS, MasterStudy), because Jetonomy announces every level it grants | With Jetonomy Pro and one course plugin active, enrol a member in a free course: the ledger gains no `jetonomy_membership_activated` row. Activate a paid plan (PMPro, RCP or MemberPress): +25 once |
| D.wpss-moderated-review-pays-once (v1.6.6) | With WP Sell Services review moderation on, a review was created pending and published by `wpss_review_moderated`, so the buyer was never paid | Set a review `pending`, fire `wpss_review_created` -> +0. Set `approved`, fire `wpss_review_moderated($id,'approved')` -> +10 (`wpss_review_approved`). Then `rejected` -> +0, `approved` again -> +0, re-fire `wpss_review_created` -> +0. Back-date ledger rows between steps so the 60s cooldown cannot mask the once-per-review guard. A seller's own order pays 0 |
| D.toast-shown-once (v1.6.6) | Each reader (page seed, Heartbeat, REST, SSE) kept its own position, so a toast showed once per reader: on one page by Heartbeat, then again by the next page seed | Award a member points, load a page as them (toast shows), then load a second page and watch 35s with Heartbeat ticking: no toast replays. Only `wb_gam_notif_cursor_member` advances. On upgrade, a member with only legacy `_heartbeat`/`_footer` cursors starts from the furthest one (`NotificationBridge::cursor()` returns the max) |
| D.toast-burst-summary (v1.6.6) | A new member reached their first page with six waiting toasts; the burst cap dropped the badge and the three-on-screen stack pushed the welcome toast and its progress link off screen | With 4+ unseen toasts, one toast renders: "+N Points and a new badge" (or "and N new badges"; the first-points welcome keeps this title and puts "Welcome aboard!" underneath), and a See my progress link to the member's profile. N equals the sum of the waiting awards. With 3 or fewer, they arrive one by one. Level-up / streak celebrations are not folded in |
| D.toast-hold-entry-screens (v1.6.6) | `wb_gam_hold_toasts` held only the page seed: Heartbeat, REST and SSE still delivered on sign-up / onboarding / checkout, and the toasts showed a second time on the feed | With BuddyNext 1.2.4 active, a new member lands on `/onboarding/`: no toast reader scripts load (`toast.js`, `heartbeat.js`, `sse.js` absent), no admin-ajax ticks in 20s, and `fetch_unseen()` count is unchanged. On the next ordinary page the held toasts show once (as a summary if 4+) |
| D.toast-phone-one-at-a-time (v1.6.6) | At 390px several toasts stacked over the page content | At 390px, award a badge and points in the same Heartbeat tick: they show one after the other, never more than one visible, in order. Repeat on a BuddyNext page (`/activity/`, `.bn-toast-container`) - same rule. No horizontal overflow |
| D.guest-no-heartbeat (v1.6.6) | The realtime broker loaded for every visitor, so each open guest tab hit admin-ajax every 15s (~270 queries each) for toasts a guest cannot have | Logged out, on a page with no leaderboard block: no `heartbeat.js` / `heartbeat.min.js`, zero admin-ajax requests in 20s. On a page with a leaderboard block the broker does load (live board). Logged in: broker loads on every page |
| D.action-labels-translatable (v1.6.6) | Engine-awarded reasons (login bonus, level up, points expired...) fell through to a title-cased id, which no translation could reach | For every `DISTINCT action_id` in `wp_wb_gam_points`, `wb_gam_get_action_label()` is not the title-cased id. `wb_gam_action_label` renames a built-in reason (`login_bonus` -> "Daily check-in") and leaves others unchanged |
| D.toast-position-applies (v1.6.6) | The Settings > Realtime corner was saved but ignored: `wbGamToast` was localized on `toast.js`, which prints after `toast-core.js`, and toast-core reads the config when it runs, so every site got bottom-center | Set `wb_gam_toast_position` to `top-right`, load any front-end page as a member: `window.wbGamToast.position === 'top-right'` AND `.wb-gam-toasts` has class `wb-gam-toasts--top-right`. The `wbGamToast` inline script prints before `toast-core.js` |
| D.year-recap-renders (v1.6.6) | The Year Recap block always showed "Your year in review will appear here..." because its guard read `total_points`, a key `RecapEngine` never returns; when it did render it was unstyled (no `style` in block.json), listed raw action ids, and the shared card style painted the dark hero white | As a member with points this year, a page with `<!-- wp:wb-gamification/year-recap {"year":<current>} /-->` shows the dark recap card: name and headline readable (white on the dark gradient), stat tiles, "Most Active" as action labels ("Create a post", not `bn_post_created`), section titles readable even when the theme colours `h3`. A year with no points shows the empty message on the same dark card. 390px: tiles wrap 2-up, no overflow |
| D.manual-award-feedback-and-notes (v1.6.6) | Award Points saved but reloaded to a blank form with no confirmation (the success toast died with the reload), and every row in Recent Manual Awards showed the member's latest note | Award a member +5 note "A", then +6 note "B", then -2 note "C": the history shows each row with its own note, newest first. Submitting the form shows "Points awarded." after the page reloads (carried in `sessionStorage` key `wbGamAdminFlash`, shown once). Every admin form with `data-wb-gam-rest-after="reload"` gets the same post-reload confirmation |
| D.first-challenge-create (v1.6.6) | On a fresh site the first challenge an owner created showed "There has been a critical error" although the row was saved, so a retry made a duplicate: `ChallengeEngine::bust_action_cache()` INSERTs the missing `wb_gam_challenge_cache_ver` option, which replaced `$wpdb->insert_id` before the read-back | `wp option delete wb_gam_challenge_cache_ver`, then create a challenge as an admin (UI or `POST /challenges`): 201 with the new row, exactly one row saved, no fatal in debug.log. Rules and webhooks creates read `insert_id` straight after their insert too |

Every customer-visible fix ships a matching D row in the same PR. After 2 clean releases of a D row, promote it into the main C/E flow.

---

## E — Integrations and graceful degradation

WB Gamification ships eight integrations. Each must satisfy two contracts: **(1)** the integration adds value when its host plugin is active, and **(2)** the integration is silent when its host plugin is absent.

### E.buddypress.activity-and-profile
**What to verify:** with BuddyPress active, posting an activity update (or receiving a comment on it) fires the configured `bp_activity_*` action; the user's profile shows the gamification tab with badges + points.
**Reference:** `audit/journeys/release/06-integration-graceful-degradation.md`
**Acceptance:** activity → event → points round-trip; profile tab renders.

### E.buddypress.directory
**What to verify:** the BP members directory ranks members by points when the gamification ranking is enabled; falls back to default ordering when disabled.
**Acceptance:** members directory list order matches leaderboard order.

### E.buddypress.notifications
**What to verify:** badge unlocks, kudos receives, level-ups appear in the BP notifications dropdown with correct deeplinks.
**Acceptance:** trigger each event class for `qa_member`; expected rows land in `bp_notifications`.

### E.woocommerce.purchase-event
**What to verify:** with WooCommerce active, a completed order fires the configured purchase action; refunding the order debits the awarded points (`RefundHandler`).
**Acceptance:** create + complete an order; ledger increments by configured points; refund the order; ledger decrements by the same amount.

### E.learndash.course-and-quiz
**What to verify:** completing a LearnDash lesson / quiz fires the configured action and grants points; grades respect any cap configured.
**Acceptance:** complete a sandbox lesson as `qa_member`; ledger reflects the grant; daily cap (if set) blocks further awards once hit.

### E.bbpress.topics-and-replies
**What to verify:** creating a topic / reply on a bbPress forum fires the configured action; the events show in the user's points history.
**Acceptance:** create topic + reply; both events land in `wb_gam_events` with correct `action_id`.

### E.elementor.widget
**What to verify:** the Elementor widget renders any of the 17 blocks inside an Elementor page; the widget settings round-trip on save.
**Acceptance:** drop the widget on a sandbox page; render verifies; save+reload preserves config.

### E.acf.field-context
**What to verify:** if ACF is active, the gamification rule editor offers ACF field options; absent ACF, the rule editor renders the same surface without field options and without errors.
**Acceptance:** with ACF active, the rule editor's "field" select lists ACF keys; without ACF, the select renders a "no fields detected" message.

### E.jetonomy.leaderboard-defer-and-mirror
**What to verify:** with Jetonomy active (`JETONOMY_VERSION` defined), wb-gam mirrors every Jetonomy reputation delta 1:1 into its points ledger (`JetonomyIntegration` on `jetonomy_reputation_changed`), AND defers its own leaderboard display to Jetonomy's reputation ranking - `DisplayDefer` blanks the `leaderboard` + `top-members` blocks/shortcodes and drops the Hub Leaderboard card. Badges are deliberately KEPT (the two badge sets are complementary). A Jetonomy Pro badge adds exactly ONE ledger row (`jetonomy_badge_earned`, its reputation bonus); there is no `jetonomy_pro_badge_earned` row.
**Why it matters:** showing two identical leaderboards confuses members; the deferral keeps a single source of truth while preserving wb-gam's broader badge system.
**Acceptance:** with Jetonomy active, a page with the `wb-gamification/leaderboard` block renders blank, the `[wb_gam_leaderboard]` shortcode renders blank, and the Hub block shows no Leaderboard card; badge blocks (`badge-showcase`) and badge surfaces still render; a Jetonomy reputation delta produces a matching wb-gam points ledger row. Returning false from `wb_gam_defer_leaderboard_to_jetonomy` re-enables the wb-gam leaderboard even when Jetonomy is active. With Jetonomy absent, the leaderboard renders normally and no fatal fires.

### E.graceful-degradation
**Customer contract:** deactivating ANY of the integrations leaves the plugin functional with no fatals on any admin or front-end page.
**Journey:** `audit/journeys/release/06-integration-graceful-degradation.md`
**Acceptance:** journey passes for each of the eight host plugins independently.

---

## F — Cross-browser, RTL, accessibility, mobile

### F.chromium
Already covered by Sections A–E. Chromium is the default Playwright engine.

### F.firefox-desktop and F.safari-ios
Playwright MCP is Chromium-only. These cannot be walked by the agent. Populate `manual_required[]` with the critical flows a human must spot-check:
- Composer time picker on community-challenges block (Firefox)
- Leaderboard block rows on Safari iOS at 390px
- Hub tabs horizontal scroll on Safari iOS
- Toast notification stacking on Safari iOS (no overflow off-screen)
- Any flow that relies on a browser-native control whose behavior diverges between engines.

### F.rtl
**What to verify:** on an RTL locale (e.g. `ar`), the 17 blocks render right-to-left without horizontal overflow, text flows correctly, icons mirror where appropriate (arrow glyphs) and stay fixed where they should not (badge images, brand logos).
**Acceptance:** switch site locale to `ar`; visit a page with the leaderboard + earning-guide + badge-showcase blocks; no horizontal scroll on body, all text right-aligned, rank numerals stay LTR (numerals are bidi-neutral).

### F.a11y
**What to verify:** the 17 blocks + 13 admin pages + the Setup screen all pass: visible keyboard focus ring (not suppressed by theme), logical tab order, icon-only buttons have `aria-label`, modals trap focus + close on ESC.
**Journey:** `audit/journeys/release/07-a11y-and-mobile.md`
**Acceptance:** journey passes; AND a manual axe-core scan on `/wb-gam-hub` reports 0 critical issues.

### F.mobile-390px
**What to verify:** every block + every admin page renders cleanly at 390px viewport — no horizontal scroll, no clipped buttons, no off-screen tabs, no overlapping toasts.
**Reference:** `audit/journeys/release/07-a11y-and-mobile.md`
**Acceptance:** spot-check 6 blocks (leaderboard, hub, member-points, kudos-feed, challenges, redemption-store) and 4 admin pages (Dashboard, Award Points, Badges, Webhooks) at 390px; record any clipping in `failures[]` with `origin: from`.

### F.theme-matrix
**What to verify:** every block renders correctly under the four supported theme contexts: Twenty-Twenty-Five (block theme), Reign (classic), Astra (classic + customizer overrides), BuddyX-Pro (block + BP-aware).
**Journey:** `audit/journeys/release/08-theme-matrix.md`
**Acceptance:** journey passes for each of the four themes.

---

## G — Post-release monitoring (first 24h after tag)

Runs on the production host, not this runbook. Watch for:

- New debug.log entries on customer sites (via the support inbox / Sentry feed if configured)
- Action Scheduler queue depth — sustained growth indicates async backlog
- Cron orphans — any `wb_gam_*` schedule that exists in `cron_options` without a matching listener
- "Broke after update" support tickets in the support queue
- Activity-signal drops — daily new-event count falls below 70% of the trailing-7-day baseline

Any red signal opens a `<version>.1` patch cycle.

---

## Failure protocol

1. On ANY failure, `browser_take_screenshot({ filename: "fail-<id>.png", fullPage: false })` and store the file under `audit/journey-runs/<run-id>/screenshots/`.
2. **Triage origin: `from` vs `for` our plugin.**
   - `from` = our code is at fault (our REST, our JS, our SQL, our CSS, our template). Always ours to fix. Blocks the release.
   - `for` = failure surfaces while our plugin runs but root cause is elsewhere (theme override, host plugin behavior change, browser limitation, legacy imported data, hosting quirk). Warrants a judgement call. Does not block by default; calling Opus session decides.
3. Record in `failures[]` with `{ id, origin, triage_note, expected, actual, url, screenshot, journey }`.
4. **Never halt.** Collect all failures in one pass.
5. Emit a Basecamp draft per failure:

```
### Bug: <id>
**Origin:** from | for our plugin
**Environment:** WB Gamification <version>, Chromium, <viewport>px, <theme>
**Expected:** <contract from the runbook>
**Actual:** <measured behavior>
**URL:** <tested URL>
**Screenshot:** <filename>
**Journey:** <slug or none>
**Steps to reproduce:** <minimal repro>
**Triage note:** <one line on the from/for call>
```

Triage is Sonnet's job; the fix/no-fix decision is the calling Opus session's job. Cards land in the **Bugs** column of project `47162271` only after Opus re-verifies.

## Step ID format

`<Section>.<persona>.<feature>` e.g. `C.member.earn-points`, `C.admin.manual-award`. D rows use `D.<descriptor>`. E rows use `E.<integration>.<scope>`.

## Maintenance rule

Every customer-visible bug fix ships with:
1. A matching **D** row in this runbook (fixture + assertion).
2. If the flow was not already journey-covered, a new file under `audit/journeys/<category>/` (the journey IS the regression test going forward).
3. If the flow needs an explicit contract (not just a regression fixture), a **C** or **E** entry.
4. All four land in the same PR as the fix.

After 2 clean releases of a D row, promote it into the main C/E flow and mark the row `graduated`.

## Section drift check

Every six months, compare this runbook's section list to Jetonomy's `wp-content/plugins/jetonomy/docs/qa/AGENT_SMOKE_RUNBOOK.md`. Each plugin's runbook shape should look the same so a QA person can move between portfolio plugins without re-learning the structure. Justify or close any drift.
