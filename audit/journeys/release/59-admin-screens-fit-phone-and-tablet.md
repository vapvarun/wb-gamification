---
journey: admin-screens-fit-phone-and-tablet
plugin: wb-gamification
priority: high
roles: [administrator]
covers: [admin-responsive, stacked-tables, member-picker]
prerequisites:
  - "Site reachable at $SITE_URL with a few members, kudos and streaks"
estimated_runtime_minutes: 4
---

# Admin screens fit at 390, 768, 1024 and 1440

## Steps

### 1. No table is wider than its card
- **Action**: as admin, open Members, Streaks, Kudos moderation, Levels, Point types, API keys, Redemption store and Award points at 390, 768, 1024 and 1440px wide.
- **Expect**: no sideways scroll. Where columns do not fit, each row is a card with a label beside every value. At 1440 the tables are ordinary tables. Members (built by script) behaves the same.
- **On fail**: `assets/js/admin-tables.js` and the `is-stacked` rules in `assets/css/admin/components.css`.

### 2. Controls are even
- **Action**: on the same screens, compare buttons and fields.
- **Expect**: 40px high; row actions 36px above 1024px. The member search box and its list are the same width with a gap between them.
- **On fail**: `components.css`, "One height for every control" and "Member picker".
