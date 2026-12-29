<?php
/**
 * WB Gamification Installer
 * Creates all custom DB tables on plugin activation.
 *
 * @package WB_Gamification
 */

namespace WBGam\Engine;

defined( 'ABSPATH' ) || exit;
// Silencing convention-driven false positives so Plugin Check signal stays clean:
// - PrefixAllGlobals.NonPrefixedHooknameFound - plugin uses `wb_gam_*` as its
// established hook prefix (documented in CLAUDE.md, declared in .phpcs.xml).
// Plugin Check auto-detects `wb_gamification` from the text-domain header
// and doesn't share the .phpcs.xml prefix list; hooks like
// `wb_gam_points_redeemed` are part of the public 1.0 API and can't rename.
// - PrefixAllGlobals.NonPrefixedFunctionFound - same convention. Helper
// functions exported under `wb_gam_*` are documented in `src/Extensions/`.
// - PluginCheck.Security.DirectDB.UnescapedDBParameter +
// WordPress.DB.PreparedSQL.InterpolatedNotPrepared - this file does custom-
// table work. Table names are interpolated from `{$wpdb->prefix}` plus
// literal constants (no user input); user-supplied values pass through
// `$wpdb->prepare()`. MySQL doesn't allow placeholder table names, so the
// interpolation is unavoidable.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Creates all custom DB tables on plugin activation.
 *
 * @package WB_Gamification
 */
final class Installer {

	/**
	 * True while ANOTHER request holds the install lock and is creating the tables. Schema
	 * migrations (DbUpgrader) wait for the next request instead of altering half-made tables.
	 *
	 * @var bool
	 */
	public static bool $installing = false;

