---
journey: launch-switch
plugin: wb-gamification
priority: critical
roles: [administrator, subscriber, anonymous]
covers: [10582122699, wb_gam_live, wb_gam_is_live]
estimated_runtime_minutes: 6
---

# Live / Not live

## Steps

### 1. Update from 1.7.1 stays Live
- **Action**: upgrade a 1.7.1 site; `wp option get wb_gam_live`.
- **Expect**: option absent; every surface works as before.

### 2. Fresh install starts Not live
- **Action**: activate on an empty site; `wp option get wb_gam_live`.
- **Expect**: `0`. Overview shows "Not live yet".

### 3. Not live, as each role
- **Action**: `wp option update wb_gam_live 0`. As guest, subscriber and administrator open: Hub page, `/u/<member>/`, a badge share URL, a page with a leaderboard block, `GET /wb-gamification/v1/leaderboard`; award a post as each role.
- **Expect**: guest and subscriber get "Rewards are not open yet", a private profile, empty blocks, 403 `wb_gam_not_live`, no points. Administrator sees and earns everything. No email, webhook or feed post goes out.

### 4. Launch
- **Action**: Overview > Launch; then repeat step 3 as subscriber.
- **Expect**: everything works; no pop-up flood. "Clear test data and launch" empties points and badges first.

### 5. Export does not carry the switch
- **Action**: export settings.
- **Expect**: no `wb_gam_live` in the file.

### 6. Profile and share pages identify as the Hub page (card 10584751872)
- **Action**: with Yoast on, then off, open `/u/<member>/` and a shared badge URL; read title, canonical, og:url and the body class.
- **Expect**: own title, exactly one canonical and one og:url (the page's own), body class `page-id-<hub>`, layout unchanged. A page builder or theme template set on the Hub page applies (needs Elementor Pro, Divi or Bricks to check).

### 7. While Not live, nothing is polled for members
- **Action**: Not live, logged in as a subscriber: open any page, watch the network tab for 30 seconds.
- **Expect**: no toast, realtime or SSE script loaded; no `members/me/toasts/ack` or heartbeat requests.

### 8. Private and unknown profiles, with Yoast on
- **Action**: open `/u/nobody-x/` and, while Not live, `/u/<member>/`.
- **Expect**: the page's own title and no home-page canonical or og:url.
