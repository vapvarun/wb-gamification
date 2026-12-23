---
journey: settings-setup-demo-abilities
plugin: wb-gamification
priority: critical
roles: [administrator]
covers: [abilities-api, settings-one-door, setup, demo, mcp, seed-twice, remove-clean]
prerequisites:
  - "A throwaway site: this writes settings and content. Recording an event commits, so a transaction does not protect a shared site"
  - "WordPress 6.9+, an administrator Application Password, MCP Adapter for step 6"
estimated_runtime_minutes: 10
---

# Settings, setup and demo through abilities (1.7.3)

Code: `SettingsService`, `SetupService`, `DemoService`, `AdminController`. Tests: `SettingsServiceTest`,
`AbilitiesDefinitionTest`.

## Steps

### 1. Every setting round-trips
- **Action**: for each `get-settings` row with `editable: true`, send a different value with `dry_run`, then for real, read it, and put the old one back. Include 0 and 1 for a number.
- **Expect**: the dry run changes nothing; the value read back is the one sent; 0 and 1 stay numbers.

### 2. A wrong value changes nothing
- **Action**: `update-settings` with one good and one bad value.
- **Expect**: 400 naming the bad one; the good one is not saved.

### 3. The screens save through the same rows
- **Action**: Gamification settings, submit each section unchanged, then with one field changed.
- **Expect**: the first submit moves nothing; the second moves only that field; the notice says saved.

### 4. Setup keeps the owner's answers
- **Action**: on an unanswered site `run-setup` with `profile_public: false`, then again with `true`.
- **Expect**: saved, then listed under `kept` and unchanged. `launch: true` without `confirm` is a 400.

### 5. Demo in, twice, and out
- **Action**: `seed-demo` twice, open the Gamification page and Overview, then `remove-demo` with `confirm`.
- **Expect**: the second run adds nothing; pages show members, badges and challenges; afterwards
  `get-demo-state` counts are zero, no `wbgam-demo` row is left in any table and the owner's own badges,
  challenges and members are untouched. No email is sent.

### 6. The same over MCP
- **Expect**: the default server lists 47 abilities (the two that answer with a key are absent) and runs them.

### 7. debug.log is empty of plugin notices
