=== WB Gamification ===
Contributors: vapvarun, wbcomdesigns
Tags: gamification, points, badges, leaderboard, buddypress
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.7.4
License: GPL-2.0+
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Complete gamification for WordPress + BuddyPress. Points, badges, levels, leaderboards, challenges, streaks, kudos - zero config, works instantly.

== Description ==

WB Gamification is a universal gamification engine that works with any WordPress site. Install, activate, run a two-minute Setup that reads the plugins on your site - gamification starts immediately. Or skip it: every plugin's own defaults already work.

The engine awards points automatically when members perform actions on your site. Points unlock badges, advance levels, fuel leaderboards, and power streaks. Everything is configurable from the admin, but sensible defaults mean it works from day one.

= Why WB Gamification? =

* **Zero config** - Setup finds every plugin on your site with gamification actions. Pick the ones to reward, choose a pace, and launch.
* **Universal** - Works with plain WordPress, BuddyPress, WooCommerce, LearnDash, bbPress and 18 more plugins. Auto-detects what you have installed.
* **Scalable** - Async award pipeline, snapshot-cached leaderboards, object caching everywhere. Built for 100K+ members.
* **API-first** - 88 REST endpoints, outbound webhooks, WP Abilities API. Mobile apps, headless frontends, and AI agents are first-class consumers. Admin UI is REST-driven internally - what the admin saves is what the API exposes (no parallel form-post surface).
* **No add-on model** - Every integration, every advanced engagement mechanic, every admin surface ships free. No paid extensions for BuddyPress support, cohort leagues, redemption store, or webhooks.

= Core Features (Free) =

* **Points Engine** - Configurable points for 30+ actions across WordPress, BuddyPress, WooCommerce, LearnDash, bbPress, and more. Event-sourced architecture ensures every point is traceable.
* **Badge System** - 30 pre-built badges with auto-award conditions (point milestones, action counts). Create unlimited custom badges with the visual badge editor.
* **Level Progression** - 5 default levels (Newcomer to Champion). Fully customizable thresholds. Progress bars on member profiles.
* **Leaderboard** - All-time, monthly, weekly, and daily rankings. Scope by BuddyPress group. Snapshot caching for performance at scale.
* **Challenges** - Time-bound goals with bonus points. Admin creates challenges, members track progress automatically.
* **Streaks** - Daily activity tracking with grace periods, milestone detection (7, 30, 100, 365 days), and bonus rewards.
* **Peer Kudos** - Members recognize each other with kudos. Configurable daily limits and point awards for both sender and receiver.
* **19 Gutenberg Blocks** - Leaderboard, member points, badge showcase, level progress, challenges, streak, top members, kudos feed, year recap, points history, earning guide, hub, redemption store, community challenges, cohort rank, daily bonus, give kudos, submit achievement, user status bar. Every block follows the Wbcom Block Quality Standard (apiVersion 3, per-side spacing × 3 breakpoints, hover/focus states, design tokens, per-instance scoped CSS).
* **18 Shortcodes** - Every block except Submit Achievement and User Status Bar is also available as a shortcode for classic editor and page builders (Elementor, Beaver Builder, Bricks).
* **REST API** - 88 endpoints across 29 controllers. Full CRUD for all resources. API key authentication for cross-site setups. Admin UI consumes the same REST API as 3rd-party integrations.
* **BuddyPress Integration** - Profile rank display, activity feed events, member directory badges, notification bridge.
* **Toast Notifications** - Real-time popups (bottom-center by default, placement set in Settings > Realtime) when members earn points, badges, or level up. 6 notification types with auto-dismiss. Promise-based confirm modals replace native browser dialogs (a11y-friendly).
* **Analytics Dashboard** - 6 KPI cards, top actions, top earners, daily points sparkline. Period selector (7/30/90 days).
* **WP-CLI Commands** - `points award`, `member status`, `actions list`, `logs prune`, `export user`, `qa seed_pages`, and the `doctor` readiness check.
* **Developer Hooks** - 98 action hooks and 105 filter hooks for extending every write path. Every REST endpoint fires `before_*` filters (return WP_Error to abort) and `after_*` actions.
* **Cohort Leagues** - Duolingo-style weekly competitions with promotion/demotion percentages and per-cohort leaderboards.
* **Community Challenges** - Team goals with global progress (Pokemon GO model). Members contribute to a shared counter; everyone earns when the target is hit.
* **Redemption Store** - Members spend points on rewards. Built-in support for custom rewards (your hook), WooCommerce coupons, and Wbcom Credits SDK.
* **Badge Sharing** - Public share pages with OG meta, LinkedIn deep-links, OpenBadges 3.0 verifiable credentials.
* **Outbound Webhooks** - HMAC-signed webhooks for Zapier, Make, n8n. Configure events from the admin UI; deliveries auto-retry up to 3 times.
* **Weekly Recap Emails** - Automated weekly summary sent to members (opt-out per user).
* **Tenure & Site-First Badges** - Anniversary milestones (1yr, 2yr, 5yr, 10yr) plus first-mover badges that the first member to perform an action earns uniquely.
* **Privacy Compliant** - GDPR data export and erasure via WordPress privacy tools. Members opt out of leaderboard / hide rank from profile.

= Integrations (Auto-detected) =

All integrations are auto-detected and require zero configuration. Install the plugin - gamification actions appear automatically.

* **WordPress** - Registration, first login, profile completion, posts, comments (always on)
* **BuddyPress** - Activity updates, comments, friendships, groups, profile completion, reactions, polls, member blog, photos and messages
* **bbPress** - New topics, replies, closed (resolved) topics
* **WooCommerce** - Orders, first purchase, product reviews, wishlists, add to cart
* **LearnDash** - Courses, lessons, topics, quizzes, assignments, enrollment, groups
* **LifterLMS** - Courses, lessons, quizzes, enrollment, memberships, achievements, certificates
* **Tutor LMS** - Courses, lessons, quizzes, enrollment, reviews, questions
* **MemberPress** - Memberships, renewals, first signup
* **GiveWP** - Donations, first donation, campaign goals
* **The Events Calendar** - RSVPs, tickets, check-ins
* **Wbcom plugins** - BuddyNext, WPMediaVerse, Jetonomy and Jetonomy Pro, Learnomy and Learnomy Pro, Eventonomy and Eventonomy Pro, Listora and Listora Pro, WP Career Board and WP Career Board Pro, WP Sell Services

How many actions you get depends on the plugins you run: 8 on plain WordPress, up to 126 with every supported plugin active. Settings > Points lists exactly the actions your own site has.

= Roadmap =

The free plugin ships every gamification mechanic out of the box. Future add-ons will focus on enterprise-grade features:

* **Profile Cosmetics & Frames** - Visual upgrades members can purchase with points (in development)
* **Mission Mode** - Branching, narrative-driven gamification flows
* **Real-time WebSocket layer** - Live leaderboard updates and notifications without polling
* **GraphQL API** - Flexible queries for mobile/headless frontends
* **AI intelligence** - Churn prediction, adaptive challenges, anti-gaming detection
* **JS/RN SDKs** - `@wbcom/wb-gamification-js-sdk` and React Native equivalent
* **ActivityPub federation** - Gamification events into the fediverse

== Installation ==

1. Upload the `wb-gamification` folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. **Setup** opens on your next admin page. Choose which plugins reward members and how generously, then click **Launch gamification**. Or click **Skip setup, I'll configure it myself** to keep each plugin's own defaults. Run it again any time from **Gamification > Tools > Setup**.
4. Points start awarding automatically as members interact with your site.
5. Add gamification blocks to any page using the block editor, or use shortcodes in the classic editor.

= Minimum Requirements =

* WordPress 6.5 or higher
* PHP 8.1 or higher
* MySQL 5.7 / MariaDB 10.3 or higher

= Recommended =

* BuddyPress 14.0+ (for social triggers and profile integration)
* Action Scheduler (bundled with WooCommerce, or install standalone for async processing)

== Frequently Asked Questions ==

= Does this work without BuddyPress? =

Yes. WB Gamification works on any WordPress site. BuddyPress adds social triggers (activity updates, friendships, groups) and profile integration, but the core points/badges/levels system works with standard WordPress actions (registration, posts, comments).

= How do members see their gamification status? =

Three ways: (1) Automatically on BuddyPress profiles - level name, points, and progress bar appear in the profile header. (2) Via Gutenberg blocks or shortcodes placed on any page. (3) Real-time toast notifications (bottom-center by default) when they earn points or badges.

= Can I customize point values? =

Yes. Every action has a configurable point value in **Gamification > Settings > Points**. You can also enable/disable individual actions, set daily caps, and configure cooldown periods. **Gamification > Tools > Setup** lets you pick which plugins reward members, choose a pace for the limits, and change amounts before launch.

= Will this slow down my site? =

No. The engine uses an async award pipeline (via Action Scheduler), object caching on all hot paths, and leaderboard snapshot caching. Designed and tested for 100K+ member communities.

= Can other plugins register gamification actions? =

