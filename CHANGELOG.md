# Changelog

All notable changes to **WB Gamification** are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.7.4] - Unreleased

### Added

- `reward_ready` (on `wb_gam_redemption_fulfilled`) and `credential_expired` (on `wb_gam_credential_expired`) emails, on by default. Not sent when an extension hands the reward over inside `wb_gam_points_redeemed`, nor during an import.
- Demo data card in Tools > Export and maintenance, on the existing `/admin/demo` routes.
- Hub `store` panel (redemption store and my rewards) while an active reward exists. It is moved into the dialog, not cloned, so its Interactivity directives keep working.

### Changed

- `kudos_received` community notifications are about the member (`object_type` `member`, one `group_key` per member); each kudos is an item (`item_type` `kudos`). `wb_gam_community_notification_visible` answers for those items.
- The starter badges seeded on a BuddyNext site count `bn_*` actions. Existing badge rules are not touched.
- A shared leaderboard link shows visitors ten members, and the level message names the new level.
- A release stops when a shipped language has a missing or unconfirmed text.

### Fixed

- The Hub's How to Earn card and the earning guide read one list, `Registry::ways_to_earn()`; the card also counted switched-off actions, penalties and duplicates.
- The celebration popup has no `src` until there is a picture.
- Comments created through the REST API earn like website comments (`wb_gam_comment_posted`, fired from `comment_post` and `rest_after_insert_comment`); `wp_leave_comment` listens to it.
- Level Progress block and weekly recap show points earned, not the balance. Analytics groups hand awards. Conversion form starts with two types. "best: 1 day".
- The hub never shows a suggestion whose panel is not on the page.
- Setup no longer writes `wb_gam_weekly_email_enabled` where BuddyNext sends the digest.
- `rank_change` and `is_new` on the weekly and monthly boards compare with the end of the previous site day, not with the rebuild five minutes earlier. A new week or month starts without a comparison.
- German, Spanish, French, Italian and Brazilian Portuguese are complete. Ability labels and the credits note of a reward can be translated.
- Points history says what happened when points are taken back.
- `badge-showcase` takes its total from the whole collection when `show_locked` is off.
- `redemption_refund` queues no points toast.
- `daily-bonus` uses the plural form for the best streak.
- `Registry::comment_object_hooks()` reverses on `comment_approved_to_unapproved` and restores on `comment_unapproved_to_approved`. A comment already paid by `wp_leave_comment` is not paid again by `wp_comment_approved` (`PointsEngine::was_paid_for_object()`).
- `bn_comment_created` skips BuddyNext's copy of a blog comment on `transition_comment_status` too.
- `NudgeEngine` and the analytics completion rate no longer count finished or earlier-started challenges wrongly.
- `scale seed` and `qa seed_pages` ask for confirmation unless `--yes` is given.

## [1.7.3] - 2026-12-23

### Added

- Abilities for what the Gamification admin screens do, plus setup, settings and demo content, for administrators.
- `s=` in the address of the Members screen opens it with a search.

### Changed

- Abilities need `manage_options`. Ability lists answer 10 rows with the total and a link to the admin screen.
- REST updates keep the fields that are left out (rules, currencies, conversions, staff permissions).

### Fixed

- A refunded reward pays back what was paid, to the balance it came from, and only once. Points given by hand and imported points are not multiplied, and a repeated import adds nothing.
- `points award` always stores a manual award of the number typed; the `--action` name and the message become its note.
- Community challenges with an emptied date get the default dates. A badge that would already have expired is refused. A webhook's signing secret can be replaced.
- A kudos sent in another member's name records who sent it (`KudosEngine::send()` takes an optional fourth argument), shown in Kudos moderation.
- A challenge without dates shows no dates on the Challenges screen, and editing it no longer fills in today and a week from now.
- Unknown actions, an end before the start, and unknown roles or permissions are refused with a 400 and change nothing.
- Editing a multiplier keeps its start, end and condition. A badge given for a past day expires counting from that day.
- Text in blocks and shortcodes is printed exactly as typed.
- A name, title or note with a "<" in it is shown as typed in apps, toasts and email subjects.
- Every ability input says what it is.

- Course, cohort and group enrolments reported by Jetonomy no longer earn `jetonomy_membership_activated`. The answer comes from Jetonomy's `Adapter_Registry::membership_level_is_purchase()` (2.0.7+).

### Security

- On a multisite network, a site admin can leave only members of that site out of leaderboards.

## [1.7.2] - 2026-12-16

### Added

- A Live / Not live switch (`wb_gam_live`, `wb_gam_is_live()`): new installs are closed to members until launch; sites updating stay Live. Not live holds back earning, blocks, shortcodes, profile and badge pages, REST, emails, webhooks and feed posts for members.
- One ability per action (`create-badge`, `update-badge`, `delete-badge`, API key list, create, revoke and delete, `read-my-visibility`, `set-my-visibility`, `change-action`, `reset-action`). The old IDs stay as deprecated aliases.
- Each member can choose the time zone their times are shown in (Profile, Show times in); the default stays the site's time zone.
- Weekly jobs (recap email, nudge, leagues, expiry and retention checks) run at the site's local time, movable with `wb_gam_weekly_job_slot`.
- REST and webhook dates also come as an ISO 8601 field ending in Z (for example `created_at_iso`).
- Filters `wb_gam_display_timezone`, `wb_gam_weekly_job_slot` and `wb_gam_allow_query_api_key`.

### Changed

- A member's balance is kept apart from the points history, so pruning old history never lowers it or refuses a redemption.
- History pruning is off by default; when on, it keeps records that still count toward a badge or a once-only reward. A retention saved as exactly 6 months by an older form is reset once to keep everything.
- Admin lists turn into labelled cards on phones and tablets, buttons, fields and the member picker share one size, and on phones the side menu closes behind a Menu button.
- Admin screens share one header, one button style, one accent colour, one table style, one place for Save and the same names as the menu.
- Every background job runs in one Action Scheduler group.
- Challenge windows, the privacy export and badge images use the site's calendar; everything else follows the viewer's time zone.

### Fixed

- Levels and the all-time board count members whose older history had already been pruned.
- Two spends by the same member at the same moment can no longer deadlock or be refused wrongly.
- Abilities are run with the HTTP method WordPress expects; `end-challenge` uses DELETE and no longer deletes on POST.
- Member profile and badge share pages identify as the Hub page (a real post) to page builders, themes and SEO plugins, and keep their own title and canonical address.
- Deleting the plugin removes its queued background jobs.
- Importing settings keeps the site's own Hub page; a recap request without a year returns last year.
- A browser app on another origin can send the API key header.
- Deactivating the plugin no longer cancels queued points, webhooks or emails.
- Upgrading no longer starts weekly emails or leagues on sites that never had them, and never doubles or skips the week it lands in.

### Security

- API keys can only call this plugin's routes, and are read from the `X-WB-Gam-Key` header only.
- The settings export no longer includes the licence key, and an import never overwrites it or other site-only records.
- Importing events needs the "award points manually" capability, and event metadata sent over REST can no longer set its own point value.

## [1.7.1] - 2026-12-03

### Added

- Abilities for every member and owner action (read standing, award, deduct, badges, challenges, actions), so AI tools on WordPress can use the plugin through its own permission checks.
- Streaks show a rank column, a per-member history of admin changes and use your site's time zone.
- The Hub tells an excluded member their points are not recorded, instead of showing an earn nudge.
- Leagues form this week's groups as soon as the module is switched on.

### Changed

- "Show my level and points" off now hides them everywhere: profiles, the Hub, blocks, the BuddyPress directory, REST, GraphQL and profile share previews.
- Excluding a member means the same thing on every screen: off every leaderboard and count, and no awards from bulk awards, badges, login bonuses or approved submissions.
- Member-facing text uses your site's own name for points.
- Hand awards and deductions keep their note in the member's points history, and both are limited to 10,000 per member.
- The setup review lists the daily login bonus and the real badge count.
- The Hub guest card offers Sign up when registration is open.
- Submissions refuse exact duplicates, explain refused approvals and can delete unpaid ones.
- Multipliers explain how they stack and show Condition only when a rule has one.
- Admin forms show a refused field's reason next to it, and destructive actions such as Revoke ask first.
- Muted admin text passes WCAG AA contrast, and an invalid amount is announced as invalid to screen readers.
- Toast counts for badges and challenges use a proper plural in every language.
- New actions: wb_gam_module_toggled. New filters: wb_gam_nudge_close_gap, wb_gam_hub_excluded_notice.
- One shared REST URL helper and field-error helper for admin scripts, and one counts_as helper in the action registry.

### Fixed

- The admin, member search and profile pages work on Plain permalinks.
- Profile and badge-share pages use the theme's own header and footer on block themes.
- A comment approved from moderation now counts toward comment badges and challenges, once.
- The leaderboard member count follows opt-outs and suspensions at once, and Access exclusions refresh the boards.
- Switching a module on from the Modules screen runs everything switching it on should.
- Rank automation never grants a role that can manage the site, its people or the plugin's staff tools.
- Resetting points covers every point type and records the reset even at a zero balance.
- Revoking a spend no longer adds its amount to earned, and the convert preview shows what a conversion really gives.
- A badge's closing date is kept on save and shown in the site time zone.
- Deleting a Jetonomy poll or its topic takes its voters' points back.
- The first API key shows at once, deleting the last row shows the empty state, and row actions remove their row in place.
- The Setup test toast is a preview and awards nothing.

