---
journey: ledger-is-history-balance-is-total
plugin: wb-gamification
priority: critical
roles: [administrator, subscriber]
covers: [points-ledger-pruning, balance-authority, once-only-rewards, badge-progress]
prerequisites:
  - "Site reachable at $SITE_URL"
  - "WP-CLI available from the site root"
estimated_runtime_minutes: 5
---

# The ledger is history; the balance is user_totals

Before 1.7.2 the points pruner deleted ledger rows after 6 months by default, while spending, deductions, conversion,
decay and refunds still read the ledger as the balance, and the once-only guards and badge counts counted ledger rows.
A member shown 500 points was refused a 400-point spend, a once-only reward paid again, and "publish 100 posts" could
never be reached. This journey keeps all three true after history has been pruned.

## Setup

- Site: `$SITE_URL`
- Test user: a throwaway subscriber created by the steps (deleted at the end).
- Fixtures: none; the member's state is forced through SQL to look like a pruned site.

## Steps

### 1. A member whose history was pruned can spend what they see
- **Action**: create a subscriber; delete their `wb_gam_points` rows; set `wb_gam_user_totals` to `total=500, earned=0`; call `PointsEngine::debit( $uid, 400, 'manual_admin_deduct' )`.
- **Expect**: `success=true`, `new_balance=100`. A second debit of 600 returns `insufficient_balance`.
- **On fail**: `src/Engine/PointsEngine.php` `lock_balance()` / `debit()`.

### 2. A member with no balance row is refused cleanly
- **Action**: delete the member's `wb_gam_user_totals` row; call `debit( $uid, 10, ... )`.
- **Expect**: `success=false`, reason `insufficient_balance`, a zero row now exists, no PHP error.
- **On fail**: `PointsEngine::ensure_total_row()`.

### 3. Currency conversion reads the same balance
- **Action**: with two point types, convert from a currency whose ledger is empty but whose total is 500.
- **Expect**: conversion succeeds up to 500.
- **On fail**: `src/Services/PointTypeConversionService.php` (uses `PointsEngine::lock_balance()`).

### 4. Protected rows survive pruning
- **Action**: `wp option update wb_gam_log_retention_months 1`; run `wp eval 'WBGam\Engine\LogPruner::prune();'` against a ledger holding old rows of a `repeatable:false` action, a `once_per_object` action, an action an active `action_count` badge counts, and an ordinary repeatable action.
- **Expect**: the first three keep every row (and their `_removed` / `_restored` rows); the ordinary action's old rows are deleted.
- **On fail**: `LogPruner::protected_action_ids()`, `BadgeEngine::counted_action_ids()`.

### 5. Default keeps everything
- **Action**: `wp option delete wb_gam_log_retention_months`; run the pruner.
- **Expect**: no `DELETE FROM wb_gam_points` is issued; Settings > Points shows `0 months (0 keeps everything)`.
- **On fail**: `LogPruner::prune()` default, `SettingsPage` retention field.

### 6. Upgrade repairs without lowering
- **Action**: `wp option delete wb_gam_feature_earned_floor_v1 wb_gam_feature_ledger_keep_v1`; set a member to `earned=0, total=354`; set retention to `6`; load any page.
- **Expect**: `earned` becomes 354 (never lower than before for any row); retention option is gone; both flags are set; setting retention to 6 again afterwards sticks.
- **On fail**: `DbUpgrader::ensure_earned_floor()`, `ensure_ledger_keep_default()`.

### 7. Doctor never lowers a balance
- **Action**: `wp wb-gamification doctor --fix` with a member whose total is above their (pruned) ledger.
- **Expect**: that member is not reported and not changed; a member whose total is below the ledger is lifted to it.
- **On fail**: `src/CLI/DoctorCommand.php` `check_totals_match_ledger()`.

## Pass criteria

1. A member can spend, be deducted from and convert exactly the balance they see, with an empty ledger.
2. Once-only rewards and badge-counted actions keep their rows when the owner prunes.
3. The default and an exact stored 6 both mean "keep everything"; any other stored value is honoured.
4. No repair or Doctor path ever lowers a total or `earned`.

## Fail diagnostics

| Symptom | Likely cause | File to inspect |
|---|---|---|
| Spend refused while the member sees points | A reader sums the ledger again | `src/Engine/PointsEngine.php` `lock_balance()` callers |
| Once-only reward pays again after a prune | Its rows were pruned | `LogPruner::protected_action_ids()` |
| Badge "do X 100 times" never completes | Counted action not in the protected set | `BadgeEngine::counted_action_ids()` |
| Level or all-time rank stuck at the bottom | `earned` below `total` | `DbUpgrader::ensure_earned_floor()` |