Yes. Any plugin can drop a `wb-gamification.php` manifest file in its directory. The file returns a PHP array of triggers - WB Gamification auto-discovers it at boot time. No registration call needed. See the [developer guide](https://github.com/vapvarun/wb-gamification/blob/main/docs/website/developer-guide/30-manifest-files.md) for the manifest format.

= How do I check if everything is working? =

Run `wp wb-gamification doctor` from WP-CLI. It validates all 26 database tables, registered actions, badge conditions, REST API routes, cron jobs, integration detection, and market readiness. Use `--verbose` for full detail or `--fix` to auto-repair issues.

= Is this GDPR compliant? =

Yes. WB Gamification integrates with WordPress privacy tools. Members can request data export (points, badges, levels, streaks, kudos) and data erasure through the standard WordPress privacy request system. Members can also opt out of the leaderboard and hide their rank from their profile.

= What happens if I deactivate the plugin? =

All data is preserved in the database. Reactivating the plugin restores everything. If you delete the plugin via the Plugins screen, the `uninstall.php` file removes all 26 tables, options, cron jobs, and transients - a clean uninstall.

= How many things can award points? =

It depends which plugins you run, so there is no single number. A vanilla WordPress site exposes 8 triggers. WooCommerce + LearnDash + BuddyPress brings it to roughly 50. The full Wbcom suite reaches 126, of which 76 need another Wbcom plugin installed. Settings > Points lists exactly the triggers your own site has, and that list is the only count that means anything for you.

= Why did a member stop earning points without being told? =

Daily caps, weekly caps and per-action cooldowns are enforced silently. A member who has hit a limit earns nothing further until the window resets, with no error and no notification. That is deliberate: an award that quietly does not happen is better than nagging your most active members. The skips are still visible to you through the REST API and the event log, so a "points stopped working" report is usually a cap doing its job - check that member's caps in Settings > Points first.

= A badge share link that used to work now returns 404. Why? =

Since 1.6.4 a badge is private until the member shares it, so links published before the upgrade stop resolving until the member presses Share on their badge board. That is what stops strangers enumerating badge pages by guessing IDs. If you deliberately run an open community and want the old links working again, `wp wb-gamification share grandfather` publishes every existing badge in one pass, and `wp wb-gamification share reset` makes them private again.

== Changelog ==

= 1.7.4 - December 2026 =

* New      - The Gamification page shows a Redemption store card as soon as one reward is active, with the member's balance and past rewards. "Your reward is ready" opens it.
* New      - Members get an email when a reward you hand over yourself is ready.
* New      - Members get an email when a badge with an end date has expired. Both emails start on, each has its own switch in Gamification > Experience > Emails, and a member who turned reward emails off gets neither.
* New      - Gamification > Tools > Export and maintenance has buttons to load demo data and to remove it again.
* Improve  - New BuddyNext sites: the ready-made badges count BuddyNext posts, connections, spaces, reactions and comments; 11 of them could not be earned.
* Improve  - New sites: badges for blog posts say "blog post", and Blog Publisher is earned with 5 blog posts.
* Improve  - Notifications, points, rewards and point type screens use plain words in place of technical terms.
* Improve  - Setup shows an arrow on each plugin that opens, and leaves out the weekly recap where BuddyNext sends its own.
* Improve  - Grey text and status labels are darker, and every field has a name for screen readers.
* Improve  - A visitor who opens a link to the leaderboard sees the top ten members; the page showed three.
* Improve  - The level message names the new level: "You reached a new level: Member".
* Improve  - German, Spanish, French, Italian and Brazilian Portuguese: texts that showed in English, such as the names of earning actions and the reward messages, are translated.
* Improve  - Point type and conversion screens say "Short name" and "Waiting time", and a duplicate badge or point type is refused in plain words.
* Improve  - Every badge condition field and the member search have a name for screen readers.
* Improve  - A member who left the leaderboards is told that only they see their own rank.
* Improve  - The WP-CLI commands that add test members or test pages ask before they start; add --yes in a script.
* Improve  - With BuddyNext, kudos from several members show as one notification: "Maya and 2 others gave you kudos". A kudos you take back no longer counts in it.
* Fix      - A comment an admin unapproves loses the points it earned, and gets them once when it is approved again.
* Fix      - With BuddyNext active, a blog comment approved from moderation is paid once; it was paid again for its copy in the feed.
* Fix      - After redeeming, every other reward in the store shows at once whether the remaining points are enough.
* Fix      - A sold-out reward shows "Out of stock" to visitors too, in place of "Log in to redeem".
* Fix      - The message about too few points for a reward uses your own name for points.
* Fix      - Kudos just sent show in the list without a reload.
* Fix      - "Share Your Year" shares what the member earned with a link to the site; it shared a page where others only saw a login prompt.
* Fix      - The challenge completion rate in Analytics no longer passes 100%.
* Fix      - The suggestion "Try a challenge" ignores a community challenge that is already completed, and a completed one no longer says "Celebrating for 5 months".
* Fix      - The leaderboard no longer shows "Badges: 0" for members without badges.
* Fix      - The Badge Showcase block invites visitors to log in; it showed nothing.
* Fix      - A points multiplier such as 1.25 is accepted.
* Fix      - Awarding points or a badge without choosing a member points to the member field.
* Fix      - The point type short name field checks what you type.
* Fix      - Small grey text is easier to read on Reign with its stock colors.
* Fix      - Badge pictures are visible in dark mode. Inside dark pages they turned white on a white circle.
* Fix      - Earning Guide shows the number of columns you choose. 3 showed five columns and 4 showed six on a wide page, and 1 showed two on a tablet.
* Fix      - The suggestion "Try a challenge" appears only when a challenge is running; otherwise it leads to the ways to earn.
* Fix      - The reward store shows the right stock and the new reward straight after redeeming, and sold-out rewards are not counted as rewards to get.
* Fix      - After redeeming, the points and the number of rewards on the Gamification page behind the store are right too, and a lost connection is said in plain words.
* Fix      - With Kudos or Streaks switched off, they are gone from the Gamification page, the status bar, the year recap, the weekly email and the BuddyPress profile too. They still showed.
* Fix      - A member without points is invited to a running challenge; the message said "0 points so far".
* Fix      - "No kudos given yet" disappears once a member has sent kudos.
* Fix      - The Badge Showcase block counts out of all badges when the locked ones are hidden; a member with 2 badges read "2 / 2".
* Fix      - A refunded reward no longer shows the returned points as newly earned.
* Fix      - The Daily Bonus block says "Best: 1 day".
* Fix      - The documentation names the right shortcodes for the store and the community challenges.
* Fix      - Points history says what happened when points are taken back, such as "Registration cancelled" or "Bookmark removed", in place of "(content removed)" where no content was removed.
* Fix      - The rank arrows BuddyNext and apps show on the weekly and monthly leaderboard stay until the end of the day; they disappeared within five minutes.
* Fix      - The suggestion on the member page follows the member's language at once; it could stay in another language for five minutes.
* Fix      - German: the link on the member page's cards reads "Ansehen", and badges are called "Abzeichen" in more places.
* Fix      - A new week or month starts without rank arrows, so nobody is compared with the week or month before.
* Fix      - The names of the actions offered to AI assistants, and the note on credits bought with points, can be translated.
* Fix      - The How to Earn card on the Gamification page counts the same ways to earn as the list behind it. It also counted switched-off actions and penalties.
* Fix      - A comment sent through the WordPress REST API, as apps do, earns the same points as a comment on the website.
* Fix      - The Level Progress block and the weekly email show all points earned, the number a level is set by. They showed what was left after spending.
* Fix      - Analytics lists awards given by hand on one line instead of two or three.
* Fix      - Adding a conversion starts with two different point types, and the weekly email says "1 day" for a best streak of one day.
* Fix      - The celebration for a level or streak no longer asks the server for an empty picture.
* Security - The license library no longer stores the license holder's name and email, and removes them where an older version stored them.
* Dev      - New email slugs `reward_ready` and `credential_expired`, with the templates `emails/reward-ready.php` and `emails/credential-expired.php`.

= 1.7.3 - December 2026 =

* New      - AI assistants can set up, configure and fill the plugin with demo content for an administrator, through WordPress abilities.
* New      - AI assistants can do for an administrator what the Gamification admin screens do, such as levels, currencies, rewards, submissions, members and webhooks.
* New      - Demo content: sample members, points, badges, levels, kudos and challenges, added and removed with one ability.
* New      - The site admin gets an email when a member redeems a reward that is handed over by hand. It is on by default and can be switched off under Emails.
* Improve  - AI tools get short lists: 10 rows at a time, only the main fields, and the address of the admin screen with the whole list.
* Improve  - The Members screen can be opened with a search, by adding s= to its address.
* Improve  - Abilities are for administrators only.
* Improve  - Every input an AI tool can fill in says what it means.
* Improve  - Points history, toasts and the year recap say what the member did ("Published a blog post"), and the earning guide keeps saying what to do.
* Improve  - The Add-ons page lists the plugins on your site, what you can add, our themes and the Wbcom Collection, and installs a free plugin, the Wbcom Assistant included, in one click.
* Improve  - Every settings screen has the same clear layout, with larger fields and buttons and a menu that fits a phone.
* Fix      - AI tools could not read past the first 100 submissions.
* Fix      - A mistyped role or permission sent to the staff permissions API is refused and changes nothing; it used to take the role's other permissions away.
* Fix      - Challenges and point multipliers for an unknown action, or that end before they start, are refused instead of saved.
* Fix      - Editing a multiplier keeps the start, end and condition it was given over the API.
* Fix      - A badge closing date that is not a date is refused, not saved as an empty one.
* Fix      - Updating a rule, a currency or a conversion through the REST API keeps the fields you leave out. A paused rule was switched on again.
* Fix      - Setting one role's staff permissions through the REST API leaves the other roles as they are, and a rule can be created paused.
* Fix      - A badge given for a past day expires counting from that day.
* Fix      - Joining a course or a group no longer earns the "Activate a membership" points. Only plans and subscriptions do.
* Fix      - Four descriptions on How to earn no longer carry notes meant for developers.
* Fix      - How to earn says only what earns points, without notes about farming, spam or trust level codes.
* Fix      - Points are no longer recorded again for a member who has just been deleted.
* Fix      - Text in WB Gamification blocks and shortcodes is printed exactly as it was typed.
* Fix      - A name, title or note with a < in it, such as "5 < 6", is shown as typed in apps, pop-up messages and email subjects.
* Fix      - Updating the plugin on a busy site no longer writes "Duplicate key name" errors to the debug log.
* Fix      - A challenge without dates shows no dates on the Challenges screen, and editing it no longer fills in today and a week from now.
* Fix      - Refunding a reward gives back exactly the points that were paid, to the balance they came from, even while a points multiplier runs or after the reward was changed or deleted.
* Fix      - The Redemption Store compares each reward with the balance in its own currency, shows a balance for every currency its rewards use, and keeps it right after a second redeem.
* Fix      - The points pop-up keeps currencies apart: "+1,000 Coins, +30 Points", not one sum.
* Fix      - Two refunds of the same reward at the same moment pay the points back once.
* Fix      - Points an administrator gives by hand, or with the WP-CLI command, and points from an import are no longer raised by a multiplier.
* Fix      - Running the same import again no longer adds the points a second time, and imported points keep their point type.
* Fix      - The WP-CLI command points award gives the number typed, whatever name is sent with --action, and keeps the message as the note.
* Fix      - Emptying a date of a community challenge gives it the default dates. Without dates it counted nothing.
* Fix      - A badge given for a past day that would already have expired is refused with the reason.
* Fix      - A new signing secret sent for an existing webhook is saved, and one that is too short is refused.
* Fix      - Resetting progress also removes the demo challenges.
* Fix      - Kudos moderation shows who sent a kudos in another member's name.
* Fix      - After redeeming a reward without a code, the message mentions email only when the redemption email is on. Otherwise it says the site team will arrange the reward.
* Fix      - Members in the demo have a picture.
* Fix      - The email about a reward to hand over opens the list of redemptions, and rewards still waiting are at the top of it.
* Fix      - A custom reward is described as one you hand over and mark as fulfilled yourself.
* Fix      - Emails fit the width of a phone.
* Security - On a multisite network, a site admin can leave only members of that site out of leaderboards.
* Dev      - A manifest can name its finished action with `done_label`; `wb_gam_get_action_label( $id, true )` returns it.

= 1.7.2 - December 2026 =

A member's balance can no longer be lowered by pruning, times follow where each member is, and background work is lighter.

* New      - A Live / Not live switch: new installs stay closed to members until you launch, while administrators test everything. Existing sites stay Live.
* New      - One ability per action for badges, API keys, visibility and action settings, so AI tools can run each of them.
* New      - Each member can choose the time zone their times are shown in (Profile, Show times in); the default stays your site's time zone.
* New      - Weekly jobs (recap email, nudge, leagues, expiry and retention checks) run at your site's local time, and `wb_gam_weekly_job_slot` moves any of them.
* New      - REST and webhook dates also come as an ISO 8601 field ending in Z (for example `created_at_iso`).
* Improve  - A member's balance is kept apart from the points history, so pruning old history never lowers it or refuses a redemption.
* Improve  - History pruning is off by default, and when you turn it on it keeps records that still count toward a badge or a once-only reward.
* Improve  - A retention setting saved as exactly 6 months by an older settings form is reset once to keep everything; any other value is kept.
* Improve  - Admin lists turn into labelled cards on phones and tablets instead of being cut off, with even button and field sizes, and the side menu closes behind a Menu button.
* Improve  - Admin screens share one header, one button style, one accent colour, one table style and one place for Save.
* Improve  - Every background job now runs in one Action Scheduler group.
* Improve  - Challenge windows, the privacy export and badge images use your site's calendar; everything else follows the viewer's time zone.
* Fix      - Levels and the all-time board now count members whose older history had already been pruned.
* Fix      - Two spends by the same member at the same moment can no longer deadlock or be refused wrongly.
* Fix      - AI tools could not run several abilities, including deleting a challenge, which now uses DELETE.
* Fix      - Member profile and badge share pages now identify as your Hub page to page builders, themes and SEO plugins, and keep their own title and address.
* Fix      - Deleting the plugin removes its queued background jobs.
* Fix      - Importing settings keeps your own Hub page, and a yearly recap asked for without a year answers for last year.
* Fix      - A browser app on another site can send the API key header.
* Fix      - Deactivating the plugin no longer cancels queued points, webhooks or emails.
* Fix      - Upgrading no longer starts weekly emails or leagues on sites that never had them, and never doubles or skips the week it lands in.
* Security - API keys can only call this plugin's routes, are read from the `X-WB-Gam-Key` header only.
* Security - The settings export no longer includes your licence key, and an import never overwrites it or other site-only records.
* Security - Importing events needs the "award points manually" capability, and event metadata sent over REST can no longer set its own point value.
* Dev      - New filters `wb_gam_display_timezone`, `wb_gam_weekly_job_slot` and `wb_gam_allow_query_api_key` (returns true to accept the old `?api_key=` URL form).

= 1.7.1 - December 2026 =

Privacy that holds everywhere, one meaning for exclusion, and a fixed first hour on any permalink setting or theme.

* New      - Abilities for every member and owner action (read standing, award, deduct, badges, challenges, actions), so AI tools on WordPress can use the plugin through its own permission checks.
* New      - Streaks show a rank column, a per-member history of admin changes and use your site's time zone.
* New      - The Hub tells an excluded member their points are not recorded, instead of showing an earn nudge.
* New      - Leagues form this week's groups as soon as the module is switched on.
* Improve  - BuddyPress notifications now arrive for badges, level-ups, challenges, kudos and streak milestones, each as a full sentence with its own filter on the Notifications screen.
* Improve  - "Show my level and points" off now hides them everywhere: profiles, the Hub, blocks, the BuddyPress directory, REST, GraphQL and profile share previews.
* Improve  - Excluding a member means the same thing on every screen: off every leaderboard and count, and no awards from bulk awards, badges, login bonuses or approved submissions.
* Improve  - Member-facing text uses your site's own name for points.
* Improve  - Hand awards and deductions keep their note in the member's points history, and both are limited to 10,000 per member.
* Improve  - The setup review lists the daily login bonus and the real badge count.
* Improve  - The Hub guest card offers Sign up when registration is open.
* Improve  - Submissions refuse exact duplicates, explain refused approvals and can delete unpaid ones.
* Improve  - Multipliers explain how they stack and show Condition only when a rule has one.
* Improve  - Admin forms show a refused field's reason next to it, and destructive actions such as Revoke ask first.
* Improve  - Muted admin text passes WCAG AA contrast, and an invalid amount is announced as invalid to screen readers.
* Improve  - Toast counts for badges and challenges use a proper plural in every language.
* Fix      - A repeat kudos to the same member no longer uses up one of the day's points-earning kudos.
* Fix      - The first-points welcome toast names the badges earned with it.
* Fix      - The admin, member search and profile pages work on Plain permalinks.
* Fix      - Profile and badge-share pages use the theme's own header and footer on block themes.
* Fix      - A comment approved from moderation now counts toward comment badges and challenges, once.
* Fix      - The leaderboard member count follows opt-outs and suspensions at once, and Access exclusions refresh the boards.
* Fix      - Switching a module on from the Modules screen runs everything switching it on should.
* Fix      - Rank automation never grants a role that can manage the site, its people or the plugin's staff tools.
* Fix      - Resetting points covers every point type and records the reset even at a zero balance.
* Fix      - Revoking a spend no longer adds its amount to earned, and the convert preview shows what a conversion really gives.
* Fix      - A badge's closing date is kept on save and shown in the site time zone.
* Fix      - Deleting a Jetonomy poll or its topic takes its voters' points back.
* Fix      - The first API key shows at once, deleting the last row shows the empty state, and row actions remove their row in place.
* Fix      - The Setup test toast is a preview and awards nothing.
* Security - REST argument limits are enforced on every route, and a hidden member's standing is never returned to another viewer.
* Dev      - New actions: wb_gam_module_toggled. New filters: wb_gam_nudge_close_gap, wb_gam_hub_excluded_notice.
* Dev      - One shared REST URL helper and field-error helper for admin scripts, and one counts_as helper in the action registry.

= 1.7.0 - November 2026 =

Setup, the admin and the toasts rebuilt around the plugins on your site.

* New      - Setup starts from the plugins on your site: choose which to reward, how generous (Relaxed, Balanced, Competitive), see levels, badges and the leaderboard, then launch; nothing is saved before Launch.
* New      - One admin menu in six groups (Overview, Earning, Rewards, Members, Experience, Tools), the same in the WordPress menu and on every plugin screen.
* New      - The Earning screen lists every action by plugin with search and filters; each change saves on its own, shows "Saved" and can be undone for 10 seconds.
* New      - The Overview shows four numbers for 30 days, a "Finish setting up" checklist that follows your site, and hand awards apart from what members earned.
* New      - Awards that land together show as one summary toast; a level-up shows alone first. With BuddyNext 1.3.0 (the build that supports toast counts and icons) the summary counts up and carries the badge's picture; on an older build or without BuddyNext it shows the final number as text.
* New      - Forum topics and replies from Jetonomy earn points you control, with limits that stop farming (topics 5 a day, replies 20 a day and 30 seconds apart).
* Improve  - Toasts use your site's font and accent colour, are one width everywhere and never show more than two at once (one on phones).
* Improve  - Every toast closes by itself (4 seconds, or 8 with a button), closes on Escape and waits while a popup is open or you are typing.
* Improve  - A big badge collection shows 12 badges per tab with "Show all"; the header counts the whole collection.
* Improve  - Limits read in words ("20 a day, 30s apart") and an empty limit means no limit.
* Improve  - German, Spanish, French, Italian and Brazilian Portuguese cover every string in the plugin and the script translation files are rebuilt so every translated script loads them; the Integrations tab (a bundled library) stays English, and a toast reads in the member's language when the site has that language pack.
* Improve  - Date formats in the streak heatmap and the redemption log follow the site's language and date settings.
* Fix      - Saving the Points settings could switch every earning action off when a save did not carry each action's checkbox.
* Fix      - With Jetonomy and no BuddyNext, points toasts on forum pages showed "[object Object]".
* Fix      - A fresh install with several plugins activated together could log "Duplicate column" or "Duplicate key name" database errors.
* Fix      - Accent buttons inside BuddyNext (Send Kudos, the daily bonus, Share Your Year) now meet text contrast, and the gold #1 badge is readable in dark mode.
* Fix      - Streak and challenge bonus points now appear in the toast, so it agrees with the points history.
* Fix      - Spacing was missing on several admin screens.
* Fix      - The release zip compresses every file, so upload firewalls no longer reject it.
* Fix      - A suspended or excluded member no longer earns points from kudos, streak bonuses or challenge bonuses.
* Fix      - Sharing a post or voting in a poll over and over no longer pays again each time: each pays once, and unsharing or removing the vote takes it back.
* Fix      - Deleting a post now takes back the points its comments and reactions earned.
* Fix      - A private space's leaderboard total, rows and rank could show another viewer's answer for a few minutes.
* Fix      - A toast with a button now shows its whole title, with the button under the text.
* Fix      - A credential badge that expired can be earned again.
* Fix      - Your own leaderboard rank and the doctor check now follow the same exclusions as the board (opt-outs, excluded roles, suspended members).
* Fix      - The Overview points total and Awarded by hand update straight away after you award, deduct or revoke points, and small hand awards are counted.
* Fix      - Filtered Earning rows and the Undo button after a failed save now hide as they should, and every Earning change keeps its own 10 second Undo.
* Fix      - Finishing Setup no longer sends you back to the first step, and a blank or out of range amount is reported next to the field instead of Launch doing nothing.
* Fix      - The Wbcom Family heading and its subtitle have the standard gap.
* Fix      - Badge Showcase no longer emits notices for a badge without an id, counts a badge returned twice once, and keeps the All, Earned and Locked tabs when nothing is earned yet.
* Fix      - Hover and press text on Send Kudos, Share Your Year and the other accent buttons stays at least 4.5:1 on Reign, Twenty Twenty-Five, BuddyX and BuddyX Pro, and the accent buttons keep their own fill and label colour where a theme restyles buttons.
* Fix      - Owner Card background and Accent colours stay readable on every block in the light and the dark theme, including a dark card on a light theme, Year Recap, the Leaderboard medals, the User Status Bar and keyboard focus rings.
* Fix      - Toasts, notifications, emails and activity posts read in the recipient's language, not the language of the admin or cron that triggered them.
* Fix      - Hub nudges, cohort tier names, the starter badge and level library and the API key placeholders are now translatable.
* Fix      - Block editor panels, controls and labels now appear in the site's language: the script translation files are keyed to the shipped block scripts.
* Fix      - Toast counts and point names read in the recipient's language, and a renamed point type keeps the owner's wording.
* Fix      - Badge icons on a dark owner Card background now sit on a pale disc, and the hub icon discs draw their glyph in the card-derived accent text, so icon art keeps 3:1 contrast.
* Fix      - The em-dash character is gone from the plugin description, block descriptions, emails, admin text and every translation.
* Fix      - Keyboard focus rings are visible on every block and the hub on any card colour, checked on Reign, Twenty Twenty-Five, BuddyX and BuddyX Pro, including Year Recap, the Hub sign-in button and Give Kudos.
* Fix      - Member names and links inside a block with an owner card colour use the card's text colour, so they stay readable on BuddyX dark.
* Fix      - The folded award toast joins its phrases ("and a new badge") in the member's own language, and the count-up no longer flashes a negative number.
* Fix      - The streak flame, Overview rank numbers and the Earning Undo button meet contrast minimums.
* Fix      - A reload or navigation after an award, including one with a level-up, no longer loses the reward toast: a toast counts as delivered only once it has appeared, so a page that closes first leaves it for the next page.
* Fix      - A negative or single point amount in the toasts REST fallback reads "-2 Points" or "+1 Point" instead of "+-2 Points" or "+1 Points".
* Fix      - A reward toast held behind a level-up card is no longer lost if the page reloads before it shows, the acknowledgement refuses another member's row, and the count-up reads "+1 Point".
* Fix      - Keyboard focus rings and the accent buttons (Send Kudos and the others) keep their own colours on BuddyX and BuddyX Pro, where the theme forces its own outline and button styles.
* Fix      - Text fields, message boxes and dropdowns in the blocks keep the card's own text, fill and border colours on BuddyX and BuddyX Pro, so typed text stays readable on dark cards.
* Dev      - bin/check-i18n.sh stops the build on a string missing from the .pot, a broken placeholder or a stale translation file, and warns when a language is under 95% translated.
* Dev      - New POST /members/me/toasts/ack route; queued toast payloads carry _ack beside _id.
* Dev      - bin/build-i18n-json.sh builds the script translation files keyed to the shipped script paths (run it after any .po or JS change), and bin/check-no-emdash.sh stops the build on an em-dash in shipped source.
* Dev      - New filter wb_gam_leaderboard_exclusion_sql adds your own rule for who appears on every leaderboard and rank.
* Dev      - New filter wb_gam_badge_showcase_page_size sets how many badges show before "Show all" (0 shows all).
* Dev      - POST /actions/{id}/overrides now also takes points and point_type, accepts any registered action id, and DELETE restores the whole row.
* Dev      - The wb_gamification_setup_wizard_started and _completed actions now pass 'launch' or 'skip' instead of a template slug.
* Compat   - Aligned with BuddyNext 1.3.0 (the build with toast count and icon support; suspended members stay off the leaderboard) and Jetonomy 2.1.0.

= 1.6.8 - November 2026 =

Fair earning across every integration: removed content takes its points back, nobody earns from their own content, and the plugin now speaks five languages.

* New      - German, French, Spanish, Italian and Brazilian Portuguese translations, including every block's settings in the editor.
* New      - Tutor LMS integration: complete a course or lesson, pass a quiz, enrol, review a course and ask a question.
* New      - LearnDash adds enrol, assignment upload and group completion; LifterLMS adds enrol and membership, and its course, lesson and quiz awards now fire.
* New      - Setup wizard: a BuddyPress Community starter template.
* New      - Members choose on their profile whether their rank shows, whether they appear on leaderboards and how they hear about awards.
* New      - Settings > Points: a Members can submit tick per action; Submit Achievement lists only the actions you opened.
* New      - Shortcode `[wb_gam_daily_bonus]`, and a Copy button on shared badge links.
* Improve  - Course, lesson, quiz and similar awards pay once per member per item, however often it is retaken.
* Improve  - Block design settings now apply on the page: spacing, border, shadow, colours, Hide on device and Show progress bar.
* Improve  - Every block meets WCAG AA contrast in light and dark mode, including accent-coloured text and buttons.
* Improve  - Email buttons open the Gamification Hub on the matching panel.
* Improve  - Activity cards show as one compact card on BuddyPress, BuddyBoss and BuddyNext.
* Improve  - Members with equal points share a rank on the Leaderboard, Top Members and Cohort Rank blocks.
* Improve  - Eleven built-in actions that rewarded behaviour owners did not want to pay for were removed; past awards keep their names in history and reports.
* Improve  - Badges that need a plugin the site does not run, such as BuddyPress badges on a site without BuddyPress, are hidden from members, and the Badge Library marks them Not earnable here.
* Fix      - Deleting, trashing, rejecting or refunding content takes back the points it earned, and restoring it pays them back once.
* Fix      - Acting on your own content (comments, votes, bookmarks, reactions, reviews) no longer earns points.
* Fix      - Content created before this update, or copied by BuddyNext or WPMediaVerse, is never paid a second time.
* Fix      - Reviews and comments held for moderation pay when they are approved, not when they are submitted.
* Fix      - WooCommerce: free and unpaid orders no longer pay or use up the first-purchase award, and a refund takes back what that order paid.
* Fix      - A Learnomy quiz pays once per member, and deleting a group takes back its cover-photo award.
* Fix      - Reactions pay the amount you set instead of a forced minimum of 5.
* Fix      - Year Recap names a year with no points and leaves removed content out of its totals.
* Fix      - Redemption Store rewards save the status, quantity and limit you set.
* Fix      - Import waits for a run already going in another tab instead of starting a second one.
* Fix      - Private profiles hide their rank in the members directory, and an unknown and a private profile answer the same way.
* Fix      - Reward toasts wait while a dialog is open, and the moment card no longer blocks the page.
* Fix      - A block's own Card background and Accent stay readable in dark mode on Reign, BuddyX and BuddyX Pro, and list rows stay visible on their card.
* Fix      - Every Gamification admin screen works in a translated admin, and messages from the server show in the admin's own language.
* Fix      - Community challenges updated through the REST API keep their reward and action, and one created without dates runs for 14 days instead of never counting.
* Fix      - Webhooks keep the active setting you choose, editing one no longer turns it back on, and a refused address says why.
* Fix      - Rank, points and badges show in the BuddyBoss members directory, once per member, without extra queries.
* Fix      - The currency you pick for an action in Settings > Points is the one its awards land in, including actions whose id has capitals, slashes or dots; saving the tab no longer switches those actions off.
* Fix      - Deleting a point type clears the currency choice of every action that used it.
* Fix      - Each balance shows its own point type's icon in the members directory, the profile, the leaderboard, the status bar and the Member Points block.
* Fix      - The leaderboard block's Your rank line uses the block's point type instead of the primary one.
* Fix      - The rank line sits centred under the name in the BuddyBoss member grid on phones.
* Fix      - If you saved Settings > Points on 1.6.8 and have actions from other plugins whose id has capitals, slashes or dots, re-check those actions there: the old save could switch them off.
* Security - Webhook URLs that point at the server itself or a private network address are refused, and deliveries use WordPress's safe request so they cannot reach internal services.
* Security - Update packages are checked against their release signature before WordPress installs them, and licence and update checks use the Wbcom update server with automatic fallback.
* Dev      - New REST routes `GET|POST /members/{id}/preferences` and `GET /issuer` (OpenBadges 3.0 issuer profile).
* Dev      - New action `wb_gam_render_member_prefs` prints a member's choices form; new filter `wb_gam_profile_publicly_visible`.

= 1.6.7 - October 2026 =

Automatic updates work again.

* Fix      - Sites are offered WB Gamification updates in Dashboard > Updates again. The update checker was looking for the licence key under a different name than the one the plugin saves.

= 1.6.6 - October 2026 =

Calmer reward toasts, fair membership and review payouts, and lighter background work on busy sites.

* Improve  - Four or more waiting toasts arrive as one summary with the points total, the badges earned and a See my progress link.
* Improve  - On phones, toasts show one at a time in order instead of stacking over the page, in BuddyNext's toast stack too.
* Improve  - Each toast shows once per member, whichever page or channel delivers it first.
* Improve  - Logged-out visitors no longer poll the server every 15 seconds; only pages with a live leaderboard keep it.
* Improve  - Background schedule checks run on cron, admin and WP-CLI requests instead of on every page load.
* Fix      - WP Sell Services: a review held for moderation now pays the buyer when a moderator approves it, once per review.
* Fix      - "Activate a membership" pays once per member per plan instead of again on every renewal or plan switch.
* Fix      - Points reasons the plugin awards itself, such as the daily login bonus, level-ups and expired points, are now translatable.
* Fix      - The toast corner chosen in Settings > Realtime is now applied; every site showed toasts at the bottom center.
* Fix      - The Year Recap block shows the member's year instead of always showing its empty message, with its own styling and readable action names.
* Fix      - Award Points confirms the award after saving, and Recent Manual Awards shows each award's own note instead of the member's latest one.
* Fix      - Creating the first challenge on a new site no longer shows a critical error after saving it.
* Dev      - New filter `wb_gam_hold_toasts` holds a member's toasts on screens such as sign-up, onboarding or checkout without losing them.
* Dev      - New filter `wb_gam_membership_level_earns` lets a membership source exclude its free levels from the activation award.
* Dev      - `wb_gam_action_label` now runs for every action id, so a site can rename any points reason.
* Compat   - Pairs with BuddyNext 1.2.4 and BuddyNext Pro 1.2.4, which hold toasts on their entry and checkout screens and exclude free plans from the membership award.

= 1.6.5 - September 2026 =

Migrate from myCred, GamiPress or BadgeOS at any community size, browse the full leaderboard, and delegate Levels and Submissions to staff without full admin access.

* New      - Migrate points, badges and ranks from myCred, GamiPress or BadgeOS at any size. Imports now run in the background with a progress bar, resume after an interruption, reconcile against the source, and can be undone. Settings > Import.
* New      - Browse a leaderboard past the top 100. `GET /leaderboard` takes a cursor and returns the total member count, so an app or template can page the whole board.
* New      - WP Sell Services integration: completing an order pays the seller, a published review pays the buyer.
* New      - Levels has its own admin page (Gamification > Levels) so a staff member can edit it without full administrator access; Submissions opens the same way.
* New      - One shared popup family for every notification (toast, card, banner, dialog, drawer, menu), matching a community theme's own colours when it provides them.
* Improve  - The Gamification submenu follows the order an owner works through it - set up, configure, monitor, moderate, develop - instead of load order.
* Improve  - Action labels read as what a member did ("Create a post") instead of a mix of event-style names; bbPress actions get their own Forums group.
* Improve  - The weekly leaderboard nudge no longer runs its background job when nothing can deliver it (no BuddyPress, email off, no listener).
* Improve  - Six admin tables scroll inside their card on a phone instead of pushing past the screen; Analytics, Kudos Moderation and Members show why a list is empty and what to do next.
* Fix      - A leaderboard's member total could disagree with its own page walk by a member or two right after the board refreshed. Both now read the same data.
* Dev      - `wb_gam_import_timeout_ms` is removed (imports have no fixed timeout); `wb_gam_import_page_size` controls rows per background page.

= 1.6.4 - July 2026 =

Stability, privacy and scale release. Contains a fix for a bug that could delete other plugins' queued background jobs, including WooCommerce orders and subscription renewals, and closes three ways an anonymous visitor could read members' private data. Upgrading is strongly recommended for every site.

Please read before upgrading: badges are now private until a member shares them. Every existing badge starts private, so a badge share link or credential link a member has already posted somewhere will stop working until they press Share again. If you deliberately ran an open community and would rather not break those links, `wp wb-gamification share grandfather` publishes them all in one command.

* New      - Weekly cap is now settable per action in Settings > Points. The limit was already enforced, but there was no field to set it.
* New      - A badge can now require more than one condition. Build a rule from any of eight condition types (points, points in a period, action count, level reached, badge earned, streak, tenure, admin awarded) and require all of them or any of them.
* New      - The four tenure badges and the three site-first badges are now ordinary editable rules. They were awarded by hardcoded engines and the library told you they were manual, so the only way to change what "2-Year Member" meant was to edit PHP.
* New      - When you save a badge rule you can choose to award it to members who already qualify. It is off by default: leave it off and the badge is earned from now on.
* New      - Kudos Moderation can be filtered by giver, by receiver, and by date range, and kudo-trading pairs are now detected across the whole table rather than only the page you are looking at.
* New      - Members decide which of their badges are public. Every earned badge on your own badge board has a Share button, and a badge you have not shared is not visible to anyone else.
* New      - Settings > Modules has a Background features section: the weekly recap email, leaderboard nudges, status retention, community challenges, tenure badges, site-first badges, badge sharing and cohort leagues can each be switched off. Seven of the eight were already enforced in code and had no screen to set them.
* New      - Webhooks can subscribe to the redemption event. The engine fired it and the API accepted it, but the page never rendered a checkbox for it.
* New      - `wp wb-gamification share grandfather` publishes every existing badge in one pass, for owners who deliberately ran an open community, and `wp wb-gamification share reset` makes them private again.
* Improve  - Points, badges, levels, and the Hub follow the active theme's colours in both light and dark mode on BuddyX, BuddyX Pro, and Reign.
* Improve  - Awarding points costs fewer database queries. A badge is only evaluated when something that could actually change its answer has happened, so a "publish 10 posts" badge no longer runs a count every time a member reacts to a comment.
* Improve  - The Daily Points Trend chart on Analytics has an axis, labels and a baseline, and a quiet day is now visible instead of rounding away to nothing.
* Improve  - Empty blocks tell a logged-out visitor how to log in instead of only telling them to.
* Improve  - A member who leaves a page open overnight can still give kudos, redeem a reward or submit an achievement. The security token in the page expires after about a day; it is now refreshed and the action retried once, instead of failing with an error that retrying could not fix.
* Improve  - Awarding points costs fewer queries on sites with tiered badges. Bronze at 5 comments, Silver at 25 and Gold at 100 each asked the database the same question about the same member on every award; they now ask once.
* Improve  - Point decay no longer aggregates every member on the site in order to decay a few hundred of them.
* Improve  - Kudos Moderation's abuse detection is indexed. It scanned every kudos ever given on the site each time a moderator opened the page.
* Improve  - Community challenges and webhook subscriptions are no longer re-read from the database on every single points award.
* Fix      - Deleting a member left all of their gamification data behind for ever: their points, streaks, badges, cohort rows and queued notifications stayed in the database. Those rows also broke the Analytics dashboard, which could report figures such as "6822% streak health" because it counted rows belonging to members who no longer existed. Deleting a member now removes their data, the dashboard is correct on sites that already have orphaned rows, and `wp wb-gamification member purge-orphans` cleans up the rows an earlier version left behind.
* Fix      - Failed webhook deliveries were never retried. The retry looked up a column that does not exist, the database refused the query, and the job quietly did nothing. Retries now fire, and a subscription you have switched off is still respected.
* Fix      - The leaderboard could show two different point totals for the same member on the same page: the board row and the "your standing" strip below it read from different places. They now agree.
* Fix      - Challenges opened and closed on the site's clock on the page but on the database's clock in the engine that awards progress. On a site ahead of UTC a challenge could appear open and award nothing for hours; on a site behind UTC it kept awarding after it had visibly closed.
* Fix      - The Daily Points Trend chart drew an empty column for days that had points on any site not set to UTC.
* Fix      - The user status bar rendered on top of the theme's header. It now measures whatever is actually at the top of the page, at any screen size.
* Fix      - Revoking kudos took back the points but still congratulated the receiver with a "you got kudos" notification for a kudos that no longer existed.
* Fix      - The welcome notice could not be dismissed. Clicking its X hid it for one page view and it returned on the next, on every plugin page, until you ran the setup wizard. There is now a "No thanks" that means it.
* Fix      - The redemption confirmation was announced to screen readers as a modal while trapping nothing, and pressing Redeem never moved keyboard focus into it. It is a real dialog now: focus moves in, Escape closes it, and focus returns to the button you pressed.
* Fix      - Level-up and streak celebrations were announced as modal dialogs a member could not escape. They are announcements, and they are announced as such.
* Fix      - Granting a staff role the "manage rules" or "view analytics" capability had no effect on the actions and recap endpoints, which still demanded full administrator rights.
* Fix      - Importing from GamiPress reported success and imported nothing on sites running a version older than 6.9.4, where its points are stored differently. The import now reads whichever shape the site actually has.
* Fix      - A reward with limited stock became unlimited the moment it sold out, and could then be redeemed without limit. Stock now has three distinct states: empty means unlimited, 0 means sold out, and any positive number is the quantity remaining. Rewards you currently run with a stock of 0 stay unlimited; they are migrated on upgrade.
* Fix      - The per-member kudos cooldown was never applied on sites in a timezone behind UTC, so members could send kudos to the same person repeatedly. The cooldown is now enforced in every timezone.
* Fix      - The weekly digest's "this week" window was offset by the site's timezone, so the email could omit recent activity or include activity from the previous week. It now covers the correct seven days on any site.
* Fix      - The weekly digest was also sent to the wrong people for the same reason: the query that selects recipients used the database clock instead of the site's, so members active near the edge of the window were dropped from the send.
* Fix      - Challenges opened and closed on the database's clock rather than the site's. On a site ahead of UTC, a challenge scheduled to start at 09:00 stayed shut for hours and members could not join one that was already running; one due to close at midnight kept accepting entries. Start and end times now mean what the clock on the wall says, on the page and in the engine that awards the progress.
* Fix      - The community-challenge countdown showed the wrong time remaining, and could read "ended" hours before the challenge actually closed.
* Fix      - Two kudos sent to the same member at the same instant could both bypass the cooldown and record twice. Only one is now recorded.
* Fix      - Toasts set to a top position rendered behind the theme's header. They now sit below it, and below any other bar pinned to the top of the page.
* Fix      - Leaderboards now serve from their snapshot table instead of aggregating the full points ledger on every view. The snapshot was disabled by every points award, and a timezone mismatch emptied it at the end of each rebuild on sites ahead of UTC, so leaderboard views fell back to a full-table query.
* Fix      - The all-time leaderboard reads the materialised member totals rather than summing the whole ledger.
* Fix      - Members no longer receive duplicate weekly emails. An overdue cron re-fire could start a second send while the first was still queued.
* Fix      - Notification queue is bounded per member and no longer replays a backlog of stale toasts on every page load.
* Fix      - Weekly digest, cohort assignment, and status-retention jobs now process members in batches instead of attempting the whole site in a single run.
* Fix      - Personal-data export is paginated, so an export for a member with a long history no longer exhausts memory.
* Fix      - Award Points now uses a searchable member picker instead of rendering every member on the site into a dropdown.
* Fix      - Added database indexes for badge, kudos, submission, redemption, and member-intelligence queries that previously scanned the full table.
* Fix      - Badge rarity is cached, so public badge pages no longer aggregate the badge table on every request.
* Fix      - Setup wizard's Coaching Platform and Nonprofit templates no longer seed actions that cannot fire; the wizard now refuses to save an action it does not recognise.
* Fix      - Licence assets no longer 404 on hosts where the plugin directory is a symlink or the document root does not prefix-match the plugin path.
* Fix      - Blocks stopped working on themes that navigate without a full page reload. It was worse than nothing on the two forms: pressing Give kudos or Submit achievement made the browser submit the old way and navigate the member off the page, with what they wrote in the address bar.
* Fix      - A member's own profile visibility toggle, the control that decides whether strangers can see their profile, did nothing at all on those themes.
* Fix      - A leaderboard that arrived through a client-side navigation showed its figures once and then never updated again.
* Fix      - The redemption confirmation panel sat on top of the Redeem button and swallowed the click, so the button could not be pressed.
* Fix      - Deactivating the plugin left a recurring badge job and a half-finished retention job scheduled for ever, firing on a site where the plugin was switched off.
* Fix      - Uninstalling now removes everything the plugin created: roughly fifty options including the stored licence key, scheduled jobs in all seven of the plugin's job groups rather than only one, and every one of its user meta keys.
* Fix      - Scheduling the plugin's background jobs no longer trips WordPress's "translation loading was triggered too early" notice.
* Fix      - Confirm and Cancel in the admin's confirmation dialogs were always in English on a translated site, including the dialog that permanently deletes all member progress.
* Fix      - Save, Confirm reset and Cancel on the Streaks page were always in English on a translated site.
* Fix      - `wp wb-gamification scale teardown` deleted real members whose user ID happened to be 1,000,000 or above. It now removes only the members it created, and reports any real accounts it found in that range instead of touching them.
* Security - Anyone could read any member's challenge progress. The public challenges endpoint took a member id and returned that member's progress for it, with nothing checked, so a visitor with no account could walk through the ids and collect it, including for members who had switched their public profile off.
* Security - Anyone could read any member's badges. The badge share card, the OpenBadges credential and the public badge page were each addressed by a badge id and a member id, both of which are guessable, so a visitor could enumerate them and, for a credential badge, have the site issue a signed verifiable credential about a person who had never shared it. Badges are now private until the member shares them.
* Security - Unpublished community challenges could be fetched by id, so the titles of drafts and retired challenges were readable by anyone, even though the list they belong to already hid them.
* Security - A member exercising their right to erasure was not fully erased. The eraser removed data from the tables it knew about, and it did not know about six of them, including queued notifications, cohort membership and redemptions. The personal-data export omitted a member's kudos, cohort history, redemptions and challenge log. Both now cover every table that holds a member's data, and cannot fall behind when a new one is added.
* Security - The Action Scheduler cleanup no longer deletes other plugins' queued work. It previously removed every pending Action Scheduler job older than the retention window, with no ownership check, which could destroy WooCommerce orders and subscription renewals on any site. Cleanup is now fenced to this plugin's own jobs, and queued work is never aged out as routine housekeeping.
* Security - Six of a member's stored settings survived a GDPR erasure, were missing from the data export, and were left behind by uninstall. One of them is a staff member's written note about that person.
* Dev      - Staff permissions can be read and set over REST at `GET|PUT /wb-gamification/v1/settings/capabilities` (administrator only).
* Dev      - New filter `wb_gam_empty_state_{block}` to change what a block says when it has nothing to show.
* Dev      - `wp wb-gamification scale benchmark` now covers the badge, notification, and streak read paths, and a green run against a seeded dataset is required before a release can be packaged.
* Dev      - A member publishes or withdraws their own badge over REST at `POST|DELETE /wb-gamification/v1/badges/{badge_id}/share`. There is deliberately no member id in that route: nobody can publish somebody else's badge.
* Dev      - New actions `wb_gam_badge_shared` and `wb_gam_badge_unshared` fire when a member publishes or withdraws a badge.
* Dev      - `wb_gam_user_badges` gains a `shared_at` column, added on upgrade.
* Dev      - `wp wb-gamification scale benchmark` also counts the database queries one points award costs and fails if that number climbs. Every other budget it checks is a timing budget, and a badge asking the same question twenty times is twenty fast queries that no timing budget can see.

= 1.6.3 - July 2026 =

* New      - Learnomy integration: members earn points when they pass a Learnomy quiz, and an Achievements link is added to the account page.
* New      - Eventonomy integration: members earn points for reserving a place at an event, submitting an event, completing a ticket order, attending an event, and following an organizer.
* Improve  - Award-skip toasts are silent to members by default for every skip reason (cooldown, daily cap, weekly cap); the award is skipped without a "you earned nothing" notice. Use the wb_gam_award_skip_toast_reasons filter to opt specific reasons back in.
* Fix      - Frontend blocks, interactive surfaces (Hub, leaderboard, toasts, celebrations), and the block editor now display in the active site language; several strings previously always rendered in English. Ships German (de_DE) translations.
* Fix      - Badge award-window start and end columns are writable and can be cleared back to empty.
* Fix      - Reward toast and celebration overlay are readable in dark mode.
* Dev      - Documented the manifest scan-timing constraint for third-party integrations: a wb-gamification.php manifest cannot gate its returned array on function_exists() for a plugin that defines its API inside its own plugins_loaded callback (FluentCRM, for example), or the file returns no triggers; added a late-registration example under examples/.

= 1.6.2 - July 2026 =

Migrate members from GamiPress, myCred, and BadgeOS, moderate kudos and streaks, and delegate management to trusted staff.

* New      - Import screen migrates existing points, achievements/badges, and ranks/levels from GamiPress, myCred, and BadgeOS, with source detection, a preview, and reconciliation against each plugin's own balances. The same import runs from WP-CLI.
* New      - Kudos moderation admin page to review and revoke kudos, backed by a REST endpoint.
* New      - Streaks moderation admin page and write API to adjust member streaks, backed by a REST endpoint.
* New      - Staff delegation: grant trusted members the new wb_gam_manage_members capability to manage gamification without a full administrator role.
* New      - Optional deactivation feedback survey.
* Improve  - The BuddyNext "Profile completed" award follows the Profile Strength checklist members actually see, so it fires exactly when their widget reads "All set" (pairs with BuddyNext 1.0.5; dormant on older BuddyNext).
* Improve  - Leaderboard trend arrows now reflect real rank movement by retaining each member's previous rank between refreshes.
* Improve  - Overlays respect the prefers-reduced-motion setting and move focus on open for better keyboard and screen-reader accessibility.
* Improve  - Network requests now time out cleanly instead of hanging, using an AbortSignal on every fetch.
* Fix      - Fresh installs no longer fatal when the bundled licensing SDK loader is missing from the package.
* Fix      - BuddyNext profile-update points award on any completion change; the old under-100 percent exclusion could skip legitimate edits.
* Fix      - Toast notifications enqueue their renderer at render time so they survive host themes that isolate plugin assets.
* Fix      - The gamification hub block now adopts the site owner's configured accent color.
* Fix      - The hidden Community Challenges admin page no longer emits a PHP 8.1+ deprecation notice or renders an empty browser tab title.
* Fix      - Members keep their redemption history after the site owner removes a reward from the catalog, instead of the entry silently disappearing.
* Fix      - The member gamification Hub now renders in dark mode on themes beyond BuddyX (Reign and other themes that signal dark mode without BuddyX color tokens), instead of showing white cards.
* Security - Hardened nonce and capability checks across the admin form handlers.
* Dev      - New wb_gam email filters for subject, recipient, and body, plus a template footer hook, for customizing transactional emails.
* Dev      - New KudosEngine::get_received() getter for per-member kudos feeds.
* Dev      - Import-mode ingestion supports occurred_at timestamps, event suppression, and idempotency.


= 1.6.1 - June 2026 =

Wbcom Family Kit integrations, share-ready badge pages, a public points-spend API, and reliability fixes. This release also includes the 1.6.0 work, which was not separately released.

* New      - Public points-spend API: wb_gam_spend_points() and wb_gam_can_afford() let other Wbcom plugins redeem points for external purchases (such as BuddyNext membership tiers) through one audited, atomic debit, firing a wb_gam_points_spent action on success.
* New      - Wbcom Family Kit: a new Integrations tab that guides you to related Wbcom products (WPMediaVerse, Jetonomy, BuddyNext, Learnomy, WP Career Board, WB Listora) with one-click install and activate for free members.
* New      - Badge share pages now generate a dynamic 1200x630 social share image per badge and earner, with Open Graph and Twitter card meta for rich link previews.
* New      - Block editor previews now render every block styled inside the editor canvas, and the Give Kudos block gained full editing controls and a styled preview.
* Improve  - Points settings are now grouped by the source plugin instead of by category, so each integration's points are easier to find.
* Improve  - The setup wizard is reoriented around the Wbcom family of products.
* Improve  - The badge share page is rebuilt as a polished card with copy-link and X, Facebook, and LinkedIn share actions, replacing the old browser prompt popup.
* Improve  - Family product logos in the Integrations tab render at a consistent size.
* Fix      - Async points evaluation no longer fails on busy requests. The per-request event queue is split into size-bounded Action Scheduler jobs so it never exceeds the 8000-character args limit, which previously dropped batches when many events fired at once (for example while seeding demo data).
* Fix      - Leaderboard and Top Members blocks no longer render as a silently blank block when their display is deferred to Jetonomy. Site editors now see a notice explaining the deferral and how to override it with the wb_gam_defer_leaderboard_to_jetonomy filter; visitors still see nothing.
* Fix      - Resolved a WordPress 6.7+ "textdomain loaded too early" notice from the cron schedule label.
* Dev      - Recurring jobs moved to Action Scheduler, dropping the custom WP-Cron interval.
* Dev      - Composer is no longer required at runtime; runtime dependencies ship bundled in libs/.
* Dev      - New wb_gam_og_accent_color filter to customize the badge share image accent color.


= 1.5.6 - June 2026 =

Bug-fix release: correct level progression, instant admin level edits, and a hardened release build.

* Fix      - The dashboard nudge and level progress now name the next level by the configured level order, so an out-of-order points threshold no longer points members at the wrong level.
* Fix      - Editing a level in the admin now takes effect immediately instead of waiting for the cache to expire.
* Fix      - Creating a badge through the REST API now returns the correct 201 Created status.
* Dev      - The release build fails fast when its bundled dependencies are incomplete, so a packaged zip can never ship without Action Scheduler.


= 1.5.5 - June 2026 =

Member-facing polish: an admin accent control, a restrained on-brand activity stream, and faster realtime feedback.

* New      - Settings > Appearance lets site owners set the accent color used across member-facing surfaces, so gamification matches the community brand instead of a fixed default.
* Improve  - Redesigned the BuddyPress activity cards (badge, level, kudos, challenge) to a single theme accent with a flat surface and a subtle edge, replacing the per-type rainbow and heavy top strip so they fit the theme.
* Improve  - Gamification activity headlines now read as a short generic verb ("earned a badge") so they no longer repeat the card beneath them.
* Improve  - Swept every admin screen for consistency: unified button styling, replaced blank navigation icons, tokenized colors for dark mode, responsive tables, and accessible tap targets.
* Fix      - Realtime points and badge toasts now arrive in about 15 seconds instead of up to a minute; the heartbeat interval was silently falling back to the WordPress default.
* Fix      - Badge artwork stays legible in dark mode; the medallion now sits on a light plate on profiles and in the activity stream.
* Fix      - Legacy activity items created before the card redesign convert to the modern card automatically on update, across all four event types, with no manual step.
* Fix      - Public profiles show "1 badge" (singular) correctly.
* Fix      - Accessible names added to the email-notification toggles and the submission reject-reason field.
* Fix      - Admin screens on WordPress 6.9+ no longer show repeated "ability category not registered" notices and the "headers already sent" warnings they caused after install.
* Dev      - Gamification abilities now register correctly with the WP Abilities API: category registration, executable callbacks proxied to the documented REST routes, permission gates per auth level, and input schemas.
* Dev      - Added a regression journey and unit test covering the activity card and generic-headline contract.


= 1.5.4 - June 2026 =

WPMediaVerse competition rewards now match the per-competition XP a site owner configures.

* New      - WPMediaVerse Pro competitions award the XP configured per competition (challenge placing and participation, tournament round win, and champion) instead of a flat default. The integration manifest carries each competition's id in event metadata so Pro resolves the configured amount through the wb_gam_points_for_action filter.
* New      - Members can set their own profile public or private. A toggle on the public profile page writes the per-user visibility choice through a new self-service REST endpoint; the read paths and GDPR export/erase already honored the setting, this adds the missing member-facing control.
* New      - Settings > Engagement gives site owners direct control over features that previously only had code defaults: the daily login bonus (enable plus tier ladder), streak grace days and milestone bonus, the weekly recap email (enable plus subject), the leaderboard nudge email, the four BuddyPress activity-stream event toggles, and the public-profile URL slug.
* New      - Settings > Points adds an event-log retention control (default 12 months) next to points-history retention, and corrects the help text that wrongly stated the event log is never pruned.
* Improve  - Declared WordPress 6.5 as the minimum (the hub block's script modules require it) and marked Tested up to 7.0 so the plugin surfaces correctly in WordPress.org search.
* Fix      - Earned badges display again. Badges awarded on 1.5.0 to 1.5.3 were stored with a broken expiry date that hid them from profiles, the Members page, and badge counts while the data stayed intact. Awards now store the expiry correctly, upgrading repairs every affected row automatically, and wp wb-gamification doctor --fix repairs it on demand.
* Fix      - Stop the early-textdomain notice triggered by translated labels in the WPMediaVerse integration manifest.
* Security - Hardened the realtime SSE stream against event-field injection by stripping CR/LF from the event name before each event-stream record is written.
* Dev      - Removed the dead points_callback from the challenge-winner and streak triggers; the engine never consumed it, so awards already fell through to default_points.
* Compat   - Pairs with WPMediaVerse Pro 1.6.0. Install both updates together for per-competition XP to take effect.


= 1.5.3 - June 2026 =

Site-owner control release. The admin controls communities expect for managing who earns and bulk operations.

* New      - Settings > Access: exclude roles or specific accounts from earning points, badges, levels, and streaks (administrators, staff, support agents, bots). Excluded members keep existing points but stop accruing and are hidden from leaderboards. Enforced on every award path; filter wb_gam_user_can_earn for code-level control.
* New      - Members admin page (Gamification > Members): searchable, paginated roster of every member with points, level, and badges, plus per-member award, exclude/include, and reset-points actions.
* New      - Bulk award: grant the same points to every member of a role, or to all members at once, from the Award Points page. Excluded accounts are skipped automatically.
* New      - Settings > Tools: export the plugin configuration to a JSON file and import it on another site. Runtime and schema state are excluded so a config move never corrupts the target site.
* New      - Settings > Tools: a Rebuild leaderboard button that recomputes the snapshot and clears its caches, for when the leaderboard looks stale after a manual award or import.
* New      - Settings > Modules: turn off engagement modules your community does not use (kudos, streaks, challenges, community challenges, cohort leagues, redemption store). A disabled module's blocks and shortcodes render nothing and its admin page is hidden; nothing is deleted, so re-enabling restores it. Points, badges, levels, and leaderboards are always on.
* New      - Settings > Points: optional point expiry. Off by default. When enabled, a daily job decays the balance of members who have not earned for a chosen number of days (applied once per inactive streak), to nudge re-engagement.
* New      - Settings > Tools: Reset all member progress. Permanently clears accumulated member data (points, badges, streaks, kudos, leaderboards, redemptions, submissions) while keeping all configuration and definitions. Requires explicit confirmation.
* Dev      - New admin REST endpoints under wb-gamification/v1 (members collection, member exclude/reset, points bulk, tools export/import/recompute/reset-progress), all admin-gated and namespaced so they never collide with WordPress core or BuddyPress routes. New hooks: wb_gam_user_can_earn, wb_gam_module_enabled, wb_gam_progress_reset, wb_gam_points_decayed.


= 1.5.2 - June 2026 =

Performance and notification-quality release. Built to stay fast on large, live communities.

* New      - BuddyPress profile "Achievements" tab with Overview, Badges, Points, and Streak sub-tabs. Renders the displayed member's points, level progress, streak, badges, and points history by reusing the existing blocks - viewable on your own profile and other members'.
* New      - WooCommerce My Account "Achievements" endpoint (/my-account/achievements/) for stores running WooCommerce without BuddyPress. Renders the member's full gamification dashboard by reusing the Hub block, with a link to the mapped Hub page. Loads only when WooCommerce is active.
* New      - Optional LearnDash profile "My Achievements" link to the gamification dashboard (the mapped Hub page). OFF by default; enable with add_filter( 'wb_gam_learndash_profile_link', '__return_true' ).
* Dev      - Member achievements surfaces share one renderer (WBGam\Engine\MemberSurface) with a wb_gam_member_surface_html filter, so the BuddyPress, WooCommerce, and LearnDash integrations reuse the same blocks and mapped-hub link with no duplicated display logic.
* New      - Admin setting for notification placement (Settings > Realtime): bottom-right default, plus bottom-left, top-right, and top-center, with corner-aware slide-in.
* New      - Filter wb_gam_sse_allowed to opt into SSE streaming on hosts provisioned for long-lived connections.
* New      - Reusable batch cache-prime APIs PointsEngine::prime_totals() and BadgeEngine::prime_earned_badges() for per-row listing surfaces.
* New      - On Jetonomy sites the leaderboard defers to Jetonomy's reputation ranking, since wb-gam already mirrors reputation 1:1 into points and the two rankings are identical. The wb-gam leaderboard and top-members blocks, shortcodes, and Hub card are hidden so members see one leaderboard. Badges are unaffected (both badge sets are kept). Filter wb_gam_defer_leaderboard_to_jetonomy to override.
* Compat   - Jetonomy badges and reputation continue to award wb-gam points (Jetonomy badge earned, reputation change, space join, polls, messages); wb-gam adds the levels, streaks, challenges, and redemption layer on top.
* Improve  - Realtime now defaults to WP Heartbeat instead of SSE, removing a long-poll that pinned a PHP worker per logged-in page; SSE is opt-in.
* Improve  - Heartbeat polls every 15 seconds at rest (was 5), bursts to 5 seconds for 30 seconds after a member action, and nearly suspends on backgrounded tabs.
* Improve  - Member directory, leaderboard, and top-members no longer run per-row queries; query count is now constant regardless of community size.
* Improve  - Reward toasts always state what the points were for, using the action label or the admin-entered reason.
* Improve  - Frontend surfaces (Hub, blocks, member profile) map their neutral colors to the active theme's tokens, so they follow BuddyX and BuddyX Pro light and dark mode automatically; themes without those tokens keep the original light palette.
* Improve  - My Badges flyout shows two columns so each badge's art, title, and description are readable instead of cramped three-up.
* Fix      - Toast stack no longer overlaps the theme header or navigation.
* Fix      - Duplicate toasts when both SSE and Heartbeat delivered the same event.
* Fix      - Points toast showed a contextless "+N Points (M actions)" count instead of naming the action.
* Fix      - Member profile pages at /u/{username} returned 404 for everyone because public visibility required an opt-in that no screen ever set; public profiles are now on by default, and the owner and admins can always view a profile.
* Fix      - Removed em-dashes from all user-facing labels and descriptions (frontend blocks, member profile, admin settings) per house style; hyphens only. Existing seeded badge descriptions were migrated in the database too.


= 1.5.1 - June 2026 =

PHP compatibility hotfix. Restores parsing on PHP 8.0 and 8.1 and lowers the supported floor to PHP 8.0.

* Fix      - Fatal E_COMPILE_ERROR on PHP 8.1 and below. KudosEngine::send() declared a `true|WP_Error` return type; the standalone `true` literal type only exists in PHP 8.2+, so on PHP 8.0/8.1 it was parsed as a class name (WBGam\Engine\true) and crashed the site. Changed to `bool|WP_Error`.
* Fix      - Event value object used readonly properties (PHP 8.1+), breaking parsing on PHP 8.0. Properties are now plain public; immutability is enforced by convention (constructor-only writes, copy-on-change).
* Fix      - OpenApiCommand::error() used the `never` return type (PHP 8.1+); changed to `void` so the file parses on PHP 8.0.
* Compat   - Minimum supported PHP lowered from 8.1 to 8.0. CI now lints PHP 8.0 through 8.4.

= 1.5.0 - May 2026 =

Second bug-sweep release. Closes 21 reported issues across blocks, admin, notifications, and integrations. Adds a manual-award admin UI, a circuit-breaker for runaway Action Scheduler state, and two new local-CI gates that catch the bug classes we hit during the sweep before they ship again.

* New      - Manual-award form on the Badge edit screen lets admins grant any rule-driven or manually-awarded badge to a chosen member without writing SQL.
* New      - MemberUploadCap engine grants the upload_files capability to members only while the Submit Achievement editor is rendering and during the media-upload action, so the Add Media button works for non-admins without exposing the full Media Library. Opt-out filter wb_gam_grant_member_uploads.
* New      - Action Scheduler circuit-breaker plus drain CLI (wp wb-gamification as drain) for sites whose actionscheduler_actions table has grown past safe limits.
* New      - Local-CI gate 2.13 boot-invariants detects class_exists guards above top-level class declarations (the root cause of the silent boot failure that hid the admin menu on one install).
* New      - Local-CI gate 2.14 enforces the seed-default-badge contract so every default badge condition (action_count, point_milestone) matches the badge name's literal action.
* Improve  - Toast notifications now use the WordPress Heartbeat fast interval (5 s) on gamification surfaces so realtime feedback feels immediate.
* Improve  - Earning Guide card layout puts the action label below the icon and points row so long action names no longer wrap vertically inside a cramped middle column.
* Improve  - Cohort Rank block gets tier-coloured accents (Bronze / Silver / Gold / Diamond) driven by a data-tier attribute and per-tier CSS variables.
* Improve  - Community Challenges block ships a proper completed-state visual treatment (green pill plus gradient card) so completed challenges read distinctly from active ones.
* Improve  - User Status Bar block uses an SVG-mask chevron toggle and exposes a theme-aware top offset so the sticky panel sits below custom theme admin bars.
* Improve  - Activity Stream block alignment tightened to match the Reign-stack social-feed conventions.
* Fix      - Point-type conversion now credits the destination currency. The conversion path previously debited the source point type but never wrote the credit (a broken transaction nesting plus a duplicate-key write), so members lost points on every conversion. Conversions now run as one atomic debit-plus-credit sharing a single audit event.
* Fix      - Badge award conditions are saved atomically. A failed save no longer leaves a badge with no condition (which silently stopped it from auto-awarding); the editor now reports an error instead of a false success.
* Fix      - API key creation verifies the key was stored before returning it, so admins are never handed a key that was never persisted and can never authenticate.
* Fix      - Submission approval only marks a submission approved once its points award succeeds; on failure the submission stays pending instead of approving with zero points awarded.
* Fix      - Admin REST writes across challenges, community challenges, levels, rules, webhooks, rewards, and badges now return a 500 on a database failure instead of silently reporting success, and multi-row deletes roll back together.
* Fix      - Deactivating the plugin now clears every scheduled cron hook, leaving no orphaned events behind.
* Security - The member upload_files grant is scoped to the achievement-submission flow instead of being granted site-wide to every logged-in user, closing a privilege-escalation and storage-abuse vector on open-registration communities.
* Fix      - Setup Wizard now triggers on first activation in CLI and one-click sandbox flows; Installer::maybe_install on plugins_loaded@0 covers restore-from-backup and container clone scenarios that bypassed the activation hook.
* Fix      - WooCommerce purchase events fire on woocommerce_payment_complete instead of woocommerce_order_status_completed so members earn points the moment the gateway confirms payment, not whenever an admin manually marks the order complete. First-purchase detection counts processing and completed orders together.
* Fix      - Redemption email events are now whitelisted in EmailSettingsController so the per-event toggle actually sends the redemption confirmation email when enabled.
* Fix      - Redemption Store block reads stock=0 as Unlimited (not Out of stock) to match the documented admin contract.
* Fix      - Hub Challenges card now surfaces in-flight community challenges alongside personal challenges and uses a panel_blocks array so the hub can mount multiple blocks per panel.
* Fix      - Community challenge bonus award no longer dead-letters; CommunityChallengeEngine listens on its own wb_gam_community_bonus_award AS hook and routes through PointsEngine::award for every contributor.
* Fix      - Completed community challenges remain visible until their expiry instead of vanishing the instant the global goal is hit; CommunityChallengeEngine::get_visible() returns active plus completed-but-not-expired entries.
* Fix      - Cohort tier names edited from the Cohort Settings admin page now flow through to the Cohort Rank block via CohortEngine::get_tier_name() which reads wb_gam_cohort_settings before falling back to the TIERS constant.
* Fix      - Duplicate toast notifications eliminated via a Set-based dedupe in assets/js/toast.js keyed on toast id or content fingerprint, closing the cursor-race that produced repeated bubbles.
* Fix      - Default badge conditions corrected to match their names: First Post, Prolific Writer, and Content Creator track wp_publish_post action_count; First Comment and Engaged Reader track wp_leave_comment action_count. Replaces the 50-points placeholder that previously fired on the wrong trigger.
* Fix      - LeaderboardNudge no longer enters infinite Action Scheduler recursion on databases where points_changed broadcasts can re-enter the dispatcher. Closes the 3.5M-row runaway encountered on one production install.
* Fix      - Class-hoist guard at the top of wb-gamification.php removed; the guard ran against an already-hoisted top-level class declaration and silently aborted boot, hiding the Gamification admin menu on affected installs. Local-CI 2.13 now prevents the regression.
* Dev      - Admin CSS is fully tokenized: every color now resolves through the --wbgam-* design-token palette in tokens.css (zero hardcoded hex outside the token block), so a single palette edit re-themes the whole admin UI.
* Dev      - Manifest v2.2 refreshed end-to-end; audit/derived/ now caches 16 static-analysis sub-checks including the new boot-hoist-guards finder.
* Dev      - plan/ and audit/ folders consolidated; the single plan/MASTER-CHECKLIST.md replaces every dated release plan, bug-sweep spec, and UX-audit markdown that previously accumulated under plan/.

= 1.4.0 - May 2026 =

Bug-sweep release. 11 reported issues fixed plus two stability wins discovered during code-level triage of the queue.

* New      - Give-kudos block + shortcode (wb-gamification/give-kudos, [wb_gam_give_kudos]) for sending kudos from any frontend page.
* New      - Per-action cooldown + daily-cap admin override (Points settings table) with autosave to /actions/{id}/overrides REST.
* New      - ActionSchedulerCleaner daily cron prunes pending, failed, and complete action-scheduler rows older than 7 days (filter wb_gam_as_retention_days).
* Improve  - Settings dashboard container now uses 1600px max-width on wide monitors and consolidates a duplicate .wbgam-wrap rule.
* Improve  - Challenges and Community Challenges admin pages unified under a single Challenges menu entry with Individual / Community tabs.
* Improve  - Async award flag dropped on five low-volume BuddyPress + WPMediaVerse actions so points update synchronously without Action Scheduler delay.
* Improve  - Admin notices now render above the WB Gamification chrome instead of being visually trapped inside .wbgam-wrap.
* Improve  - Configure Points and Top Actions dashboard links route to the in-page Points tab via hash anchor instead of broken query-string routing.
* Fix      - LeaderboardNudge no longer enqueues duplicate Action Scheduler jobs for the same user; a runaway loop on long-running sites is contained by the new as_has_scheduled_action guard.
* Fix      - Challenge time queries use UTC_TIMESTAMP() instead of NOW() so UTC-stored start and end columns activate at the correct moment on servers with a non-UTC MySQL session timezone.
* Fix      - datetime-local admin inputs hydrate UTC values into the browsers local time on page load so the Challenges and Community Challenges edit forms no longer drift the saved time by the timezone offset on every edit.
* Fix      - Level-up and streak-milestone toasts now include a translated message string so the toast bubble is no longer empty.
* Fix      - ChallengeEngine duplicate do_action removed so BP activity rows, webhook deliveries, and emails fire once per challenge completion instead of twice.
* Fix      - KudosController create_item resolves recipient_login (username or email) server-side for the new give-kudos block; receiver_id remains supported.
* Fix      - BuddyPress activity filter labels now expose four distinct entries (Badge earned, Level up, Kudos sent, Challenge complete) instead of collapsing into one Gamification row; sites can override via the wb_gam_activity_context_label filter.
* Fix      - Gamification top-level admin menu icon now renders on every wp-admin page (Lucide font + the icon-paint CSS rule are enqueued globally so the icon does not disappear when viewing Posts, Pages, Tools, etc.).
* Improve  - Leaderboard rows now show points-with-icon and badges-earned count next to each member; member directory entries now display Level, Points, and Badge count instead of just the level name.
* New      - Jetonomy free integration manifest covers four previously-unrewarded events: joining a space, approval into a gated space, trust-level promotion (TL0 to TL5), and paid-membership activation (RCP / PMPro / MemberPress / WooCommerce Subscriptions / Sensei / LearnDash / MasterStudy / Tutor / LifterLMS).
* New      - Jetonomy Pro DM-received signal (recipient side) now earns gamification points with cooldown plus daily cap to prevent spam-DM gaming.
* Improve  - JetonomyIntegration class no longer registers three filter listeners (jetonomy_reputation_points_map, jetonomy_reputation_pre_change, jetonomy_leaderboard_items) that have no emit sites in upstream Jetonomy 1.4.4. Listeners were dead wiring; removal clears confusion about which contracts the integration actually honors. Sandbox veto via wb_gam_sandboxed user meta now runs on the working jetonomy_reputation_changed mirror path instead.
* Dev      - New wb_gam_as_retention_days filter (default 7) to tune Action Scheduler retention per site.
* Dev      - New wb_gam_activity_context_label filter exposes BP activity context labels for per-type customisation.

= 1.3.0 - May 2026 =

Jetonomy 1.4.3 and Jetonomy Pro event triggers, plus an in-tree WPMediaVerse Free + Pro manifest stack.

* New      - Jetonomy 1.4.3 reputation and leaderboard integration.
* New      - Jetonomy Pro event triggers for polls, direct messages, badges, and reactions.
* New      - WPMediaVerse Free and Pro integration manifests shipped in-tree so the host site no longer carries the manifest layer.
* New      - Engine now fires wb_gam_award_skipped from every silent-skip path so integrations can react to skipped awards.
* Fix      - Points history view renders the manifest label instead of the raw action_id.
* Fix      - WPMediaVerse handlers use upstream hook arguments instead of a broken static lookup.
* Fix      - Boot path shows an admin notice instead of a fatal error when vendor/ is missing.

= 1.2.0 - May 2026 =

Distribution pipeline and admin polish ahead of the integration release.

* New      - EDD SDK integration for automatic plugin updates from wbcomdesigns.com.
* Improve  - Consolidated admin stylesheets into a single admin.css.
* Improve  - Populated admin dashboard with KPI cards, top actions, top earners, and a daily sparkline.
* Dev      - submit-achievement view.js is translation-ready.

= 1.0.0 =
* First public release.
* Event-sourced points engine with 30+ auto-detected actions across 10 integrations.
* 30 pre-built badges with point milestone and action count auto-award conditions.
* 5-level progression system (Newcomer to Champion) with configurable thresholds.
* Leaderboard with snapshot caching, group scoping, and 4 time periods.
* Individual challenges with admin manager, bonus points, and date ranges.
* Daily streak tracking with grace period, 7 milestones, and bonus rewards.
* Peer kudos with daily limits, receiver/giver points, and feed display.
* 17 Gutenberg blocks and 15 shortcodes for frontend display.
* REST API with 65 endpoints across 24 controllers.
* API key authentication for cross-site gamification center mode.
* WP Abilities API registration (12 abilities) for AI agent discovery.
* 9 first-party integration manifests (BuddyPress, bbPress, WooCommerce, LearnDash, LifterLMS, MemberPress, GiveWP, The Events Calendar).
* Setup wizard with 5 starter templates (Blog, Community, Course, Coaching, Nonprofit).
* Modern admin UI with sidebar navigation, card layout, and field descriptions.
* Analytics dashboard with 6 KPI cards, top actions/earners, daily sparkline.
* Toast notifications via Interactivity API and REST polling.
* WP-CLI commands: points, member, actions, logs, export, doctor.
* GDPR-compliant data export and erasure.
* 60+ pages of documentation at docs/website/.

== Screenshots ==

1. **Settings Page** - Sidebar navigation with card layout. Points tab showing all registered actions grouped by category with configurable point values.
2. **Badge Library** - Grid display of all badges with earned counts and auto-award/manual indicators. Click to edit.
3. **Challenge Manager** - Create challenges with action, target, bonus points, and date range. All fields have helper descriptions.
4. **Analytics Dashboard** - 6 KPI cards (points, members, badges, challenges, streaks, kudos), top actions table, daily sparkline.
5. **Setup** - Four steps: the plugins on your site, how members earn, what members get, review and launch.
6. **Award Points** - Manual point award page with user selector, point amount, and reason field.
7. **API Keys** - Generate and manage API keys for remote site authentication.
8. **Member Hub (Frontend)** - The default Hub page combining points total, level progress, badge count, streak, and a leaderboard widget showing the member's rank.
9. **How-to-Earn Drawer** - Hub side drawer listing every earnable action with point values. Updates live as admins change the point config.
10. **Redemption Store** - Admin catalog UI to define rewards (custom or WooCommerce-backed) with point cost, stock, and active/inactive status.

== Upgrade Notice ==

= 1.7.4 =
Two new emails to members start switched on: reward ready and credential expired. Switch them off in Gamification > Experience > Emails. The license library no longer stores the license holder's name and email. Fixes for the reward store, leaderboard, challenges and points after a comment is unapproved. No database changes.

= 1.6.6 =
Calmer toasts, membership points paid once per plan, and moderated WP Sell Services reviews now pay on approval. No database changes. Update BuddyNext and BuddyNext Pro to 1.2.4 alongside it if you run them.

= 1.6.5 =
Migrate from myCred, GamiPress or BadgeOS at any size, browse the full leaderboard, and delegate Levels and Submissions to staff. Runs a one-time background migration on upgrade: existing timestamps are converted to UTC and each member's earned-points total is backfilled; sites already on UTC skip it. No action needed - it runs automatically and does not block the site while it runs.

= 1.6.4 =
Security and stability release. Fixes a bug that could delete other plugins' queued background jobs (including WooCommerce orders and subscription renewals) and closes three ways an anonymous visitor could read members' private data. Behaviour change: badges are now private until a member shares them, so a badge or credential link a member has already posted will stop working until they press Share again. Run `wp wb-gamification share grandfather` to publish existing badges and keep those links alive. Adds a column to wb_gam_user_badges and an index to wb_gam_kudos on upgrade.

= 1.5.1 =
PHP compatibility hotfix: fixes a fatal error on PHP 8.0/8.1 (broken `true` return type) and restores PHP 8.0 support. Strongly recommended for any site on PHP 8.1 or below. No schema changes.

= 1.5.0 =
Second bug-sweep release closing 21 reported issues. Adds a manual-award UI on the Badge edit screen, an Action Scheduler circuit-breaker, and two new local-CI gates. Safe upgrade with no schema changes.

= 1.4.0 =
Bug-sweep release with two stability wins: contains a LeaderboardNudge Action Scheduler runaway and adds a 7-day AS retention cron. Safe upgrade with no schema changes.

= 1.3.0 =
Adds Jetonomy 1.4.3 + Pro event coverage and ships the WPMediaVerse manifests in-tree. Safe upgrade with no schema changes.

= 1.2.0 =
Adds EDD SDK auto-updates and consolidates the admin stylesheets. Safe upgrade with no schema changes.

= 1.0.0 =
First public release. Install and activate to start gamifying your WordPress site immediately.