### Security

- REST argument limits are enforced on every route, and a hidden member's standing is never returned to another viewer.

## [1.7.0] - 2026-11-26

### Changed

- New POST /members/me/toasts/ack route; queued toast payloads carry _ack beside _id.
- bin/build-i18n-json.sh builds the script translation files keyed to the shipped script paths (run it after any .po or JS change), and bin/check-no-emdash.sh stops the build on an em-dash in shipped source.
- German, Spanish, French, Italian and Brazilian Portuguese cover every string in the plugin and the script translation files are rebuilt so every translated script loads them; the Integrations tab (a bundled library) stays English, and a toast reads in the member's language when the site has that language pack.
- Date formats in the streak heatmap and the redemption log follow the site's language and date settings.
- bin/check-i18n.sh stops the build on a string missing from the .pot, a broken placeholder or a stale translation file, and warns when a language is under 95% translated.
- One admin menu in six groups (Overview, Earning, Rewards, Members, Experience, Tools), the same in the WordPress menu and on every plugin screen. Old page addresses still open.
- Earning: every action grouped by plugin, with search and filters. Every change saves on its own, shows "Saved" and can be undone for 10 seconds; limits read in words and an empty limit means no limit.
- Setup starts from the plugins on the site: choose which to reward, how generous (Relaxed, Balanced, Competitive), see the levels, badges and leaderboard, then launch. Nothing is saved before Launch, Skip changes nothing, and running it again starts from your current values. The six starter templates are gone.
- The Overview dashboard shows four numbers for 30 days, a "Finish setting up" checklist that follows your site, points awarded by hand apart from what members earned, and a note when hand awards are an unusual share.
- Awards that land together show as one summary toast; a level-up shows alone first. With BuddyNext 1.3.0 (the build that supports toast counts and icons) the summary counts up and carries the badge's picture; on an older build or without BuddyNext it shows the final number as text. Toasts use the site's font and accent and are one width everywhere.
- A big badge collection shows 12 badges per tab and "Show all N badges"; the `wb_gam_badge_showcase_page_size` filter changes the 12.

- Inside a BuddyNext community the realtime client polls every 60 seconds instead of 15, and still bursts to 5 seconds right after the member's own action; standalone sites keep 15 seconds. The `wb_gam_realtime_interval` filter sets any rate from 5 to 120 seconds.
- Jetonomy forum events are now real actions on Settings > Points: topic, reply, upvotes, accepted answer, planned idea, upheld report, and the penalties (downvote, report, removed by a moderator). Set the amount, switch each off, and add a cooldown or a daily or weekly cap. Until you save a number they pay what Jetonomy already pays, so no amount changes on update.
- Penalties are a new kind of action: they take points, never below zero, and give back exactly what was taken when the penalty is lifted. They are not listed in the public earning guide.
- A deleted or moderator-removed topic or reply takes its participation points back, and restoring it gives them back. A withdrawn vote takes back that vote's points only.
- Deleting or removing a topic also takes back the points of its replies (published and accepted), in background batches of 200, and approving the topic gives them back. A moderator removal takes the topic's participation points back first, then the penalty from what is left, so a small balance ends at zero, never below.

- Forum topics start with a daily cap of 5 and replies with a daily cap of 20 and a 30 second cooldown, so a run of throwaway posts cannot farm points. Change or clear them on Settings > Points.

### Added

- A `penalty` key for manifest actions, and a `penalty` field on `GET /actions`.
- The `wb_gam_leaderboard_exclusion_sql` filter: a host plugin adds its own rule for who appears on every leaderboard and rank. BuddyNext uses it to keep suspended members off the boards.

### Fixed

- A suspended or excluded member no longer earns points from kudos, streak bonuses or challenge bonuses (the earning exclusion now covers every automatic award).
- Sharing a post or voting in a poll repeatedly no longer pays each time: each pays once per post, and unsharing or removing the vote takes it back.
- Deleting a BuddyNext post takes back the points its comments and reactions earned.
- A private space's leaderboard total, rows and rank are cached per viewer audience, so one viewer's answer is no longer served to another. A private space's scope lookup now also runs on a cache hit.
- A toast with a button shows its whole title; the button sits under the text and a title may wrap to two lines.
- A credential badge that expired can be earned again: the lapsed row is cleared so the award inserts and fires the awarded event.
- Your own leaderboard rank and the doctor check now follow the same exclusions as the board (opt-outs, excluded roles, suspended members).
- The Overview points total and Awarded by hand update straight away after you award, deduct or revoke points, and small hand awards are counted.
- Filtered Earning rows and the Undo button after a failed save now hide as they should, and every Earning change keeps its own 10 second Undo.
- Finishing Setup no longer sends you back to the first step, and a blank or out of range amount is reported next to the field instead of Launch doing nothing.
- The Wbcom Family heading and its subtitle have the standard gap.
- Badge Showcase no longer emits notices for a badge without an id, counts a badge returned twice once, and keeps the All, Earned and Locked tabs when nothing is earned yet.
- Hover and press text on Send Kudos, Share Your Year and the other accent buttons stays at least 4.5:1 on Reign, Twenty Twenty-Five, BuddyX and BuddyX Pro, and the accent buttons keep their own fill and label colour where a theme restyles buttons.
- Owner Card background and Accent colours stay readable on every block in the light and the dark theme, including a dark card on a light theme, Year Recap, the Leaderboard medals, the User Status Bar and keyboard focus rings.
- Toasts, notifications, emails and activity posts read in the recipient's language, not the language of the admin or cron that triggered them.
- Hub nudges, cohort tier names, the starter badge and level library and the API key placeholders are now translatable.
- Block editor panels, controls and labels now appear in the site's language: the script translation files are keyed to the shipped block scripts.
- Toast counts and point names read in the recipient's language, and a renamed point type keeps the owner's wording.
- Badge icons on a dark owner Card background now sit on a pale disc, and the hub icon discs draw their glyph in the card-derived accent text, so icon art keeps 3:1 contrast.
- The em-dash character is gone from the plugin description, block descriptions, emails, admin text and every translation.
- Keyboard focus rings are visible on every block and the hub on any card colour, checked on Reign, Twenty Twenty-Five, BuddyX and BuddyX Pro, including Year Recap, the Hub sign-in button and Give Kudos.
- Member names and links inside a block with an owner card colour use the card's text colour, so they stay readable on BuddyX dark.
- The folded award toast joins its phrases ("and a new badge") in the member's own language, and the count-up no longer flashes a negative number.
- The streak flame, Overview rank numbers and the Earning Undo button meet contrast minimums.
- A reload or navigation after an award, including one with a level-up, no longer loses the reward toast: a toast counts as delivered only once it has appeared, so a page that closes first leaves it for the next page.
- A negative or single point amount in the toasts REST fallback reads "-2 Points" or "+1 Point" instead of "+-2 Points" or "+1 Points".
- A reward toast held behind a level-up card is no longer lost if the page reloads before it shows, the acknowledgement refuses another member's row, and the count-up reads "+1 Point".
- Keyboard focus rings and the accent buttons (Send Kudos and the others) keep their own colours on BuddyX and BuddyX Pro, where the theme forces its own outline and button styles.
- Text fields, message boxes and dropdowns in the blocks keep the card's own text, fill and border colours on BuddyX and BuddyX Pro, so typed text stays readable on dark cards.
- Saving the Points settings could switch every earning action off: any save that did not carry each action's checkbox (a script, another plugin, or a host that cuts long forms) wrote "off" for all of them. Each action now saves on its own, and the settings form no longer touches them.
- A fresh install with several plugins activated at once could log "Duplicate column" or "Duplicate key name" database errors; the install now runs once, and upgrades wait for it.
- Accent buttons inside BuddyNext (Send Kudos, the daily bonus, "Let's go") met text contrast only on the default theme; they now use the accent their text colour was made for. The gold #1 badge is readable in dark mode.
- Spacing that used the admin's main gap size was missing on several screens.
- The badge count in the Badge Showcase header counts the whole collection when the block shows only some badges.
- Every toast closes by itself: 4 seconds, or 8 seconds when it carries a link. A toast with a link used to stay until it was closed by hand, and inside BuddyNext for good.
- Escape closes the newest toast.
- Toasts wait while a popup is open or while the member is writing in a field, so they never sit over a Post or Submit button. Inside BuddyNext the popup rule was skipped before.
- A toast earned by the member's own action arrives within a few seconds, whichever plugin handled it (a BuddyNext post or comment used to wait for the next 60 second check).
- The release zip compresses every file, so the store's upload firewall no longer rejects it for readable PHP.

## [1.6.8] - 2026-11-18

Fair earning across every integration: removed content takes its points back, nobody earns from their own content, and the plugin now speaks five languages.

### Added