	/**
	 * Self-healing install - detects missing-tables state and runs the
	 * full activation payload (tables, caps, wizard redirect) to recover.
	 *
	 * Why this exists separately from `install()`:
	 *
	 *   WordPress fires `register_activation_hook` only on the canonical
	 *   activation path. The hook is skipped (or its effects are lost)
	 *   in several real-world scenarios - `wp plugin activate` from CLI
	 *   with `--skip-plugins`, site restores from a backup that kept the
	 *   active_plugins option but lost custom tables, InstaWP / migration
	 *   clones that snapshot the filesystem after activation but before
	 *   `dbDelta` had run, and dev sites where the user manually
	 *   reactivates after a DB reset.
	 *
	 *   Without this method, the plugin boots into a half-installed state:
	 *   admin menu doesn't render (capability not granted), wizard
	 *   doesn't auto-open, DbUpgrader tries to ALTER non-existent tables.
	 *
	 * Wired at `plugins_loaded@0`, ahead of `DbUpgrader::init` at
	 * priority 1, so downstream engines see a fully-installed baseline.
	 *
	 * Idempotent: the SHOW TABLES probe is < 1 ms and skips the install
	 * branch entirely on healthy sites.
	 *
	 * @since 1.4.1
	 *
	 * @return bool True if a fresh install ran this call. False on no-op.
	 */
	public static function maybe_install(): bool {
		global $wpdb;

		$events_table = $wpdb->prefix . 'wb_gam_events';
		$found        = (string) $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $events_table )
		);

		if ( $events_table === $found ) {
			// Tables exist. With the schema version recorded (install()'s own step) the site is
			// installed. Without it, another request may be creating the tables right now: on a
			// bulk activation several first requests arrive together, and one that only saw the
			// first table went on to run every historical migration against tables already built
			// in their final shape ("Duplicate column", "Duplicate key name"). If the install lock
			// is free, nothing is installing and the site keeps its old path (migrate from 0.0.0).
			if ( '' === (string) get_option( 'wb_gam_db_version', '' ) && ! Lock::run( 'install', '__return_true', false ) ) {
				self::$installing = true;
			}
			return false;
		}

		// Mirror the activation hook payload - keep this in sync with the
		// `register_activation_hook` callback in wb-gamification.php.
		self::install();
		if ( self::$installing ) {
			return false; // Another request is installing; it records the version when done.
		}
		\WBGam\Engine\Capabilities::register();
		update_option( 'wb_gam_db_version', WB_GAM_VERSION );

		// Only schedule the wizard auto-open when the wizard has never
		// completed on this site. A re-install on a site that already
		// finished setup shouldn't pull the admin back into onboarding.
		if ( ! get_option( 'wb_gam_wizard_complete' ) ) {
			update_option( 'wb_gam_pending_setup_redirect', '1' );
		}

		return true;
	}

	/**
	 * Create all required tables and seed default data.
	 */
	public static function install(): void {
		// One request installs at a time (activation, or the first requests after a bulk
		// activation, can arrive together). A request that cannot take the lock leaves the
		// work to the one that holds it.
		if ( false === Lock::run( 'install', array( __CLASS__, 'install_tables_and_seeds' ), false ) ) {
			self::$installing = true;
		}
	}

	/**
	 * Create all required tables and seed default data. Call install(), which holds the lock.
	 *
	 * @return true
	 */
	public static function install_tables_and_seeds(): bool {
		// Before the schema version is recorded below, so only a first install counts as new.
		Launch::start_not_live_on_first_install();
		global $wpdb;

		$charset = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// A brand-new site writes UTC from its first row, so the one-time pre-1.6.5 conversion has
		// nothing to do. (A re-activation keeps its old tables and still gets converted.)
		$fresh = $wpdb->prefix . 'wb_gam_events' !== (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'wb_gam_events' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $fresh ) {
			update_option( UtcStorageMigration::DONE_OPTION, '1' );
			add_option( BadgeEngine::FIRST_CHECK_OPTION, 1, '', false );
		}

		// Every DATETIME column holds UTC, written from PHP with current_time( 'mysql', true ). The
		// CURRENT_TIMESTAMP defaults are a safety net only (they use the database server's zone).

		// Append-only event log - source of truth for all gamification state. Rows leave only through
		// retention (LogPruner, organic events only: a row with a source_key is imported history and is kept),
		// a member's erasure (MemberData), a progress reset, or an import undo (ImportUndo).
		// `point_type` records which currency the resulting award affected (analytics + audit).
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_events (
			id         VARCHAR(36)     NOT NULL,
			user_id    BIGINT UNSIGNED NOT NULL,
			action_id  VARCHAR(100)    NOT NULL,
			object_id  BIGINT UNSIGNED DEFAULT NULL,
			metadata   LONGTEXT,
			point_type VARCHAR(60)     NOT NULL DEFAULT 'points',
			site_id    VARCHAR(100)    NOT NULL DEFAULT '',
			source_key VARCHAR(191)    DEFAULT NULL,
			created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY uniq_source_key (source_key),
			KEY idx_user_action (user_id, action_id),
			KEY idx_user_created (user_id, created_at),
			KEY idx_user_type_created (user_id, point_type, created_at),
			KEY idx_created (created_at),
			KEY idx_site_id (site_id)
		) $charset;"
		);

		// Points ledger - derived from events; event_id nullable until Phase 0 Engine is built.
		// `point_type` scopes the row to a specific currency (points / xp / coins / ...).
		// Default 'points' preserves single-currency behaviour for back-compat.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_points (
			id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_id   VARCHAR(36)     DEFAULT NULL,
			user_id    BIGINT UNSIGNED NOT NULL,
			action_id  VARCHAR(100)    NOT NULL,
			points     INT             NOT NULL,
			point_type VARCHAR(60)     NOT NULL DEFAULT 'points',
			object_id  BIGINT UNSIGNED DEFAULT NULL,
			created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			is_spend   TINYINT(1)      NOT NULL DEFAULT 0,
			PRIMARY KEY (id),
			KEY idx_event (event_id),
			KEY idx_user_created (user_id, created_at),
			KEY idx_user_action_created (user_id, action_id, created_at),
			KEY idx_user_type_created (user_id, point_type, created_at),
			KEY idx_action (action_id),
			KEY idx_action_object (action_id, object_id),
			KEY idx_created (created_at)
		) $charset;"
		);

		// Point types - defines available currencies (Points / XP / Coins / Karma / ...).
		// Seeded with one default 'points' row so single-currency installs work without setup.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_point_types (
			slug        VARCHAR(60)     NOT NULL,
			label       VARCHAR(100)    NOT NULL,
			label_singular VARCHAR(100) NOT NULL DEFAULT '',
			description TEXT,
			icon        VARCHAR(100)    DEFAULT NULL,
			is_default  TINYINT(1)      NOT NULL DEFAULT 0,
			position    INT UNSIGNED    NOT NULL DEFAULT 0,
			created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (slug),
			KEY idx_default (is_default)
		) $charset;"
		);

		// Currency conversion rates - admin defines pairs like
		// '100 points → 1 coin' and members convert balance via REST.
		// Defaults are permissive (no cooldown, no daily cap, min 1) so
		// real-site usage isn't blocked out of the box; admins tighten
		// per-rule only if their economy needs it.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_point_type_conversions (
			id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			from_type           VARCHAR(60)     NOT NULL,
			to_type             VARCHAR(60)     NOT NULL,
			from_amount         INT UNSIGNED    NOT NULL,
			to_amount           INT UNSIGNED    NOT NULL,
			min_convert         INT UNSIGNED    NOT NULL DEFAULT 1,
			cooldown_seconds    INT UNSIGNED    NOT NULL DEFAULT 0,
			max_per_day         INT UNSIGNED    NOT NULL DEFAULT 0,
			is_active           TINYINT(1)      NOT NULL DEFAULT 1,
			created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY pair (from_type, to_type),
			KEY idx_from_active (from_type, is_active),
			KEY idx_to_active (to_type, is_active)
		) $charset;"
		);

		// Earned badges.
		//
		// NEVER PUT AN SQL `--` COMMENT INSIDE ONE OF THESE CREATE TABLE STRINGS. dbDelta does not
		// parse SQL; it splits the definition LINE BY LINE and treats each line as a column. A comment
		// line becomes a column name, and dbDelta emits statements like "ALTER TABLE
		// wp_wb_gam_user_badges ADD COLUMN <the text of your comment>",
		// which fail with a syntax error on every install and every upgrade, on every site, for ever.
		// MySQL creates the table correctly from the CREATE TABLE (it ignores the comments), so the
		// feature works and the only symptom is a database error in a log nobody reads. Found by
		// running a fresh install in a clean room, not by reading the code -- this is invisible on a
		// site where the tables already exist.
		//
		// `shared_at` is the member's own decision to publish a badge (NULL = private, which is the
		// default). The share card, the OpenBadges credential and the public share page all refuse to
		// render a badge with a NULL here to anyone but its owner. Before it existed, all three served
		// any badge to anyone who could guess a badge_id and a user_id, and the member was never asked.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_user_badges (
			id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id    BIGINT UNSIGNED NOT NULL,
			badge_id   VARCHAR(100)    NOT NULL,
			earned_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			expires_at DATETIME        DEFAULT NULL,
			shared_at  DATETIME        DEFAULT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY user_badge (user_id, badge_id),
			KEY idx_expires_at (expires_at)
		) $charset;"
		);

		// Badge definitions.
		// Award conditions live in wb_gam_rules (type='badge_condition', target_id=badge_id).
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_badge_defs (
			id            VARCHAR(100)  NOT NULL,
			name          VARCHAR(255)  NOT NULL,
			description   TEXT,
			image_url     VARCHAR(500),
			is_credential TINYINT(1)    DEFAULT 0,
			validity_days INT UNSIGNED  DEFAULT NULL,
			closes_at     DATETIME      DEFAULT NULL,
			max_earners   INT UNSIGNED  DEFAULT NULL,
			category      VARCHAR(50)   DEFAULT 'general',
			created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id)
		) $charset;"
		);

		// Level definitions.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_levels (
			id         INT UNSIGNED    NOT NULL AUTO_INCREMENT,
			name       VARCHAR(255)    NOT NULL,
			min_points BIGINT UNSIGNED NOT NULL,
			icon_url   VARCHAR(500),
			sort_order INT             DEFAULT 0,
			PRIMARY KEY (id),
			KEY min_points (min_points)
		) $charset;"
		);

		// Streaks.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_streaks (
			user_id        BIGINT UNSIGNED NOT NULL,
			current_streak INT UNSIGNED    DEFAULT 0,
			longest_streak INT UNSIGNED    DEFAULT 0,
			last_active    DATE,
			timezone       VARCHAR(50)     DEFAULT 'UTC',
			grace_used     TINYINT(1)      DEFAULT 0,
			updated_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (user_id),
			KEY idx_current_streak (current_streak),
			KEY idx_longest_streak (longest_streak)
		) $charset;"
		);

		// Challenges.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_challenges (
			id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			title          VARCHAR(255)    NOT NULL,
			type           VARCHAR(20)     DEFAULT 'individual',
			team_group_id  BIGINT UNSIGNED DEFAULT NULL,
			action_id      VARCHAR(100)    NOT NULL,
			target         INT UNSIGNED    NOT NULL,
			bonus_points   INT             NOT NULL DEFAULT 0,
			period         VARCHAR(20)     DEFAULT 'none',
			starts_at      DATETIME,
			ends_at        DATETIME,
			status         VARCHAR(20)     DEFAULT 'active',
			PRIMARY KEY (id),
			KEY status (status),
			KEY idx_status_action (status, action_id)
		) $charset;"
		);

		// Challenge progress.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_challenge_log (
			id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id      BIGINT UNSIGNED NOT NULL,
			challenge_id BIGINT UNSIGNED NOT NULL,
			progress     INT UNSIGNED    DEFAULT 0,
			completed_at DATETIME        DEFAULT NULL,
			created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY user_challenge (user_id, challenge_id),
			KEY challenge_id (challenge_id),
			KEY created_at (created_at)
		) $charset;"
		);

		// Peer kudos.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_kudos (
			id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			giver_id    BIGINT UNSIGNED NOT NULL,
			receiver_id BIGINT UNSIGNED NOT NULL,
			message     VARCHAR(255)    DEFAULT NULL,
			created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			revoked_at  DATETIME        DEFAULT NULL,
			PRIMARY KEY (id),
			KEY giver_date (giver_id, created_at),
			KEY receiver_id (receiver_id),
			KEY idx_receiver_date (receiver_id, created_at),
			KEY idx_abuse_pairs (revoked_at, giver_id, receiver_id)
		) $charset;"
		);

		// Member preferences.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_member_prefs (
			user_id               BIGINT UNSIGNED NOT NULL,
			leaderboard_opt_out   TINYINT(1)      DEFAULT 0,
			show_rank             TINYINT(1)      DEFAULT 1,
			notification_mode     VARCHAR(20)     DEFAULT 'smart',
			timezone              VARCHAR(64)     NOT NULL DEFAULT '',
			PRIMARY KEY (user_id),
			KEY idx_opt_out (leaderboard_opt_out)
		) $charset;"
		);

		// Stored rule configuration (badge conditions, point multipliers, etc.).
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_rules (
			id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			rule_type   VARCHAR(50)     NOT NULL,
			target_id   VARCHAR(100)    DEFAULT NULL,
			rule_config LONGTEXT        NOT NULL,
			is_active   TINYINT(1)      DEFAULT 1,
			created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY rule_type (rule_type),
			KEY target_id (target_id)
		) $charset;"
		);

		// Outbound webhook registrations.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_webhooks (
			id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			url        VARCHAR(500)    NOT NULL,
			secret     VARCHAR(255)    NOT NULL,
			events     TEXT            NOT NULL,
			is_active  TINYINT(1)      DEFAULT 1,
			created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id)
		) $charset;"
		);

		// Community challenges (global counter, Pokémon GO model).
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_community_challenges (
			id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			title           VARCHAR(255)    NOT NULL,
			description     TEXT,
			target_action   VARCHAR(100)    NOT NULL,
			target_count    BIGINT UNSIGNED NOT NULL,
			global_progress BIGINT UNSIGNED DEFAULT 0,
			bonus_points    INT             NOT NULL DEFAULT 0,
			status          VARCHAR(20)     DEFAULT 'active',
			starts_at       DATETIME        DEFAULT NULL,
			ends_at         DATETIME        DEFAULT NULL,
			completed_at    DATETIME        DEFAULT NULL,
			PRIMARY KEY (id),
			KEY status (status),
			KEY target_action (target_action)
		) $charset;"
		);

		// Per-user contribution to community challenges.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_community_challenge_contributions (
			challenge_id       BIGINT UNSIGNED NOT NULL,
			user_id            BIGINT UNSIGNED NOT NULL,
			contribution_count BIGINT UNSIGNED DEFAULT 0,
			PRIMARY KEY (challenge_id, user_id),
			KEY user_id (user_id)
		) $charset;"
		);

		// Cohort league members (Duolingo model).
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_cohort_members (
			user_id    BIGINT UNSIGNED  NOT NULL,
			cohort_id  VARCHAR(50)      NOT NULL,
			tier       TINYINT UNSIGNED DEFAULT 0,
			tier_end   TINYINT UNSIGNED DEFAULT NULL,
			outcome    VARCHAR(20)      DEFAULT NULL,
			week       VARCHAR(10)      NOT NULL,
			pts_start  INT UNSIGNED     DEFAULT 0,
			PRIMARY KEY (user_id, week),
			KEY cohort_id (cohort_id),
			KEY week (week)
		) $charset;"
		);

		// Redemption reward items catalog.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_redemption_items (
			id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			title         VARCHAR(255)    NOT NULL,
			description   TEXT,
			points_cost   INT UNSIGNED    NOT NULL,
			point_type    VARCHAR(60)     NOT NULL DEFAULT 'points',
			reward_type   VARCHAR(50)     NOT NULL,
			reward_config LONGTEXT,
			stock         INT UNSIGNED    DEFAULT NULL,
			is_active     TINYINT(1)      DEFAULT 1,
			created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY is_active (is_active)
		) $charset;"
		);

		// Redemption transaction log.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_redemptions (
			id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id     BIGINT UNSIGNED NOT NULL,
			item_id     BIGINT UNSIGNED NOT NULL,
			points_cost INT UNSIGNED    NOT NULL,
			status      VARCHAR(30)     DEFAULT 'pending',
			coupon_code VARCHAR(100)    DEFAULT NULL,
			created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY user_id (user_id),
			KEY item_id (item_id),
			KEY created_at (created_at),
			KEY idx_status_id (status, id)
		) $charset;"
		);

		// UGC achievement submissions - pending queue admins review.
		// Members POST evidence (text + optional URL); admin approves
		// → fires the corresponding action so points + badges flow
		// through the standard pipeline. One row per submission.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_submissions (
			id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id      BIGINT UNSIGNED NOT NULL,
			action_id    VARCHAR(60)     NOT NULL,
			evidence     TEXT            NULL,
			evidence_url VARCHAR(2048)   NULL,
			status       VARCHAR(20)     NOT NULL DEFAULT 'pending',
			reviewer_id  BIGINT UNSIGNED NULL,
			notes        TEXT            NULL,
			reviewed_at  DATETIME        NULL,
			created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY idx_user_status (user_id, status),
			KEY idx_status_created (status, created_at)
		) $charset;"
		);

		// Materialised user-totals - incrementally updated on every award/debit
		// so PointsEngine::get_total() is a single-row PK lookup instead of a
		// SUM against the full ledger. Critical for 100k-user scale: a hub
		// page render touches get_total for every visible currency tile, and
		// the SUM cost grows linearly with rows-per-user (~10–1000 awards).
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_user_totals (
			user_id    BIGINT UNSIGNED NOT NULL,
			point_type VARCHAR(60)     NOT NULL DEFAULT 'points',
			total      BIGINT          NOT NULL DEFAULT 0,
			earned     BIGINT          NOT NULL DEFAULT 0,
			PRIMARY KEY (user_id, point_type),
			KEY idx_type_total (point_type, total),
			KEY idx_type_earned (point_type, earned)
		) $charset;"
		);

		// Leaderboard snapshot cache - written by cron, read by LeaderboardEngine.
		// Note: `rank` is a MySQL 8.0 reserved word - must be backtick-escaped.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_leaderboard_cache (
			id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id      BIGINT UNSIGNED NOT NULL,
			period       VARCHAR(20)     NOT NULL DEFAULT 'all',
			point_type   VARCHAR(60)     NOT NULL DEFAULT 'points',
			total_points BIGINT          NOT NULL DEFAULT 0,
			`rank`       INT UNSIGNED    NOT NULL DEFAULT 0,
			prev_rank    INT UNSIGNED    NOT NULL DEFAULT 0,
			updated_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY uniq_user_period_type (user_id, period, point_type),
			KEY idx_type_period_rank (point_type, period, `rank`)
		) $charset;"
		);

		// API keys - dedicated table replacing the legacy wb_gam_api_keys
		// option. Stores SHA-256 hashes of issued keys (never plaintext) so
		// DB backups + dump exports can't expose live keys. The full key is
		// shown once on creation; thereafter the prefix + suffix are visible
		// for identification.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_api_keys (
			id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			key_hash    VARCHAR(64)     NOT NULL,
			key_prefix  VARCHAR(16)     NOT NULL,
			key_suffix  VARCHAR(8)      NOT NULL,
			label       VARCHAR(255)    NOT NULL,
			user_id     BIGINT UNSIGNED NOT NULL,
			site_id     VARCHAR(64)     DEFAULT NULL,
			is_active   TINYINT(1)      NOT NULL DEFAULT 1,
			created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			last_used   DATETIME        DEFAULT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY idx_key_hash (key_hash),
			KEY idx_active (is_active),
			KEY idx_user_id (user_id)
		) $charset;"
		);

		// ── Tables that existed only in DbUpgrader ────────────────────────────────
		//
		// These three arrived as upgrade steps and were never added here, so
		// install() built 23 of the 26 tables and the upgrader supplied the rest.
		// That works exactly once. uninstall.php drops every table but leaves
		// `wb_gam_db_version` behind, so a REINSTALL came up with the version
		// pointer already at the current release: install() created its 23,
		// DbUpgrader correctly concluded there was nothing to migrate, and these
		// three never came back. No fatal and no notice -- notification writes just
		// returned false and members silently stopped receiving anything.
		//
		// Schema belongs to the installer. dbDelta is idempotent, so the upgrader
		// keeps its own copies for sites mid-migration; this is what guarantees a
		// COMPLETE schema on every activation, not just the first one.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_notifications_queue (
			id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id      BIGINT UNSIGNED NOT NULL,
			event_type   VARCHAR(64)     NOT NULL,
			payload_json TEXT            NOT NULL,
			created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY idx_user_id (user_id, id),
			KEY idx_created_at (created_at)
		) $charset;"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_side_effect_failures (
			id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_id        VARCHAR(64)     NOT NULL,
			user_id         BIGINT UNSIGNED NOT NULL,
			side_effect     VARCHAR(64)     NOT NULL,
			points          INT             NOT NULL DEFAULT 0,
			event_payload   TEXT            NOT NULL,
			error_message   VARCHAR(500)    NOT NULL DEFAULT '',
			retry_count     TINYINT UNSIGNED NOT NULL DEFAULT 0,
			status          VARCHAR(20)     NOT NULL DEFAULT 'pending',
			last_attempt_at DATETIME        NULL,
			created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY idx_status_attempt (status, last_attempt_at),
			KEY idx_event_id       (event_id)
		) $charset;"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}wb_gam_user_intelligence (
			user_id              BIGINT UNSIGNED NOT NULL,
			engagement_score     DECIMAL(8,4)    NOT NULL DEFAULT 0,
			action_diversity     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			recency_days         SMALLINT UNSIGNED NOT NULL DEFAULT 999,
			events_30d           INT UNSIGNED    NOT NULL DEFAULT 0,
			churn_risk           DECIMAL(4,3)    NOT NULL DEFAULT 0,
			anomaly_flag         TINYINT UNSIGNED NOT NULL DEFAULT 0,
			computed_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (user_id),
			KEY idx_churn_risk (churn_risk),
			KEY idx_anomaly    (anomaly_flag, computed_at)
		) $charset;"
		);

		update_option( 'wb_gam_db_version', WB_GAM_VERSION );

		// The starter library and the hub page carry translated text. WordPress may not load a
		// translation before init (a __() earlier logs "_load_textdomain_just_in_time was called
		// incorrectly" on WP 6.7+), and this method runs at plugins_loaded when the first request
		// after a copy-in install triggers it. So seed now when init has fired (activation), else
		// at the start of init, in the same request.
		if ( did_action( 'init' ) ) {
			self::seed_translated_defaults();
		} else {
			add_action( 'init', array( __CLASS__, 'seed_translated_defaults' ), 1 );
		}

		return true;
	}

	/**
	 * Seed the starter levels, badges, point type and the hub page.
	 *
	 * The starter library is the SITE's data, stored once: it is seeded in the site language, not in
	 * whichever language the administrator who activated the plugin happens to read. Needs a loaded
	 * translation, so call it at or after init.
	 *
	 * @return void
	 */
	public static function seed_translated_defaults(): void {
		RecipientLocale::run_in_site(
			static function (): void {
				self::seed_default_levels();
				self::seed_default_badges(); // 37 badges.
				self::seed_default_point_types(); // 'points', the primary currency.
			}
		);

		// Auto-create the Gamification hub page if it does not exist.
		self::maybe_create_hub_page();
	}

	/**
	 * Idempotently ensure exactly one Gamification hub page exists.
	 *
	 * Resolution order - first hit wins, never creates if any earlier tier
	 * matches:
	 *   1. `wb_gam_hub_page_id` option points to a live, non-trashed page → reuse
	 *   2. Any page tagged with `_wb_gam_hub_page` meta → adopt
	 *   3. Any page whose post_content already contains the hub block
	 *      (`<!-- wp:wb-gamification/hub /-->`) → adopt (covers DB imports
	 *      from staging where meta was lost but content survived)
	 *   4. None of the above → create a new page once
	 *
	 * Pre-1.0.0 only checked tier 2; if the meta was wiped (DB reset, manual
	 * cleanup, page rebuilt from import without meta) the installer kept
	 * creating fresh pages - leading to "Gamification", "Gamification 2",
	 * "Gamification 3"... in the page list across reactivations.
	 *
	 * @since 1.0.0
	 */
	public static function maybe_create_hub_page(): void {
		// Tier 1 - option already points at a valid live page.
		$stored_id = (int) get_option( 'wb_gam_hub_page_id', 0 );
		if ( $stored_id > 0 ) {
			$stored_post = get_post( $stored_id );
			if (
				$stored_post instanceof \WP_Post
				&& 'page' === $stored_post->post_type
				&& 'trash' !== $stored_post->post_status
			) {
				// Backfill the meta in case it was lost - keeps tier 2 a valid path
				// for future runs even after option-only restorations.
				if ( '1' !== get_post_meta( $stored_id, '_wb_gam_hub_page', true ) ) {
					update_post_meta( $stored_id, '_wb_gam_hub_page', '1' );
				}
				return;
			}
			// Stale pointer - fall through to discovery / creation.
		}

		// Tier 2 - adopt any page tagged with our meta.
		$tagged = get_posts(
			array(
				'post_type'   => 'page',
				'meta_key'    => '_wb_gam_hub_page', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'numberposts' => 1,
				'post_status' => array( 'publish', 'draft', 'private', 'trash' ),
				'fields'      => 'ids',
			)
		);
		if ( ! empty( $tagged ) ) {
			update_option( 'wb_gam_hub_page_id', (int) $tagged[0], false );
			return;
		}

		// Tier 3 - adopt any page already rendering our hub block.
		$with_block = get_posts(
			array(
				'post_type'   => 'page',
				's'           => 'wp:wb-gamification/hub',
				'numberposts' => 1,
				'post_status' => array( 'publish', 'draft', 'private' ),
				'fields'      => 'ids',
			)
		);
		if ( ! empty( $with_block ) ) {
			$adopt_id = (int) $with_block[0];
			update_post_meta( $adopt_id, '_wb_gam_hub_page', '1' );
			update_option( 'wb_gam_hub_page_id', $adopt_id, false );
			return;
		}

		// Tier 4 - none found, create one.
		$page_id = wp_insert_post(
			array(
				'post_title'   => __( 'Gamification', 'wb-gamification' ),
				'post_content' => '<!-- wp:wb-gamification/hub /-->',
				'post_status'  => 'publish',
				'post_type'    => 'page',
				'post_author'  => get_current_user_id() ?: 1,
			)
		);
		if ( $page_id ) {
			update_post_meta( $page_id, '_wb_gam_hub_page', '1' );
			update_option( 'wb_gam_hub_page_id', (int) $page_id, false );
		}
	}

	/**
	 * Clear the hub-page option when the hub page is trashed or deleted.
	 *
	 * Without this, a stale option lingers pointing at a trashed/missing
	 * page, and the next reactivation would land back at tier 1 with a
	 * stale pointer and skip recreating - leaving the site without a hub.
	 * The caller is the registered handler for `wp_trash_post` and
	 * `delete_post` actions; see WB_Gamification::register_hooks().
	 *
	 * @param int $post_id Post being trashed or deleted.
	 */
	public static function on_hub_page_removed( int $post_id ): void {
		$stored_id = (int) get_option( 'wb_gam_hub_page_id', 0 );
		if ( $stored_id > 0 && $stored_id === $post_id ) {
			delete_option( 'wb_gam_hub_page_id' );
		}
	}

	/**
	 * Seed the default badge library - 37 badges across 5 categories.
	 * Runs only on fresh installs (skipped when badge_defs table already has rows).
	 */
	private static function seed_default_badges(): void {
		global $wpdb;
		$defs_table  = $wpdb->prefix . 'wb_gam_badge_defs';
		$rules_table = $wpdb->prefix . 'wb_gam_rules';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from $wpdb->prefix, no user data.
		if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM $defs_table" ) > 0 ) {
			return;
		}

		// Badge definitions: id, name, description, category, is_credential.
		// is_credential = 1 → admin-awarded badge suitable for external sharing.
		$badges = array(
			// ── Points milestones ──────────────────────────────────────────────
			array( 'century_club', __( 'Century Club', 'wb-gamification' ), __( 'Earned your first 100 points.', 'wb-gamification' ), 'points', 0 ),
			array( 'five_hundred_strong', __( 'Five Hundred Strong', 'wb-gamification' ), __( 'Reached 500 total points.', 'wb-gamification' ), 'points', 0 ),
			array( 'thousand_points', __( 'Thousand Points Club', 'wb-gamification' ), __( 'Earned 1,000 total points.', 'wb-gamification' ), 'points', 0 ),
			array( 'five_thousand_points', __( 'Five Thousand Strong', 'wb-gamification' ), __( 'Reached 5,000 total points.', 'wb-gamification' ), 'points', 0 ),
			array( 'ten_thousand_points', __( 'Ten Thousand Club', 'wb-gamification' ), __( 'Earned 10,000 total points.', 'wb-gamification' ), 'points', 0 ),

			// ── WordPress ──────────────────────────────────────────────────────
			array( 'welcome', __( 'Welcome Aboard', 'wb-gamification' ), __( 'Joined the community.', 'wb-gamification' ), 'wordpress', 0 ),
			array( 'first_post', __( 'First Blog Post', 'wb-gamification' ), __( 'Published your first blog post.', 'wb-gamification' ), 'wordpress', 0 ),
			array( 'prolific_writer', __( 'Prolific Writer', 'wb-gamification' ), __( 'Published 10 blog posts.', 'wb-gamification' ), 'wordpress', 0 ),
			array( 'content_creator', __( 'Content Creator', 'wb-gamification' ), __( 'Published 25 blog posts - a committed contributor.', 'wb-gamification' ), 'wordpress', 0 ),
			array( 'first_comment', __( 'First Comment', 'wb-gamification' ), __( 'Left your first comment on a blog post.', 'wb-gamification' ), 'wordpress', 0 ),
			array( 'engaged_reader', __( 'Engaged Reader', 'wb-gamification' ), __( 'Left 10 comments on blog posts - always adding to the conversation.', 'wb-gamification' ), 'wordpress', 0 ),

			// ── BuddyPress ────────────────────────────────────────────────────
			array( 'first_update', __( 'First Update', 'wb-gamification' ), __( 'Posted your first activity update.', 'wb-gamification' ), 'buddypress', 0 ),
			array( 'active_member', __( 'Active Member', 'wb-gamification' ), __( 'Posted 10 activity updates.', 'wb-gamification' ), 'buddypress', 0 ),
			array( 'community_voice', __( 'Community Voice', 'wb-gamification' ), __( 'Posted 50 activity updates - your voice shapes this community.', 'wb-gamification' ), 'buddypress', 0 ),
			array( 'first_friend', __( 'First Connection', 'wb-gamification' ), __( 'Made your first friend.', 'wb-gamification' ), 'buddypress', 0 ),
			array( 'social_connector', __( 'Social Connector', 'wb-gamification' ), __( 'Made 10 connections - growing the community network.', 'wb-gamification' ), 'buddypress', 0 ),
			array( 'group_creator', __( 'Group Creator', 'wb-gamification' ), __( 'Created your first group.', 'wb-gamification' ), 'buddypress', 0 ),
			array( 'team_player', __( 'Team Player', 'wb-gamification' ), __( 'Joined 3 or more groups.', 'wb-gamification' ), 'buddypress', 0 ),
			array( 'profile_pro', __( 'Profile Pro', 'wb-gamification' ), __( 'Completed your extended profile.', 'wb-gamification' ), 'buddypress', 0 ),
			array( 'reaction_magnet', __( 'Reaction Magnet', 'wb-gamification' ), __( 'Received 10 reactions on your activity.', 'wb-gamification' ), 'buddypress', 0 ),
			array( 'comment_champion', __( 'Comment Champion', 'wb-gamification' ), __( 'Commented on 20 activity updates.', 'wb-gamification' ), 'buddypress', 0 ),
			array( 'poll_pioneer', __( 'Poll Pioneer', 'wb-gamification' ), __( 'Created your first poll.', 'wb-gamification' ), 'buddypress', 0 ),
			array( 'blog_publisher', __( 'Blog Publisher', 'wb-gamification' ), __( 'Published 5 blog posts.', 'wb-gamification' ), 'buddypress', 0 ),

			// ── Special / admin-awarded ────────────────────────────────────────
			array( 'early_adopter', __( 'Early Adopter', 'wb-gamification' ), __( 'One of the first members of this community.', 'wb-gamification' ), 'special', 0 ),
			array( 'founding_member', __( 'Founding Member', 'wb-gamification' ), __( 'A founding member - here from the very beginning.', 'wb-gamification' ), 'special', 1 ),
			array( 'top_contributor', __( 'Top Contributor', 'wb-gamification' ), __( 'Recognized as a top community contributor.', 'wb-gamification' ), 'special', 1 ),
			array( 'mentor', __( 'Mentor', 'wb-gamification' ), __( 'Helped guide and support other community members.', 'wb-gamification' ), 'special', 1 ),
			array( 'kudos_champion', __( 'Kudos Champion', 'wb-gamification' ), __( 'Recognized for spreading positivity across the community.', 'wb-gamification' ), 'special', 0 ),
			array( 'event_host', __( 'Event Host', 'wb-gamification' ), __( 'Hosted a community event.', 'wb-gamification' ), 'special', 0 ),
			array( 'community_veteran', __( 'Community Veteran', 'wb-gamification' ), __( 'A long-standing, valued member of this community.', 'wb-gamification' ), 'special', 1 ),

			// ── Tenure ─────────────────────────────────────────────────────────
			array( 'tenure_1yr', __( '1-Year Member', 'wb-gamification' ), __( 'Has been part of this community for one year.', 'wb-gamification' ), 'special', 0 ),
			array( 'tenure_2yr', __( '2-Year Member', 'wb-gamification' ), __( 'A two-year member - a valued, long-standing contributor.', 'wb-gamification' ), 'special', 0 ),
			array( 'tenure_5yr', __( '5-Year Member', 'wb-gamification' ), __( 'Five years and counting - a true community pillar.', 'wb-gamification' ), 'special', 0 ),
			array( 'tenure_10yr', __( '10-Year Member', 'wb-gamification' ), __( 'A decade of community membership - legendary status.', 'wb-gamification' ), 'special', 0 ),

			// ── Site-first: one member only, see $max_earners below ────────────
			array( 'first_champion', __( 'First Champion', 'wb-gamification' ), __( 'The first member of this community to reach Champion rank.', 'wb-gamification' ), 'special', 0 ),
			array( 'first_10k_points', __( 'First to 10,000', 'wb-gamification' ), __( 'The first member to earn 10,000 total points in this community.', 'wb-gamification' ), 'special', 0 ),
			array( 'first_100_day_streak', __( 'Century Streak Pioneer', 'wb-gamification' ), __( 'The first member to reach a 100-day activity streak.', 'wb-gamification' ), 'special', 0 ),
		);

		$max_earners = array(
			'first_champion'       => 1,
			'first_10k_points'     => 1,
			'first_100_day_streak' => 1,
		);

		// Conditions for auto-awarded badges (id => condition_type config).
		// Admin-awarded badges have no condition entry - awarded manually via API.
		$conditions = array(
			// Points milestones.
			'century_club'         => array(
				'condition_type' => 'point_milestone',
				'points'         => 100,
			),
			'five_hundred_strong'  => array(
				'condition_type' => 'point_milestone',
				'points'         => 500,
			),
			'thousand_points'      => array(
				'condition_type' => 'point_milestone',
				'points'         => 1000,
			),
			'five_thousand_points' => array(
				'condition_type' => 'point_milestone',
				'points'         => 5000,
			),
			'ten_thousand_points'  => array(
				'condition_type' => 'point_milestone',
				'points'         => 10000,
			),

			// WordPress actions - wp_user_register is always-on (not standalone_only).
			'welcome'              => array(
				'condition_type' => 'action_count',
				'action_id'      => 'wp_user_register',
				'count'          => 1,
			),
			// WordPress action badges. Every badge's condition mirrors the literal
			// action its name and description promise - "Published 10 posts" means
			// 10 posts, not "250 points worth of activity." wp_publish_post and
			// wp_leave_comment are always-on triggers in integrations/wordpress.php
			// (standalone_only: false), so these conditions resolve on BuddyPress
			// sites too. Do NOT re-flag those triggers standalone_only - doing so
			// strands first_post / prolific_writer / content_creator / first_comment
			// / engaged_reader as un-earnable badges on every BuddyPress install.
			'first_post'           => array(
				'condition_type' => 'action_count',
				'action_id'      => 'wp_publish_post',
				'count'          => 1,
			),
			'prolific_writer'      => array(
				'condition_type' => 'action_count',
				'action_id'      => 'wp_publish_post',
				'count'          => 10,
			),
			'content_creator'      => array(
				'condition_type' => 'action_count',
				'action_id'      => 'wp_publish_post',
				'count'          => 25,
			),
			'first_comment'        => array(
				'condition_type' => 'action_count',
				'action_id'      => 'wp_leave_comment',
				'count'          => 1,
			),
			'engaged_reader'       => array(
				'condition_type' => 'action_count',
				'action_id'      => 'wp_leave_comment',
				'count'          => 10,
			),

			// BuddyPress actions.
			'first_update'         => array(
				'condition_type' => 'action_count',
				'action_id'      => 'bp_activity_update',
				'count'          => 1,
			),
			'active_member'        => array(
				'condition_type' => 'action_count',
				'action_id'      => 'bp_activity_update',
				'count'          => 10,
			),
			'community_voice'      => array(
				'condition_type' => 'action_count',
				'action_id'      => 'bp_activity_update',
				'count'          => 50,
			),
			'first_friend'         => array(
				'condition_type' => 'action_count',
				'action_id'      => 'bp_friends_accepted',
				'count'          => 1,
			),
			'social_connector'     => array(
				'condition_type' => 'action_count',
				'action_id'      => 'bp_friends_accepted',
				'count'          => 10,
			),
			'group_creator'        => array(
				'condition_type' => 'action_count',
				'action_id'      => 'bp_groups_create',
				'count'          => 1,
			),
			'team_player'          => array(
				'condition_type' => 'action_count',
				'action_id'      => 'bp_groups_join',
				'count'          => 3,
			),
			'profile_pro'          => array(
				'condition_type' => 'action_count',
				'action_id'      => 'bp_profile_complete',
				'count'          => 1,
			),
			'reaction_magnet'      => array(
				'condition_type' => 'action_count',
				'action_id'      => 'bp_reactions_received',
				'count'          => 10,
			),
			'comment_champion'     => array(
				'condition_type' => 'action_count',
				'action_id'      => 'bp_activity_comment',
				'count'          => 20,
			),
			'poll_pioneer'         => array(
				'condition_type' => 'action_count',
				'action_id'      => 'bp_polls_created',
				'count'          => 1,
			),
			// Counts wp_publish_post (not bp_publish_post): publishing a post is
			// the canonical always-on trigger, and on BuddyPress sites the BP
			// Member Blog publish is superseded into wp_publish_post (see
			// integrations/wordpress.php supersedes + ManifestLoader::flush_buffer),
			// so a BP member-blog post is logged as wp_publish_post. Pointing the
			// condition at bp_publish_post would leave this badge un-earnable on
			// BuddyPress sites after that supersession. Five, not one: one post already earns first_post.
			'blog_publisher'       => array(
				'condition_type' => 'action_count',
				'action_id'      => 'wp_publish_post',
				'count'          => 5,
			),

			// Special / admin-awarded - no auto condition.
			'early_adopter'        => array( 'condition_type' => 'admin_awarded' ),
			'founding_member'      => array( 'condition_type' => 'admin_awarded' ),
			'top_contributor'      => array( 'condition_type' => 'admin_awarded' ),
			'mentor'               => array( 'condition_type' => 'admin_awarded' ),
			'kudos_champion'       => array( 'condition_type' => 'admin_awarded' ),
			'event_host'           => array( 'condition_type' => 'admin_awarded' ),
			'community_veteran'    => array( 'condition_type' => 'admin_awarded' ),

			// Tenure.
			'tenure_1yr'           => array(
				'condition_type' => 'tenure_days',
				'days'           => 365,
			),
			'tenure_2yr'           => array(
				'condition_type' => 'tenure_days',
				'days'           => 730,
			),
			'tenure_5yr'           => array(
				'condition_type' => 'tenure_days',
				'days'           => 1825,
			),
			'tenure_10yr'          => array(
				'condition_type' => 'tenure_days',
				'days'           => 3650,
			),

			// Site-first. Levels are seeded before badges, so Champion already exists here.
			'first_champion'       => array(
				'condition_type' => 'level_reached',
				'level_id'       => self::champion_level_id(),
			),
			'first_10k_points'     => array(
				'condition_type' => 'point_milestone',
				'points'         => 10000,
			),
			'first_100_day_streak' => array(
				'condition_type' => 'streak_days',
				'days'           => 100,
			),
		);

		// On a BuddyNext site the same badges count the BuddyNext action, in BuddyNext's words.
		$buddynext = self::has_buddynext() ? self::buddynext_badges() : array();

		foreach ( $badges as [ $id, $name, $description, $category, $is_credential ] ) {
			if ( isset( $buddynext[ $id ] ) ) {
				[ $conditions[ $id ]['action_id'], $name, $description ] = $buddynext[ $id ];
				$category = 'special';
			}
			$wpdb->insert(
				$defs_table,
				array(
					'id'            => $id,
					'name'          => $name,
					'description'   => $description,
					'category'      => $category,
					'is_credential' => $is_credential,
					'image_url'     => self::default_badge_image_url( $id ),
					'max_earners'   => $max_earners[ $id ] ?? null,
					'created_at'    => current_time( 'mysql', true ),
				),
				array( '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s' )
			);

			// The seed table above is authored one condition per badge, because that is how these
			// badges read. What goes in the DATABASE is the grouped shape -- normalised through the
			// same pure migrator that rewrites existing sites, so a fresh install and an upgraded
			// install end up byte-identical instead of quietly disagreeing about the shape.
			//
			// Every badge in that table has a condition (PHPStan enforces it from the literal shape),
			// so the only way this is null is a condition the migrator does not recognise -- which it
			// must never guess at, and which must certainly never be written as the string "null".
			$group = BadgeRule::from_legacy( $conditions[ $id ] );
			if ( null === $group ) {
				continue;
			}

			$wpdb->insert(
				$rules_table,
				array(
					'rule_type'   => 'badge_condition',
					'target_id'   => $id,
					'rule_config' => wp_json_encode( $group ),
					'is_active'   => 1,
					'created_at'  => current_time( 'mysql', true ),
				),
				array( '%s', '%s', '%s', '%d', '%s' )
			);
		}
	}

	/**
	 * Is this a BuddyNext community?
	 *
	 * @return bool
	 */
	private static function has_buddynext(): bool {
		return defined( 'BUDDYNEXT_VERSION' ) || class_exists( '\\BuddyNext\\Plugin' );
	}

	/**
	 * The BuddyPress starter badges as a BuddyNext site counts and words them.
	 *
	 * @return array<string, array{string, string, string}> Badge id => action id, name, description.
	 */
	private static function buddynext_badges(): array {
		return array(
			'first_update'     => array( 'bn_post_created', __( 'First Post', 'wb-gamification' ), __( 'Shared your first post with the community.', 'wb-gamification' ) ),
			'active_member'    => array( 'bn_post_created', __( 'Active Member', 'wb-gamification' ), __( 'Shared 10 posts with the community.', 'wb-gamification' ) ),
			'community_voice'  => array( 'bn_post_created', __( 'Community Voice', 'wb-gamification' ), __( 'Shared 50 posts - your voice shapes this community.', 'wb-gamification' ) ),
			'first_friend'     => array( 'bn_connected', __( 'First Connection', 'wb-gamification' ), __( 'Made your first connection.', 'wb-gamification' ) ),
			'social_connector' => array( 'bn_connected', __( 'Social Connector', 'wb-gamification' ), __( 'Made 10 connections - growing the community network.', 'wb-gamification' ) ),
			'group_creator'    => array( 'bn_space_created', __( 'Space Creator', 'wb-gamification' ), __( 'Created your first space.', 'wb-gamification' ) ),
			'team_player'      => array( 'bn_space_joined', __( 'Team Player', 'wb-gamification' ), __( 'Joined 3 or more spaces.', 'wb-gamification' ) ),
			'profile_pro'      => array( 'bn_profile_completed', __( 'Profile Pro', 'wb-gamification' ), __( 'Completed your profile.', 'wb-gamification' ) ),
			'reaction_magnet'  => array( 'bn_reaction_received', __( 'Reaction Magnet', 'wb-gamification' ), __( 'Received 10 reactions on your posts.', 'wb-gamification' ) ),
			'comment_champion' => array( 'bn_comment_created', __( 'Comment Champion', 'wb-gamification' ), __( 'Commented 20 times in the community.', 'wb-gamification' ) ),
			'poll_pioneer'     => array( 'bn_poll_voted', __( 'Poll Pioneer', 'wb-gamification' ), __( 'Voted in your first poll.', 'wb-gamification' ) ),
		);
	}

	/**
	 * The level the "First Champion" badge points at.
	 *
	 * Level ids are site-specific, so it is found by name, falling back to the highest level.
	 *
	 * @return int Level id, 0 when the site has no levels.
	 */
	public static function champion_level_id(): int {
		global $wpdb;

		$id = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$wpdb->prefix}wb_gam_levels WHERE name = %s LIMIT 1", 'Champion' )
		);

		return $id ?: (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}wb_gam_levels ORDER BY min_points DESC LIMIT 1" );
	}

	/**
	 * Resolve the bundled SVG asset for a given badge id.
	 *
	 * The plugin ships 37 ready-made badge SVGs in `assets/badges/`. Most
	 * filenames match the badge id exactly; a handful predate the
	 * naming convention and live under a slightly different filename
	 * (e.g. `tenure_1yr` → `1_year_member.svg`). The mapping below
	 * captures those exceptions so the seed inserts the right URL on
	 * first install and `DbUpgrader::backfill_default_badge_images()`
	 * can replay the same logic on existing sites.
	 *
	 * @param string $id Badge id from the seed list.
	 * @return string Absolute URL to the bundled SVG, or '' when the
	 *                badge id has no shipped artwork.
	 */
	public static function default_badge_image_url( string $id ): string {
		static $aliases = array(
			'first_100_day_streak' => 'century_streak_pioneer',
			'first_10k_points'     => 'first_10k',
			'first_friend'         => 'first_connection',
			'five_thousand_points' => 'five_thousand_strong',
			'ten_thousand_points'  => 'ten_thousand_club',
			'tenure_1yr'           => '1_year_member',
			'tenure_2yr'           => '2_year_member',
			'tenure_5yr'           => '5_year_member',
			'tenure_10yr'          => '10_year_member',
		);

		$slug = $aliases[ $id ] ?? $id;
		$path = WB_GAM_PATH . 'assets/badges/' . $slug . '.svg';

		if ( ! file_exists( $path ) ) {
			return '';
		}

		return WB_GAM_URL . 'assets/badges/' . $slug . '.svg';
	}

	/**
	 * Seed the default level progression (Newcomer through Champion).
	 * Runs only on fresh installs - skipped when the levels table already has rows.
	 */
	private static function seed_default_levels(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'wb_gam_levels';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name from $wpdb->prefix, no user data.
		if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" ) > 0 ) {
			return;
		}

		$levels = array(
			array(
				'name'       => __( 'Newcomer', 'wb-gamification' ),
				'min_points' => 0,
				'sort_order' => 1,
			),
			array(
				'name'       => __( 'Member', 'wb-gamification' ),
				'min_points' => 100,
				'sort_order' => 2,
			),
			array(
				'name'       => __( 'Contributor', 'wb-gamification' ),
				'min_points' => 500,
				'sort_order' => 3,
			),
			array(
				'name'       => __( 'Regular', 'wb-gamification' ),
				'min_points' => 1500,
				'sort_order' => 4,
			),
			array(
				'name'       => __( 'Champion', 'wb-gamification' ),
				'min_points' => 5000,
				'sort_order' => 5,
			),
		);

		foreach ( $levels as $level ) {
			$wpdb->insert( $table, $level );
		}
	}

	/**
	 * Seed the default `points` point type.
	 *
	 * Idempotent - uses INSERT IGNORE on the slug primary key so re-activation
	 * never duplicates the seed row. Sites can rename the label / icon later
	 * via the admin UI; the slug stays as 'points' to keep back-compat for
	 * every column that defaults to `'points'`.
	 *
	 * @since 1.0.0
	 */
	private static function seed_default_point_types(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'wb_gam_point_types';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; INSERT IGNORE is the deterministic upsert path.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO $table (slug, label, label_singular, description, icon, is_default, position, created_at) VALUES (%s, %s, %s, %s, %s, %d, %d, %s)",
				'points',
				__( 'Points', 'wb-gamification' ),
				__( 'Point', 'wb-gamification' ),
				__( 'Primary points currency. Renamable; the slug stays as `points` for back-compat.', 'wb-gamification' ),
				'star',
				1,
				0,
				current_time( 'mysql', true )
			)
		);
	}
}
