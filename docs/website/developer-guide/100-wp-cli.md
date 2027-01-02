# WP-CLI Commands

All commands use the `wb-gamification` command namespace:

```
wp wb-gamification <command> <subcommand> [options]
```

---

## `points award`

Award points to a member. This is a direct admin award - it bypasses cooldown and daily-cap checks.

### Syntax

```
wp wb-gamification points award <user> --points=<n> [--action=<name>] [--message=<msg>]
```

### Options

| Option | Required | Description |
|--------|----------|-------------|
| `<user>` | Yes | User ID, login name, or email address |
| `--points=<n>` | Yes | Number of points to award (positive integer) |
| `--action=<name>` | No | Your own name for the reason. It is saved in the note; the award always counts as given by hand, so the member gets exactly the number you type |
| `--message=<msg>` | No | Optional note, shown in the list of points given by hand |

### Examples

```bash
# Award 100 points to user ID 42.
wp wb-gamification points award 42 --points=100

# Award 50 points with a reason and a note.
wp wb-gamification points award jane --points=50 --action=speaker_bonus --message="Community hero this month"

# Award by email address.
wp wb-gamification points award jane@example.com --points=200
```

### Expected Output

```
Success: Awarded 100 pts to Jane Smith. New total: 1350.
Success: Awarded 50 pts to Jane Smith (Community hero this month). New total: 1400.
```

---

## `member status`

Show a member's full gamification profile: points, level, progress to the next level, and earned badges.

### Syntax

```
wp wb-gamification member status <user>
```

### Options

| Option | Required | Description |
|--------|----------|-------------|
| `<user>` | Yes | User ID, login name, or email address |

### Examples

```bash
wp wb-gamification member status 42
wp wb-gamification member status jane@example.com
```

### Expected Output

```
User:    Jane Smith (ID: 42)
Points:  1350
Level:   Contributor
Next:    Regular (1500 pts) - 90% there
Badges:  4
         century_club, welcome, first_post, first_update
```

---

## `actions list`

List all registered gamification actions with their current point values, daily cap, cooldown, and enabled state.

### Syntax

```
wp wb-gamification actions list [--format=<format>] [--category=<cat>]
```

### Options

| Option | Required | Description |
|--------|----------|-------------|
| `--format=<format>` | No | Output format: `table`, `csv`, `json`, `count`. Default: `table` |
| `--category=<cat>` | No | Filter by category slug (e.g. `buddypress`, `wordpress`, `commerce`) |

### Examples

```bash
# Table output (default).
wp wb-gamification actions list

# JSON output for scripting.
wp wb-gamification actions list --format=json

# Filter to BuddyPress actions only.
wp wb-gamification actions list --category=buddypress
```

### Expected Output (table)

```
+------------------------+-----------------------------+------------+--------+-----------+----------+---------+
| id                     | label                       | category   | points | daily_cap | cooldown | enabled |
+------------------------+-----------------------------+------------+--------+-----------+----------+---------+
| bp_activity_update     | Posted an activity update   | buddypress | 5      | 10        | -        | yes     |
| bp_friends_accepted    | Made a new friend           | buddypress | 10     | ∞         | -        | yes     |
| publish_post           | Published a post            | wordpress  | 15     | ∞         | -        | yes     |
+------------------------+-----------------------------+------------+--------+-----------+----------+---------+
```

---

## `logs prune`

Remove old entries from the event log (`wb_gam_events`). The points ledger, badges, levels, and leaderboard are **not** affected - only the raw audit trail is trimmed.

### Syntax

```
wp wb-gamification logs prune --before=<timespan> [--dry-run]
```

### Options

| Option | Required | Description |
|--------|----------|-------------|
| `--before=<timespan>` | Yes | Delete entries older than this. Formats: `6months`, `1year`, `90days` |
| `--dry-run` | No | Show the row count that would be deleted without deleting anything |

### Examples

```bash
# Preview: how many rows would be deleted?
wp wb-gamification logs prune --before=6months --dry-run

# Delete entries older than one year.
wp wb-gamification logs prune --before=1year

# Delete entries older than 90 days.
wp wb-gamification logs prune --before=90days
```

### Expected Output

```
[dry-run] Would delete 4,832 event log entries older than 2025-10-01 00:00:00.
Success: Deleted 4,832 event log entries older than 2025-10-01 00:00:00.
```

---

## `export user`

Export all gamification data for a member as JSON. Use for GDPR data portability requests.