- German, French, Spanish, Italian and Brazilian Portuguese translations, including every block's settings in the editor.
- Tutor LMS integration: complete a course or lesson, pass a quiz, enrol, review a course and ask a question.
- LearnDash adds enrol, assignment upload and group completion; LifterLMS adds enrol and membership, and its course, lesson and quiz awards now fire.
- Setup wizard: a BuddyPress Community starter template.
- Members choose on their profile whether their rank shows, whether they appear on leaderboards and how they hear about awards.
- Settings > Points: a Members can submit tick per action; Submit Achievement lists only the actions you opened.
- Shortcode `[wb_gam_daily_bonus]`, and a Copy button on shared badge links.
- New REST routes `GET|POST /members/{id}/preferences` and `GET /issuer` (OpenBadges 3.0 issuer profile).
- New action `wb_gam_render_member_prefs` prints a member's choices form; new filter `wb_gam_profile_publicly_visible`.

### Changed

- Course, lesson, quiz and similar awards pay once per member per item, however often it is retaken.
- Block design settings now apply on the page: spacing, border, shadow, colours, Hide on device and Show progress bar.
- Every block meets WCAG AA contrast in light and dark mode, including accent-coloured text and buttons.
- Email buttons open the Gamification Hub on the matching panel.
- Activity cards show as one compact card on BuddyPress, BuddyBoss and BuddyNext.
- Members with equal points share a rank on the Leaderboard, Top Members and Cohort Rank blocks.
- Eleven built-in actions that rewarded behaviour owners did not want to pay for were removed; past awards keep their names in history and reports.
- Badges that need a plugin the site does not run, such as BuddyPress badges on a site without BuddyPress, are hidden from members, and the Badge Library marks them Not earnable here.


### Fixed

- Deleting, trashing, rejecting or refunding content takes back the points it earned, and restoring it pays them back once.
- Acting on your own content (comments, votes, bookmarks, reactions, reviews) no longer earns points.
- Content created before this update, or copied by BuddyNext or WPMediaVerse, is never paid a second time.
- Reviews and comments held for moderation pay when they are approved, not when they are submitted.
- WooCommerce: free and unpaid orders no longer pay or use up the first-purchase award, and a refund takes back what that order paid.
- A Learnomy quiz pays once per member, and deleting a group takes back its cover-photo award.
- Reactions pay the amount you set instead of a forced minimum of 5.
- Year Recap names a year with no points and leaves removed content out of its totals.
- Redemption Store rewards save the status, quantity and limit you set.
- Import waits for a run already going in another tab instead of starting a second one.
- Private profiles hide their rank in the members directory, and an unknown and a private profile answer the same way.
- Reward toasts wait while a dialog is open, and the moment card no longer blocks the page.
- A block's own Card background and Accent stay readable in dark mode on Reign, BuddyX and BuddyX Pro, and list rows stay visible on their card.
- Every Gamification admin screen works in a translated admin, and messages from the server show in the admin's own language.
- Community challenges updated through the REST API keep their reward and action, and one created without dates runs for 14 days instead of never counting.
- Webhooks keep the active setting you choose, editing one no longer turns it back on, and a refused address says why.
- Rank, points and badges show in the BuddyBoss members directory, once per member, without extra queries.
- The currency you pick for an action in Settings > Points is the one its awards land in, including actions whose id has capitals, slashes or dots; saving the tab no longer switches those actions off.
- Deleting a point type clears the currency choice of every action that used it.
- Each balance shows its own point type's icon in the members directory, the profile, the leaderboard, the status bar and the Member Points block.
- The leaderboard block's Your rank line uses the block's point type instead of the primary one.
- The rank line sits centred under the name in the BuddyBoss member grid on phones.
- If you saved Settings > Points on 1.6.8 and have actions from other plugins whose id has capitals, slashes or dots, re-check those actions there: the old save could switch them off.

### Security

- Webhook URLs that point at the server itself or a private network address are refused, and deliveries use WordPress's safe request so they cannot reach internal services.
- Update packages are checked against their release signature before WordPress installs them, and licence and update checks use the Wbcom update server with automatic fallback.

## [1.6.6] - 2026-10-09

### Added

- Filter `wb_gam_hold_toasts( $hold, $user_id )`: a host holds a member's toasts on a page (sign-up, onboarding, checkout). Decided on the page request; a held page loads no toast reader (page seed, Heartbeat broker, SSE), so the toasts show once on the next page that does not hold them.
- Filter `wb_gam_membership_level_earns( $earns, $level_id, $source, $user_id )`: a membership source answers `false` for a free level, so being placed on a default free plan earns no "Activate a membership" points.
- WP Sell Services trigger `wpss_review_approved` ("Review approved by a moderator") on `wpss_review_moderated`: a review held for moderation pays its buyer on approval. It shares the reviewer rule and a once-per-review ledger guard with `wpss_review_created`, so approve, reject, approve pays once.
- Built-in translatable labels for every action id the engine awards itself (login bonus, streak milestone, challenge and community challenge, level, badge, points redeemed, reward refunded, kudos withdrawn, bulk award, admin reset, points expired). `.pot` regenerated.

### Changed

- Toasts: from four waiting toasts on, `read_pending()` returns one summary (points totalled per currency, the badge or "N badges earned", See my progress link); celebration cards pass through. Up to three still arrive one by one.
- Toasts: one shared delivery position per member (`wb_gam_notif_cursor_member`), so a toast shows once whichever reader delivers it first. It starts from the furthest legacy per-reader position, so updating replays nothing. Heartbeat delivers toasts only to pages that request them (`toasts=1`).
- Toasts: at 640px and below a toast waits its turn instead of stacking; the BuddyNext stack adapter treats a toast BuddyNext holds in line as alive.
- `wb_gam_action_label` runs for every action id with the label resolved so far, so a site can rename registered and built-in reasons.
- The realtime broker loads for logged-in members on every page and for guests only where a leaderboard block renders.
- `LeaderboardEngine::maybe_schedule()` and `BadgeEngine::maybe_schedule_cron_pass()` run only on scheduling requests (cron runner, wp-admin, WP-CLI) via `SchedulingContext::is_scheduling_request()`.

### Fixed

- "Activate a membership" paid again on every renewal, date change and plan switch. It now pays once per member per plan (ledger check on `level_id`) and awards in the request so a second event seconds later sees the first.
- A WP Sell Services review held for moderation never paid its buyer.
- The Settings > Realtime toast corner was ignored: `wbGamToast` is now localized on `wb-gam-toast-core`, which reads it on load.
- The Year Recap block always rendered its empty state (its guard read `total_points`; `RecapEngine` returns `points_this_year`). It now also declares its stylesheet in block.json, shows action labels in Most Active, and is exempt from the shared white card surface like the hub.
- Award Points: the success toast is carried across the reload (`sessionStorage`, every `data-wb-gam-rest-after="reload"` admin form), and each Recent Manual Awards row reads its note from its own event's metadata; debits now carry their note in their event too. The `_wb_gam_last_award_note` user meta is no longer written (existing values are still exported, erased and removed on uninstall).
- Creating the first challenge on a fresh site fataled after saving (TypeError in `prepare_challenge_row()`): `bust_action_cache()` INSERTs the missing cache-salt option, which replaced `$wpdb->insert_id` before the read-back. Challenges, rules and webhooks now capture the id straight after their insert.

## [1.6.5] - 2026-09-29

### Added

- The leaderboard can be browsed past the top 100: `GET /leaderboard` takes a `cursor` and returns `total` / `has_more` / `next_cursor`, and `wb_gam_get_leaderboard_page()` / `wb_gam_get_leaderboard_total()` do the same for templates and partners. Paging never uses `OFFSET` (a cursor on the last member's points and id), so a deep page on a 100k-member board is as fast as the first one.
- Migrate points, badges and ranks from myCred, GamiPress or BadgeOS at any size: an import now runs as a paged background job (Action Scheduler, WP-Cron fallback) with a progress bar, resumes from its last checkpoint after an interruption, reconciles every member's balance against the source when it finishes, and can be undone - removing exactly what it added, never a member's other points. `Settings > Import`, `wp wb-gamification import` / `import-status` / `import-undo`, and `POST /import/{source}`, `.../progress`, `.../resume`, `.../undo`.
- WP Sell Services integration: completing a service order pays the seller, a published review pays the buyer. A seller dealing with their own order or review earns nothing.
- Levels has its own admin page, `Gamification > Levels`, gated on the `wb_gam_manage_levels` capability, so a staff member holding just that capability can edit the level ladder without full administrator access. Submissions opens the same way on `wb_gam_manage_submissions`.
- One popup family for every overlay: Moment card, Toast, Banner, Dialog, Drawer and Menu share one set of shells and read a community theme's own colours and motion settings when it provides them, falling back to the plugin's own tokens otherwise. Three new notification types (league promotion/demotion, community-goal reached) render through the same Moment card as a badge or level-up.
- A community notification contract: every gamification event that fires a notification carries the same payload shape on the plugin's existing hook, so a partner plugin reads one row per event instead of assembling its own guess from several hooks.
- Action `wb_gam_badge_deleted( $badge_id, $user_ids, $def )` fires after a badge definition is deleted, with the members who had earned it, so a community plugin can withdraw that badge's shared feed cards.
- Point types have an optional singular name ("Point", "Coin"), and every member-facing amount uses it for exactly one: "+1 Point", "250 Points". Toasts, How to earn, points history, leaderboards (including live updates), member cards, the rewards store, daily bonus, challenges, recaps, nudges and emails all read the site's names; the last fixed "pts" strings are gone. Point types can now be renamed from **Gamification > Point Types** (Rename), not only through the API. `wb_gam_format_points()` formats an amount for partners.
- Public helpers for partner plugins and themes: earned points and level-climb check, action on/points, point-type and category labels, module on/off, points history, rank, next level, contribution heatmap data, all badges for a member, shared badges and share URL, kudos (send, can send, recent, received, count), and whether the leaderboard is handed to Jetonomy. See Developer Guide > Helper Functions.

- `GET /redemptions` lists every member's redemptions for staff and integrations (the fulfilment queue): newest first, filter by `status`, paged with `page` / `per_page` and the `X-WP-Total` headers; requires `wb_gam_manage_rewards`. The admin Recent Redemptions log uses the same query.

- Give Kudos suggests recipients as the member types: a keyboard-accessible list with avatar, name and @handle. `GET /members` takes `context=view` for a public-fields member lookup (id, name, slug, avatar) available to any logged-in member.

### Changed

- The Gamification submenu now runs in the order an owner works through it - set up, configure, monitor, moderate, develop - instead of the order its pages happened to register in. The first entry reads "Dashboard", and the Settings sidebar item that used to read "Engagement" reads "Habits & Profiles".
- Manifest action labels read as what a member did ("Create a post", "Get a listing approved") instead of a mix of event-style names ("Post created"); action ids are unchanged, so no rule or report referencing them breaks. bbPress actions get their own "Forums" group instead of sharing "Social".
- The weekly leaderboard nudge no longer runs its background fan-out when nothing can deliver it: no BuddyPress notification, the email option off, and no `wb_gam_weekly_nudge_sent` listener. The settings description no longer claims an in-app notification that needs BuddyPress to exist.
- Levels and leaderboards follow the points a member earned: every points row except spends (rewards, currency exchanges, anything paid through `wb_gam_spend_points()`), so spending never costs a member their level or their place. Weekly leagues, the weekly email, the yearly recap, the activity heatmap and analytics count earned points the same way. The ledger marks spend rows (`is_spend`) and `wb_gam_user_totals.earned` holds the indexed total; both are backfilled once on upgrade. Deductions, decay and reversed awards still lower it, and now take effect straight away instead of on the member's next award; a points reset returns the member to the first level. Point-milestone and level-reached badges use the same earned total. `GET /members/{id}` and `GET /members/{id}/level` add `earned_points`; `PointsEngine::get_earned()` reads it.
- Only a level climb is announced. A drop used to toast "You reached Member!" and send the level-up email and ActivityPub post; it is now applied quietly. `LevelEngine::is_climb()` lets integrations do the same (`wb_gam_level_changed` still fires both ways for rank automation and webhooks).
- An admin award with no reason shows "Manual award" on the member's toast instead of `manual_award`.

- A Jetonomy Pro custom badge pays points once: its reputation bonus, recorded as `jetonomy_badge_earned`. The separate `jetonomy_pro_badge_earned` action (15 points) is removed; it paid every badge twice. Points already paid stay.
- `POST /members/me/profile-visibility` answers 409 `wb_gam_privacy_managed_by_host` when a community plugin decides profile privacy, instead of saving a choice nothing reads; `GET` adds `managed_by_host`. The profile page no longer shows that switch on such sites.

- All stored times are now UTC, the WordPress standard, and every window (today, this week, last 7 days, leaderboard periods, kudos limits, streaks, recaps, the weekly email) is worked out in the site's time zone (Settings > General). Points, kudos, badge, challenge and submission times written by earlier versions are converted once in the background, newest first; sites already on UTC skip it, and `wp wb-gamification doctor --fix` finishes it on the spot. REST `*_at` values are UTC `Y-m-d H:i:s`. Code that reads the plugin's tables directly must treat these columns as UTC.
- Also fixed by the same change: analytics day charts, the "challenges started" count, member recency, "submissions today" and yearly recap edges were off by the site or database time-zone offset; points imported from myCred were stamped with the wrong zone.

- Kudos are never refused for being over a limit. The daily limit (default 5) and the one-hour repeat window now decide only whether a kudos earns points; past them the kudos is still delivered, with its notification, and no member is told they hit a limit. The setting is now labelled "Kudos per day that earn points". A spam ceiling (default 50 a day, filter `wb_gam_kudos_daily_ceiling`) is the only hard stop, and the give-kudos form is not shown once it is reached. `GET /kudos/me` and `POST /kudos` return `can_send`. The `wb_gam_kudos_cooldown` error code is replaced by `wb_gam_kudos_daily_ceiling` and `wb_gam_kudos_busy`.
- The kudos toast names the member who gave it ("Priya Nair gave you kudos!") instead of "Someone gave you kudos!".

- Privacy: a member's points, badges and rank follow one rule on every surface - the kudos feed (block and REST), leaderboard badge counts (including live updates) and the recipient lookup now respect a hidden profile. A community plugin that owns profiles decides through `wb_gam_can_view_public_profile`; otherwise Settings > Engagement > Public Profiles has the site-wide switch that was only in the setup wizard.
- One switch per feature: cohort leagues and community challenges are switched only in Settings > Modules (which also stops their engine), and the weekly recap email only beside its subject line. A switched-off module hides its admin links and its REST routes answer 404 `wb_gam_module_disabled`. Kudos off is enforced in the engine too, so a community plugin that calls it directly (BuddyNext profiles) shows no give-kudos form and cannot send one.
- Cohort leagues use the promotion and demotion percentages set in their settings (the engine used a fixed 33%). The League Duration choice is removed: leagues always run weekly.
- Setup wizard: Coaching and Nonprofit descriptions no longer promise leaderboard modes the wizard never applied, and the Skip text states the real defaults.

### Fixed

- A week, month or day leaderboard's member total could disagree with its own page walk by one or two members right after the board's snapshot rebuilt: the total counted the live ledger on its own cache, the walk read the snapshot on a different one, and the two could be different ages. Both now read the same generation of data.
- Six admin tables (Award Points, Redemption Store, Point Multipliers, API Keys) pushed past the screen on a phone instead of scrolling inside their card; the Streaks and Kudos Moderation rosters stacked into unlabeled cells at the same width and now stay real, scrolling tables.
- Analytics, Kudos Moderation and Members show why a list is empty and what to do next, instead of just "No data yet."
- How to earn shows each amount in the site's own name for points ("+10 Karma") instead of a fixed "pts", and lists an action once when it is registered twice so one thing is rewarded once (an Eventonomy ticket order paid at once or through a card gateway). The `wb_gam_block_earning_guide_data` rows add `points_label`.
- `wb_gam_user_totals.updated_at` is removed: nothing read it, and the database stamped it with its own clock instead of UTC.
- Points from Jetonomy forum activity toasted as "Points awarded" and read as a raw id in the history. They now say what happened ("Replied in the forum", "Your forum post was upvoted", "(reversed)" on undo), and every surface - toasts, points history, REST, analytics - uses one label. New `wb_gam_action_label` filter and `wb_gam_get_action_label()` helper for integrations.

- The "Welcome, pick a starter template" notice no longer shows on a site where members are already earning points.
- Admin card descriptions sit on their own line under the card title at every width; on phones they were squeezed beside it.
- Kudos Moderation showed no message on phones, so a moderator could not read what they were revoking; the message now shows in every row.
- The redemption REST schema named `redeemed_at` and `item_title`, which responses never carried; it now documents the real `created_at`, `title` and `reward_type`.

- Members could give themselves points for actions they never took by calling `POST /events`, and could mark any challenge complete with `POST /challenges/{id}/complete`. Points now come only from activity the plugin observes: `POST /events` requires the `wb_gam_manage_members` capability (administrators and API keys), and the unused challenge-complete endpoint is removed.
- Challenges opened and closed at the wrong time on sites not set to UTC: the admin saves times in UTC but the engine compared them with site time, so on a site 5.5 hours ahead a live challenge closed 5.5 hours early. Challenge windows, countdowns and the admin list now use UTC and show dates in the site time zone.
- Point multipliers ignored their `starts_at` / `ends_at` dates, so an ended campaign kept multiplying. The window is honoured (site time zone; a bare end date covers that day), and an unreadable date is rejected with a 400.
- Settings no longer show controls a site cannot use: without BuddyPress, the BuddyPress activity-stream toggles and automation actions are hidden (saved values are kept), and the profile slug field is replaced with a note when a community plugin hosts member profiles.
- The webhook delivery log records times in UTC ISO 8601, like the webhook payload.

- Settings: saving any section now shows its confirmation (it was lost in the redirect and hidden by the plugin's own notice suppression).
- Settings: the Modules, Access and Automation sections also confirm a save, and an automation rule missing its target says why it was not added.
- Gamification hub: card titles without a count sat at the right edge of the card; every title now sits beside its icon.

- A lapsed streak showed as current until the member next earned points. Every reader (streak and hub blocks, status bar, REST, the admin Streaks roster and the Analytics active-streaks count) now reports it as 0.
- The Badge Showcase block sorted badges by name, so 10-Year Member appeared before 2-Year Member. It now uses the same ladder order as the admin badge list.
- `wb_gam_get_user_badges()` and `GET /members/{id}/badges` return earned badges in ladder order (category, then threshold) instead of most-recent first, so member profiles and apps show the same order. The REST endpoint now also leaves out expired badges.
- A merged toast ("+4 Points x2") never auto-dismissed and stayed on screen until closed.
- How to Earn cards showed blank icons for WPMediaVerse actions and for several other integrations. A third-party manifest that sends a Dashicons class now renders too.
- The Community Challenges and Redemption Store admin lists loaded every row. Both are paged 20 at a time, and the Kudos Moderation pager is styled again.
- Toasts: at most three are on screen at once.
- The Dashboard's Manage kudos link opened the Dashboard again instead of the Kudos settings.
- Accessibility: the Give Kudos fields and button and the badge share buttons showed no focus indicator in Windows High Contrast / forced-colors mode; they now show the system focus outline.
- Plugin Check reports no errors: three admin screens printed record ids without escaping.
- Developer docs: links that pointed into the source tree now point to GitHub, and manifest examples use Lucide icon names.

## [1.6.4] - 2026-07-12

Stability and scale release. Contains a fix for a bug that could delete other plugins' queued background jobs, including WooCommerce orders and subscription renewals. Upgrading is strongly recommended for every site.

### Added

- Weekly cap is now settable per action in Settings > Points. The limit was already enforced, but there was no field to set it.
- `wp wb-gamification scale benchmark` covers the badge, notification, and streak read paths. A green run against a seeded 100k dataset is now required before a release can be packaged.

### Changed

- Points, badges, levels, and the Hub follow the active theme's colours in both light and dark mode on BuddyX, BuddyX Pro, and Reign.
- Rate-limit feedback ("on cooldown", "daily limit reached") is API-only. It is no longer shown to members, who did not ask for the award and should not be told it was declined.

### Fixed

- A reward with limited stock became unlimited the moment it sold out, and could then be redeemed without limit. Stock now has three distinct states: empty means unlimited, `0` means sold out, and any positive number is the quantity remaining. Rewards currently running with a stock of `0` stay unlimited and are migrated on upgrade.
- The per-member kudos cooldown was never applied on sites in a timezone behind UTC, so members could send kudos to the same person repeatedly.
- Two kudos sent to the same member at the same instant could both bypass the cooldown and record twice.
- The weekly digest's "this week" window was offset by the site's timezone, so the email could omit recent activity or include activity from the previous week.
- The weekly digest was also sent to the wrong people for the same reason: the recipient query used the database clock instead of the site's, so members active near the edge of the window were dropped from the send.
- Challenges opened and closed on the database's clock rather than the site's. On a site ahead of UTC a challenge scheduled to start at 09:00 stayed shut for hours - members could not join one that was already running - and one due to close at midnight kept accepting entries.
- The community-challenge countdown showed the wrong time remaining and could read "ended" hours before the challenge actually closed.
- Leaderboards serve from their snapshot table instead of aggregating the full points ledger on every view. The snapshot was disabled by every points award, and a timezone mismatch emptied it at the end of each rebuild on sites ahead of UTC.
- The all-time leaderboard reads the materialised member totals rather than summing the whole ledger.
- Members no longer receive duplicate weekly emails; an overdue cron re-fire could start a second send while the first was still queued.
- The notification queue is bounded per member and no longer replays a backlog of stale toasts on every page load.
- Weekly digest, cohort assignment, and status-retention jobs process members in batches instead of attempting the whole site in one run.
- Personal-data export is paginated, so an export for a member with a long history no longer exhausts memory.
- Award Points uses a searchable member picker instead of rendering every member on the site into a dropdown.
- Toasts set to a top position rendered behind the theme's header; they now sit below it, and below any other bar pinned to the top of the page.
- Added database indexes for badge, kudos, submission, redemption, and member-intelligence queries that previously scanned the full table.
- Badge rarity is cached, so public badge pages no longer aggregate the badge table on every request.
- The setup wizard's Coaching Platform and Nonprofit templates no longer seed actions that cannot fire; the wizard refuses to save an action it does not recognise.
- Licence assets no longer 404 on hosts where the plugin directory is a symlink.

### Security

- Action Scheduler cleanup no longer deletes other plugins' queued work. It previously removed every pending job older than the retention window with no ownership check, which could destroy WooCommerce orders and subscription renewals on any site. Cleanup is now fenced to this plugin's own jobs, and queued work is never aged out as routine housekeeping.

## [1.6.3] - 2026-07-08

### Fixed

- A per-action cooldown no longer surfaces a member toast ("You're on cooldown for this action - try again in a bit."). The cooldown skips the award silently, as it did before the notice was added in 1.4.1; a cooldown is a transient anti-burst limit and the notice read as an error for normal activity. Daily/weekly cap notices (a real, resetting limit) are unchanged. The surfaced set is filterable via `wb_gam_award_skip_toast_reasons`.

## [1.6.0] - 2026-06-21

Adds the Wbcom Family Kit integrations guide, share-ready badge pages with social images, and fully styled block editor previews.

### Added

- Wbcom Family Kit: a new Integrations tab that guides you to related Wbcom products (WPMediaVerse, Jetonomy, BuddyNext, Learnomy, WP Career Board, WB Listora) with one-click install and activate for the free members.
- Badge share pages now generate a dynamic 1200x630 social share image per badge and earner, with Open Graph and Twitter card meta for rich link previews.
- Block editor previews now render every block styled inside the editor canvas, and the Give Kudos block gained full editing controls and a styled preview.
- New `wb_gam_og_accent_color` filter to customize the badge share image accent color.

### Changed

- Points settings are now grouped by the source plugin instead of by category, so each integration's points are easier to find.
- The setup wizard is reoriented around the Wbcom family of products.
- The badge share page is rebuilt as a polished card with copy-link and X, Facebook, and LinkedIn share actions, replacing the old browser prompt popup.
- Family product logos in the Integrations tab render at a consistent size.


## [1.5.6] - 2026-06-15

Bug-fix release: correct level progression, instant admin level edits, and a hardened release build.

### Changed

- Release build (`bin/build-release.sh`) now hard-fails if `vendor/` is incomplete after `composer install` (missing autoloader or Action Scheduler), so a deps-less zip can never be packaged (Basecamp 9993571511).

### Fixed

- Level progression now follows the configured level order (`sort_order`) instead of the raw points threshold, so the dashboard nudge and level-progress card name the correct next level when thresholds are edited out of order (Basecamp 9995220498).
- Editing a level in the admin now invalidates the level cache immediately, so changes reflect without waiting for the cache TTL.
- Badge creation via the REST API now returns HTTP 201 Created (was 200), matching the levels controller and REST convention.


## [1.5.5] - 2026-06-11

Member-facing polish: an admin accent control, a restrained on-brand activity stream, and faster realtime feedback.

### Added

- Settings > Appearance accent-color control applied across member-facing surfaces, so gamification matches the community brand.

### Changed

- Redesigned the BuddyPress activity cards (badge, level, kudos, challenge) to a single theme accent with a flat surface and a subtle edge, replacing the per-type rainbow and heavy top strip.
- Activity headlines now read as a short generic verb ("earned a badge") so they no longer repeat the card beneath them.
- Admin-screen consistency sweep: unified buttons, replaced blank navigation icons, tokenized colors for dark mode, responsive tables, accessible tap targets.

### Fixed

- Realtime points/badge toasts arrive in ~15s instead of up to a minute (heartbeat interval was falling back to the WordPress default).
- Badge artwork stays legible in dark mode via a light medallion plate on profiles and in the activity stream.
- Legacy activity items convert to the modern card automatically on update across all four event types, with no manual step.
- Public profiles show "1 badge" (singular) correctly.
- Accessible names on the email-notification toggles and the submission reject-reason field.
- i18n: aligned the "%d badge" translator comment across surfaces (make-pot warning-free).
- Admin screens on WordPress 6.9+ no longer show repeated "ability category not registered" notices and the "headers already sent" warnings they caused after install.

### Dev

- Gamification abilities now register correctly with the WP Abilities API: category registration, executable callbacks proxied to the documented REST routes, permission gates per auth level, and input schemas.
- Regression journey + unit test covering the activity card and generic-headline contract.


## [1.5.3] - 2026-06-02

Site-owner control release: the admin controls communities expect for managing who earns, plus bulk operations and config portability. All new REST endpoints live under `wb-gamification/v1` (admin-gated, namespaced - no WordPress core or BuddyPress conflict).

### Added

- Settings > Access: exclude roles or specific accounts from earning. `PointsEngine::user_can_earn()` enforces it at every award path - the registered-action rate-limit gate AND directly in `award()` / `award_batch()` (which login bonus, community-challenge bonus, and approved submissions call directly). Manual admin REST award + CLI `points award` override via `force`. Excluded users are also hidden from leaderboards. New filter `wb_gam_user_can_earn`. `wb_gam_sandboxed` meta added to GDPR export + erase.
- Members admin page (Gamification > Members): searchable, paginated roster of every member with points / level / badges, primed N+1-safe, plus per-member award (links to Award Points), exclude/include, and reset-points. New `GET wb-gamification/v1/members`, `POST .../{id}/exclude`, `POST .../{id}/reset-points`.
- Bulk award: `POST wb-gamification/v1/points/bulk` awards the same points to a whole role or all members via `PointsEngine::award_batch` (exclusion-aware). Bulk Award card on the Award Points page.
- Settings > Tools: import/export the plugin configuration as JSON (`WBGam\Engine\SettingsIO` + `ToolsController`: `GET .../tools/export-settings`, `POST .../tools/import-settings`). Runtime/derived/schema options (db version, feature schema gates, caches, snapshots, flush markers) are excluded so an import never corrupts the target site.
- Settings > Tools: Rebuild leaderboard maintenance button (`POST .../tools/recompute-leaderboard`) - the admin equivalent of `wp wb-gamification doctor --recompute-leaderboard`.
- Settings > Modules: optional-module on/off toggles (`WBGam\Engine\ModuleToggles`). Disabling a module suppresses its blocks (`render_block`) + shortcodes (`do_shortcode_tag`) and removes its admin submenu page (`remove_submenu_page`); data is preserved. Covers kudos, streaks, challenges, community challenges, cohort leagues, redemption store. Filter `wb_gam_module_enabled`. Distinct from `FeatureFlags` (schema gates).
- Settings > Points: opt-in inactivity point decay (`WBGam\Engine\PointsExpiry`, daily `wb_gam_points_decay` cron). OFF by default; when enabled, decays the balance of members inactive beyond N days by a configured percent, applied once per inactivity streak (`wb_gam_decayed_at` meta). Fires `wb_gam_points_decayed`.
- Settings > Tools: Reset all member progress (`WBGam\Engine\ProgressReset` + `POST .../tools/reset-progress`, admin-only + explicit `confirm`). TRUNCATEs 12 progress/derived tables, resets community-challenge counters, clears per-user progress meta, busts the leaderboard cache. KEEPS all definitions, config, member prefs, webhooks, API keys, settings. `ProgressResetTest` guards against a config table ever entering the wipe list. Fires `wb_gam_progress_reset`.

### Changed

- `PointsEngine::award()` / `award_batch()` gained a `force` parameter (default false) so deliberate admin/CLI grants can override earning exclusion while automatic awards respect it.

### Fixed

- Earning exclusion had no admin UI before this release - the `wb_gam_sandboxed` veto was only honored by the Jetonomy adapter, so native point awards (login bonus, submissions, manifest actions) could not be excluded without code.


## [1.5.2] - 2026-06-01

Performance and notification-quality release. Built to stay fast on large, live communities.

### Added

- WooCommerce My Account "Achievements" endpoint (`/my-account/achievements/`), gated on WooCommerce being active, for stores that run WooCommerce without BuddyPress. Renders the member's full Hub dashboard by reusing the hub block (My Account is always self-scoped) plus a link to the mapped Hub page. One-time guarded rewrite flush so the endpoint resolves after upgrade.
- Optional LearnDash profile "My Achievements" link to the mapped Hub page (via `learndash_shortcode_profile_before_template`). OFF by default - LearnDash has no native profile-section API, so the link is opt-in via `add_filter( 'wb_gam_learndash_profile_link', '__return_true' )`. Deliberately a single link, not stat blocks.
- Shared `WBGam\Engine\MemberSurface` renderer + `wb_gam_member_surface_html` filter: the BuddyPress tab, WooCommerce endpoint, and LearnDash link all reuse one path (asset enqueue, block rendering scoped to a member, mapped "View full dashboard" link, wrapper) with no duplicated display logic. Jetonomy is intentionally not given a surface - it has its own built-in leaderboard and its profiles ride on BuddyPress.
- BuddyPress profile "Achievements" tab with sub-tabs (Overview / Badges / Points / Streak). Renders the displayed member's points, level progress, streak, badges, and points history by reusing the existing blocks via their `user_id` shortcodes - no duplicated profile templates. Viewable on any member's profile, not just your own. Overview stays a concise personal summary (points + streak); the site-wide earning guide remains on the Hub.
- Admin setting for toast notification placement (Settings > Realtime): bottom-right (default), bottom-left, top-right, top-center, with corner-aware slide-in.
- `wb_gam_sse_allowed` filter to opt into SSE streaming on hosts provisioned for long-lived connections.
- `PointsEngine::prime_totals()` and `BadgeEngine::prime_earned_badges()` batch cache-prime APIs for per-row listing surfaces.
- `WBGam\Integrations\Jetonomy\DisplayDefer`: on a Jetonomy site the leaderboard defers to Jetonomy's reputation ranking. `JetonomyIntegration` already mirrors every reputation delta 1:1 into the points ledger, so wb-gam's leaderboard is a duplicate of Jetonomy's `ORDER BY reputation DESC` ranking. The `leaderboard` and `top-members` blocks/shortcodes are suppressed (via `render_block` + `do_shortcode_tag`) and the Hub `Leaderboard` card is dropped, so members see one ranking. Default-on when `JETONOMY_VERSION` is defined; override with `wb_gam_defer_leaderboard_to_jetonomy`. Badges are deliberately NOT deferred - wb-gam's badge engine (OpenBadges 3.0, expiry, share pages, cross-integration triggers) is the broader system and the two badge sets are complementary, not duplicates.

### Changed

- Realtime transport now defaults to WP Heartbeat instead of SSE/auto; SSE is opt-in behind `wb_gam_sse_allowed`. Removes a 28-second PHP-worker hold per logged-in page that did not scale on a standard PHP-FPM pool.
- Heartbeat steady-state interval raised from 5s to 15s, with a 30-second fast burst after member actions and near-suspend on backgrounded tabs (cuts steady-state request load roughly 3x).
- Member directory, leaderboard, and top-members blocks prime per-page data in a fixed number of queries, removing per-row N+1 (directory 82 to 4 queries per page; leaderboard badges 20 to 1; top-members levels 42 to 0 on warm data). Validated against a 1,000,000-row / 100,000-user dataset.
- Reward toasts resolve a human reason for every award (action label, or the admin-entered reason for manual awards); only same-action awards merge.
- Frontend surfaces (Hub, blocks, member profile) map their neutral color tokens (`--wb-gam-color-*`, `--gam-*`) to the host theme's `--bx-color-*` tokens, so they follow BuddyX and BuddyX Pro light/dark mode automatically. Muted text uses `color-mix` to stay readable on either surface. Tint backgrounds (icon chips, status pills, podium rows) mix over the theme surface so they adapt instead of showing opaque light blobs, and the brand accent keeps its hue but lightens on dark surfaces for contrast. Themes that do not expose `--bx-color-*` fall back to the original light values, so behaviour is unchanged off the BuddyX family.
- My Badges flyout shows two columns so each badge's art, title, and description are readable instead of cramped three-up.

### Fixed

- Toast stack overlapped the theme header/navigation; it now anchors to a configurable corner (default bottom-right).
- Duplicate toasts when SSE and Heartbeat both delivered the same event. SSE now stamps the canonical queue id the client dedupe keys on.
- Points toast displayed a contextless "+N Points (M actions)" count with no indication of what earned the points.
- Member profile pages at `/u/{username}` returned 404 for every member: public visibility required an opt-in flag that no member-facing UI ever wrote. Public profiles now default to on (opt-out via a `0` per-user flag), the owner and admins can always view a profile, and the Privacy visibility check uses the same opt-out default.
- Removed em-dashes (and en-dashes) from all translatable strings and seeded labels/descriptions across frontend and admin, replaced with hyphens per house style. Code comments are untouched. Existing seeded badge descriptions in the database were migrated too.


## [1.5.1] - 2026-06-01

PHP compatibility hotfix. Restores parsing on PHP 8.0/8.1 and lowers the supported floor to PHP 8.0. CI now lints PHP 8.0 through 8.4.

### Fixed

- **Fatal `E_COMPILE_ERROR` on PHP 8.1 and below.** `KudosEngine::send()` declared a `true|WP_Error` return type. The standalone `true` literal type was only added in PHP 8.2, so on PHP 8.0/8.1 the engine parsed `true` as a class name (`WBGam\Engine\true`) and the whole site crashed with `Cannot use 'WBGam\Engine\true' as class name as it is reserved`. Widened to `bool|WP_Error` (the docblock keeps the precise `@return true|WP_Error`).
- **`Event` value object used `readonly` properties (PHP 8.1+).** Broke parsing on PHP 8.0. Properties are now plain `public`; immutability is enforced by convention - the constructor is the only writer and `with_point_type()` returns a new instance.
- **`OpenApiCommand::error()` used the `never` return type (PHP 8.1+).** Changed to `void` so the file parses on PHP 8.0.

### Changed

- Minimum supported PHP lowered from **8.1 to 8.0** (`Requires PHP`, `composer.json`). The CI lint matrix already covers 8.0–8.4.

## [1.5.0] - 2026-05-28

Second bug-sweep release. Closes 21 reported issues across blocks, admin, notifications, and integrations. Adds a manual-award admin UI, a circuit-breaker for runaway Action Scheduler state, and two new local-CI gates that catch the bug classes we hit during the sweep before they ship again.

### Added

- **Manual-award form on the Badge edit screen.** New panel below the badge edit form (`BadgeAdminPage`) lets admins grant any rule-driven or manually-awarded badge to a chosen member without writing SQL. Uses the shared `admin-rest-form` pattern + `wp_dropdown_users`.
- **`MemberUploadCap` engine.** Grants `upload_files` to every logged-in member via the `user_has_cap` filter so the Submit Achievement block's Add Media button works for non-admins. Opt-out filter: `wb_gam_grant_member_uploads`. Booted via `FeatureFlags::CORE_ENGINES`.
- **Action Scheduler circuit-breaker + drain CLI.** `ActionSchedulerCleaner` now refuses to enqueue new cleanup jobs when the `actionscheduler_actions` table breaches the danger threshold; `wp wb-gamification as drain` provides a manual escape hatch. Closes the 3.5M-row runaway on the production install that triggered PERF-002.
- **Local-CI gate 2.13 (boot-invariants).** PHP tokenizer-based detector (`bin/check-boot-invariants.php`) walks `token_get_all`, finds every `T_CLASS` at depth=0, and fails the build if a `class_exists($name, false)` guard sits above it. Root cause of the silent boot failure that hid the admin menu.
- **Local-CI gate 2.14 (badge-condition contract).** Parses `Installer::seed_default_badges()` and asserts every "First X" / "N posts/comments" badge uses `action_count` with a matching action_id, and every "N points" badge uses `point_milestone`. Cross-references action_ids against `integrations/*.php`.
- **`CommunityChallengeEngine::get_visible()`.** Returns active + completed-but-not-expired challenges so the block keeps completed challenges visible until their expiry.
- **`CohortEngine::get_tier_name(int)` + `CohortEngine::SETTINGS_OPTION`.** Single resolver reads `wb_gam_cohort_settings` and falls back to the `TIERS` constant; consumed by the Cohort Rank block and admin surfaces.

### Changed

- **Toast notifications use WP Heartbeat `fast` interval (5 s).** `assets/js/heartbeat.js` default switched from `standard` (15 s) to `fast` for the gamification surface so realtime feedback feels immediate without paying the cost everywhere.
- **Earning Guide card layout reflowed.** Icon + points sit on a top row; the action label drops to a full-width row below so long action names no longer wrap vertically inside a cramped middle column.
- **Cohort Rank block carries tier-coloured accents.** `render.php` writes a `data-tier` attribute; per-tier CSS variables in `style.css` apply Bronze / Silver / Gold / Diamond accents.
- **Community Challenges completed-state visual treatment.** New green pill + gradient card so completed challenges read distinctly from active ones. `index.js` now `import './style.css'` (the missing import was silently dropping per-block CSS from the webpack build).
- **User Status Bar chevron + offset.** Replaced the filled-circle toggle with an SVG-mask chevron; added `--wb-gam-status-bar-top-offset` CSS variable so the sticky panel sits below custom theme admin bars.
- **WooCommerce purchase events fire on `woocommerce_payment_complete`.** Previously bound to `woocommerce_order_status_completed`, which only fires when an admin manually marks the order complete. First-purchase count query now uses `status IN ('processing', 'completed')` to account for orders that the gateway has confirmed but the admin has not yet marked complete.
- **Hub Challenges card combines counts.** `src/Blocks/hub/render.php` now uses a `panel_blocks` array supporting multiple blocks per hub panel; the Challenges card surfaces in-flight community challenges alongside personal challenges.
- **Default badge conditions corrected to match badge names.** First Post / Prolific Writer / Content Creator track `action_count` of `wp_publish_post`; First Comment / Engaged Reader track `action_count` of `wp_leave_comment`. Replaces the 50-points placeholder that fired on the wrong trigger.

### Fixed

- **Class-hoist guard silently aborted boot.** Removed the `class_exists($plugin_class, false)` guard at the top of `wb-gamification.php`. PHP processes top-level class declarations during the compile phase, so the guard always returned true at file's first line; the boot closure never registered, the admin menu never appeared. Gate 2.13 (above) prevents the regression.
- **Setup Wizard now triggers on first activation in CLI / sandbox flows.** `Installer::maybe_install` on `plugins_loaded@0` covers restore-from-backup, container clone, and `wp plugin activate` scenarios that bypass the standard activation hook.
- **Redemption emails actually send.** Added `redemption` to the `EVENTS` whitelist in `EmailSettingsController` so the per-event toggle gates the redemption confirmation email correctly.
- **Redemption Store reads `stock=0` as Unlimited.** Block contract aligned with the admin UI (which already documented `stock=0` = unlimited).
- **Community challenge bonus no longer dead-letters.** `CommunityChallengeEngine` now registers `wb_gam_community_bonus_award` as an Action Scheduler handler that calls `PointsEngine::award` for every contributor; the bonus is no longer enqueued without a listener.
- **Cohort tier names reach the frontend.** `CohortEngine::get_tier_name()` now reads `wb_gam_cohort_settings` and the Cohort Rank block consumes the new resolver instead of the raw `TIERS` constant.
- **Duplicate toast notifications eliminated.** Set-based dedupe in `assets/js/toast.js` keyed on `_id` (or content fingerprint as fallback) closes the cursor-race that produced repeated bubbles when multiple heartbeat consumers fired in the same tick.
- **LeaderboardNudge infinite-AS recursion contained.** `points_changed` broadcasts no longer re-enter `LeaderboardNudge::dispatch_batch` on installs where the change handler can loop back through the dispatcher.

### Developer

- **Manifest v2.2 refreshed end-to-end.** `audit/manifest.json` + `manifest.summary.json` now reflect 56 endpoints, 23 tables, 19 blocks, 44 services, 13 admin pages, 10 WP-CLI commands. `audit/derived/` caches 16 static-analysis sub-checks including the new `boot-hoist-guards` finder.
- **plan/ + audit/ consolidated.** `plan/MASTER-CHECKLIST.md` is now the single roadmap (90 shipped / 10 pending); 21 dated release/bug-sweep/UX-audit files were folded in and removed. Recoverable via `git log --diff-filter=D --follow plan/<path>`.

## [1.4.0] - 2026-05-25

Bug-sweep release. 11 reported issues fixed plus two stability wins discovered during code-level triage of the Basecamp queue.

### Added

- **Give-kudos block + shortcode** - new `wb-gamification/give-kudos` block and `[wb_gam_give_kudos]` shortcode let any logged-in member send kudos from any frontend page. Recipient resolved server-side from username or email.
- **Per-action cooldown + daily-cap admin override** - Settings → Points table now exposes editable cooldown (seconds) and daily-cap inputs per action with autosave to `POST /actions/{id}/overrides`. Resettable via `DELETE`.
- **ActionSchedulerCleaner** - daily cron prunes pending, failed, and complete `actionscheduler_actions` rows older than 7 days. Retention is filterable via `wb_gam_as_retention_days`. Prevents the long-running AS bloat that was causing slow page loads on busy installs.

### Changed

- Settings dashboard container now uses 1600px max-width on wide monitors; consolidated a duplicate `.wbgam-wrap` rule that was overriding the limit.
- Challenges and Community Challenges admin pages unified under a single Challenges menu entry with Individual / Community tabs. Old `?page=wb-gam-community-challenges` URLs still route correctly.
- Async flag dropped on five low-volume BuddyPress + WPMediaVerse actions (activity update, activity comment, friend accept, media reaction, media comment received, photo favorite received) so points update synchronously without Action Scheduler delay.
- Admin notices now render above the WB Gamification chrome instead of being visually trapped inside `.wbgam-wrap` (DOM-level lift in `assets/js/admin-rest-form.js`).
- Configure Points and Top Actions dashboard CTAs route to the in-page Points tab via hash anchor (`#points`) instead of the broken `?tab=points` query string.

### Fixed

- **LeaderboardNudge AS queue runaway** - `dispatch_batch()` now calls `as_has_scheduled_action()` before enqueueing per-user nudges, so repeated cron runs no longer compound into thousands of duplicate pending jobs.
- **Challenge timezone drift** - `ChallengeEngine` start / end queries use `UTC_TIMESTAMP()` instead of MySQL `NOW()`, matching the UTC-stored values written by the admin form. Challenges now activate at the correct moment on servers with a non-UTC MySQL session timezone.
- **datetime-local UTC hydration** - admin Challenge + Community Challenge edit inputs now convert UTC values to the browser's local time on page load (`data-wb-gam-utc` + `hydrateUtcDateTimeInputs`), so the saved time stops drifting by the timezone offset on every edit.
- **Empty toast text** - `NotificationBridge::on_level_changed` and `on_streak_milestone` now backfill a translated `message` string so the toast bubble is no longer empty.
- **Duplicate challenge completion side effects** - `ChallengeEngine::complete_challenge()` no longer calls `do_action('wb_gam_challenge_completed')` twice; BP activity rows, webhook deliveries, and emails now fire once per completion.
- **Kudos recipient lookup** - `KudosController::create_item` accepts a `recipient_login` field and resolves usernames or emails to user IDs server-side, so the new give-kudos block doesn't depend on the public `/wp/v2/users` endpoint (which only returns post authors).
- **BP activity filter labels** - `ActivityIntegration::register_activity_types` now exposes four distinct filter entries (Badge earned, Level up, Kudos sent, Challenge complete) instead of collapsing into one Gamification row. Sites can override via the new `wb_gam_activity_context_label` filter.
- **Admin menu icon disappears outside plugin pages** - the Gamification top-level menu icon is painted via a CSS pseudo-element that uses the Lucide font. The font + paint rule were only loaded on WB Gamification admin pages, so the icon showed as a blank square on Posts, Pages, Tools, etc. Both are now enqueued globally on every admin screen via a dedicated `wb-gam-admin-menu-icon` style handle.

### Improved (post-merge follow-ups)

- **Leaderboard rows** show points-with-icon plus badges-earned count alongside each member. New helper `BadgeEngine::count_user_badges()` reuses the object-cached badge list so leaderboard rendering stays O(N) on per-user lookup.
- **BuddyPress member directory** rank line now renders Level · Points · Badge count (with icons) instead of just the level name. Falls back gracefully - nothing rendered for members with no level, no points, and no badges.
- **Jetonomy free integration** - new `integrations/jetonomy.php` manifest covers four events that previously had no gamification coverage:
  - `jetonomy_space_joined` (5 pts) - joining a community space.
  - `jetonomy_join_request_approved` (10 pts) - admission to a gated space.
  - `jetonomy_trust_level_up` (50 pts) - promotion to a higher Jetonomy trust level (demotions never award).
  - `jetonomy_membership_activated` (25 pts) - paid-membership activation across all 9 host-plugin adapters (RCP, PMPro, MemberPress, WooCommerce Subscriptions, Sensei, LearnDash, MasterStudy, Tutor, LifterLMS).
- **Jetonomy Pro DM-received** (1 pt, cooldown 120 s, daily cap 10) - recipient earns points when a Jetonomy private message is delivered. Self-DMs return user id 0 so they never award. Daily cap protects against spam-DM gaming.

### Removed

- `JetonomyIntegration` no longer registers three filter listeners (`jetonomy_reputation_points_map`, `jetonomy_reputation_pre_change`, `jetonomy_leaderboard_items`) - audit of Jetonomy 1.4.4 confirmed those filters have no emit site upstream, so the listeners + their supporting methods (`filter_points_map`, `filter_pre_change`, `filter_leaderboard_items`, `campaign_is_active`, `campaign_covers_action`) were dead code. The `wb_gam_sandboxed` veto preserved by moving the check into the working `on_reputation_changed` mirror path. Tracked upstream as a Jetonomy card to land the missing filter emissions.

### Dev

- New filter `wb_gam_as_retention_days` (default `7`) to tune Action Scheduler retention per site.
- New filter `wb_gam_activity_context_label` exposes BP activity context labels for per-type customisation.
- New REST routes: `POST /actions/{id}/overrides`, `DELETE /actions/{id}/overrides` (admin-only).

## [1.3.0] - 2026-05-18

Jetonomy 1.4.3 + Pro event triggers and an in-tree WPMediaVerse Free + Pro manifest stack.

### Added

- **Jetonomy 1.4.3 integration** - reputation and leaderboard wiring via the manifest layer.
- **Jetonomy Pro event triggers** - polls, direct messages, badges, and reactions emit gamification events.
- **WPMediaVerse Free + Pro manifests** - owned in-tree so the host site no longer ships the manifest layer.
- **`wb_gam_award_skipped` hook** - fires from every silent-skip path in the engine so integrations can react to skipped awards.

### Fixed

- Points history view renders the manifest label instead of the raw `action_id`.
- WPMediaVerse handlers use upstream hook arguments instead of a broken static lookup.
- Boot path shows an admin notice instead of a fatal error when `vendor/` is missing (#49).

## [1.2.0] - 2026-05-10

Distribution pipeline and admin polish ahead of the integration release.

### Added

- EDD SDK integration for automatic plugin updates from wbcomdesigns.com.

### Changed

- Consolidated admin stylesheets into a single `assets/css/admin.css`.
- Populated admin dashboard with KPI cards, top actions, top earners, and a daily sparkline.
- `submit-achievement` view.js is translation-ready.

## [1.0.0] - 2026-05-06

First public release.

### Added - Engines & APIs

- **Event-sourced points engine** with 30+ auto-detected actions across 10 integrations.
- **Async award pipeline** via Action Scheduler - points / badges / streaks resolve out of the request hot path.
- **Materialised user-totals table** (`wb_gam_user_totals`) - single-row PK lookups instead of full-aggregation SUMs on the leaderboard.
- **Multi-currency points** - `wb_gam_point_types` + `wb_gam_point_type_conversions` tables, atomic `START TRANSACTION` + `FOR UPDATE` lock for currency conversions.
- **Snapshot-cached leaderboard** with 4 time periods (daily, weekly, monthly, all-time) and group-scoped queries.
- **Cohort leagues** - automatic ranking within signup-week / role / custom cohort groups.
- **30 pre-built badges** with point-milestone and action-count auto-award conditions; visual editor for custom badges.
- **5-level progression** (Newcomer → Apprentice → Member → Champion → Legend) with configurable thresholds.
- **Individual challenges** with admin manager, bonus points, and date-range gating.
- **Community challenges** with aggregate group target + per-contributor reward distribution.
- **Daily / weekly streak tracking** with grace period, 7 milestone tiers, bonus rewards.
- **Peer kudos** with daily-give cooldown, receiver / giver points, public feed.
- **Submission queue** (`wb_gam_submissions` table) - UGC achievements with admin approval routing through the standard award pipeline.
- **Daily login bonus** with 5-tier ladder (`[1=>10, 3=>20, 7=>50, 14=>100, 30=>250]`).
- **Public profile pages** at `/u/{user_login}` with privacy gate, OG meta, Schema.org JSON-LD.
- **Year-in-review recap** with shareable summary (top action, top badges, longest streak).
- **Redemption store** - custom / WooCommerce-backed rewards with point cost, stock, active/inactive state.
- **Outbound webhooks** for Zapier / Make / n8n integrations.
- **Weekly recap email engine** with member-personalised digests + admin test-send.
- **Transactional emails** for level-up / badge-earned / challenge-completed / kudos-received.
- **OpenBadges 3.0 credential issuance** at `/credentials/{badge}/{user}`.
- **Public OG share URL** for badges (`/?wb-gam-share=<badge_slug>`).

### Added - Frontend

- **17 Gutenberg blocks** - leaderboard, hub, member-points, points-history, badge-showcase, level-progress, challenges, community-challenges, cohort-rank, top-members, kudos-feed, streak, redemption-store, year-recap, daily-bonus, submit-achievement, earning-guide.
- **15 shortcodes** with parity to the blocks.
- **Toast notifications** via WordPress Interactivity API + REST polling.
- **Hub page** auto-created on activation (idempotent - never duplicates).
- **Mobile-responsive** at 390px viewport across every block + admin page.
- **Dark-mode-aware** token re-derivation; WCAG AA contrast on every surface.

### Added - Admin

- **Setup wizard** with 5 starter templates (Blog, Community, Course, Coaching, Nonprofit).
- **Modern admin UI** - sidebar navigation, card layout, 14px nav labels with 18px Lucide icons, 40px tap targets.
- **Analytics dashboard** - 6 KPI cards, top-actions table, daily sparkline, configurable date range (7d / 30d / 90d).
- **Manual award page** - admin REST endpoint with cap-drift sentinel (subscriber-attempt regression test).
- **13 admin pages**: Dashboard, Analytics, Badges, Challenges, Community Challenges, Cohort Leagues, Award Points, API Keys, Redemption Store, Webhooks, Submissions, Point Types, Point-Type Conversions.
- **Welcome notice** on plugin admin pages until setup wizard is completed.
- **3rd-party-notice suppression** via body-class-scoped CSS (keeps plugin own + critical core).

### Added - Platform

- **REST API** with 65 endpoints across 24 controllers; standardised envelope (`items_key`, `total`, `pages`, `has_more`); all responses ISO 8601 UTC; per-resource filter hooks.
- **OpenAPI 3.0 spec** auto-generated at `/wp-json/wb-gamification/v1/openapi.json`.
- **API-key authentication** via `X-WB-Gam-Key` header for cross-site / mobile / headless clients.
- **WP Abilities API** registration of 12 abilities for AI-agent discovery.
- **GDPR-compliant** data export + erasure registered with WP core.
- **WP-CLI** commands: `points`, `member`, `actions`, `logs`, `export`, `doctor`, `replay`, `email-test`, `qa`, `scale`.

### Added - Integrations

- **9 first-party integration manifests**: BuddyPress, bbPress, WooCommerce, LearnDash, LifterLMS, MemberPress, GiveWP, The Events Calendar, ACF, Elementor.
- **Graceful degradation** - every integration silent when its host plugin is absent (verified by `audit/journeys/release/06-integration-graceful-degradation.md`).

### Added - Quality

- **Documentation** - 55 customer-facing markdown files across 7 categories at `docs/website/`.
- **Unit + integration test suite** - 108 tests, 236 assertions, PHPUnit + Brain Monkey.
- **Static analysis** - PHPStan level 5 clean, baseline 0 entries.
- **Coding standards** - WPCS pass on every file in CI; 11 plugin-specific rules enforced via `bin/coding-rules-check.sh`.
- **Journey corpus** - 15 deterministic journey files at `audit/journeys/` covering customer / admin / qa / security / release flows.
- **Pre-release agent smoke** - generic Claude-level `wp-plugin-smoke` skill consumes per-plugin `docs/qa/qa.config.json` to dispatch Sonnet for the full smoke walk.
- **Build-release gate** - `bin/build-release.sh` refuses to package without a green smoke report at `docs/qa/.last-smoke-pass.json`.

[Unreleased]: https://github.com/vapvarun/wb-gamification/compare/v1.6.5...HEAD
[1.6.5]: https://github.com/vapvarun/wb-gamification/compare/v1.6.4...v1.6.5
[1.0.0]: https://github.com/vapvarun/wb-gamification/releases/tag/v1.0.0