### Syntax

```
wp wb-gamification export user <user> [--format=<fmt>]
```

### Options

| Option | Required | Description |
|--------|----------|-------------|
| `<user>` | Yes | User ID, login name, or email address |
| `--format=<fmt>` | No | Only `json` is supported. Default: `json` |

### Examples

```bash
# Print JSON to stdout.
wp wb-gamification export user 42

# Redirect to a file for delivery to the member.
wp wb-gamification export user jane@example.com > export.json
```

### Expected Output

```json
{
  "user_id": 42,
  "display_name": "Jane Smith",
  "email": "jane@example.com",
  "exported_at": "2026-04-01T09:00:00+00:00",
  "points_total": 1350,
  "points_history": [...],
  "badges": [...],
  "level": { "id": 3, "name": "Contributor", "min_points": 500 }
}
```

---

## `doctor`

Run a comprehensive system health check. Validates database tables, default levels, default badges, registered actions, settings, cron jobs, REST API routes, and integration detection. Reports pass/warn/fail for each check.

### Syntax

```
wp wb-gamification doctor [--verbose] [--fix]
```

### Options

| Option | Required | Description |
|--------|----------|-------------|
| `--verbose` | No | Show details for passing checks, not just warnings and failures |
| `--fix` | No | Auto-fix issues that can be repaired (re-seed levels, badges; clean up orphaned options) |

### Examples

```bash
# Standard check.
wp wb-gamification doctor

# Show all check results including passing ones.
wp wb-gamification doctor --verbose

# Auto-fix what can be fixed.
wp wb-gamification doctor --fix
```

### Expected Output

```
WB Gamification Doctor v1.0.0
────────────────────────────────────────────────────────────

► Database Tables
  ✓ 20 tables present
  ✓ DB version: 1.0.0

► Default Levels
  ✓ 5 levels defined
  ✓ Starting level (0 points) exists

► Default Badges
  ✓ 37 badges defined
  ✓ 30 badges with auto-award conditions

► Registered Actions
  ✓ 14 actions registered
  ✓ All actions enabled

► REST API
  ✓ 42 REST routes registered
  ✓ All core endpoints present

► Cron Jobs
  ⚠ Log pruner (wb_gam_prune_logs) not scheduled

────────────────────────────────────────────────────────────
Results: 18 pass, 1 warn, 0 fail
Warning: Plugin has warnings - review before release.
```

The `--fix` flag re-seeds missing levels and badges by running `Installer::install()`, and cleans up any orphaned option keys from previous plugin versions.

## Importing from another plugin

Since 1.6.2. `<source>` is `gamipress`, `mycred` or `badgeos`. A run works in the background; a repeat run skips what is already imported.

```bash
wp wb-gamification import mycred --dry-run   # Count what would be imported. Writes nothing.
wp wb-gamification import mycred             # Queue the import.
wp wb-gamification import mycred --sync      # Run it all in this process.
wp wb-gamification import mycred --resume    # Continue a stalled run.
wp wb-gamification import-status mycred
wp wb-gamification import-undo mycred
```

## Re-checking badges

```bash
wp wb-gamification replay user jane@example.com --dry-run
wp wb-gamification replay all --limit=500    # Default 100, 0 for every member.
```

Members who already hold a badge are skipped.

## Public badge sharing

```bash
wp wb-gamification share grandfather --dry-run
wp wb-gamification share grandfather         # Publishes every badge of every member.
wp wb-gamification share reset               # Makes every badge private again.
```

Sharing is each member's own choice. Run `grandfather` only if you must keep links working that were public before 1.6.4.

## Developer tools

```bash
wp wb-gamification email-test jane@example.com --event=level_up   # level_up, badge_earned, challenge_completed, redemption, reward_ready, credential_expired, redemption_admin, weekly_recap, leaderboard_nudge
wp wb-gamification openapi export            # Write the OpenAPI 3.0.3 spec (default audit/openapi.json).
wp wb-gamification openapi export --check    # Fail if the committed spec is out of date.
wp wb-gamification qa seed_pages             # Create test pages for blocks (qa remove_pages undoes it).
wp wb-gamification scale seed --users=10000 --events-per-user=10
wp wb-gamification scale benchmark           # Time the hot queries against their budgets.
wp wb-gamification scale teardown            # Remove the seeded data.
```

`qa` and `scale` write test data. Never run them on a live site. `qa seed_pages` and `scale seed` ask before they start; add `--yes` in a script.
