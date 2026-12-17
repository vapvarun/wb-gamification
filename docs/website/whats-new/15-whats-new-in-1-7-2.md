# What's New in 1.7.2

A balance can no longer be lowered by pruning old history, times follow where each member is, and background work is lighter.

## For site owners

- Members can choose the time zone their times are shown in. See [Time Zones](../usage/190-time-zones.md).
- Weekly jobs run on your site's clock instead of UTC.
- History pruning is off by default. A setting saved as exactly 6 months by an older form is reset once to keep everything.
- The settings export no longer includes your licence key.
- Deactivating the plugin no longer cancels queued points, webhooks or emails.

## After updating

- If you send the API key as `?api_key=` in a URL, switch to the `X-WB-Gam-Key` header.
- If an integration imports events, make sure its key belongs to a user who can award points manually.
- If your licence key appeared in a settings file you shared, ask support to reissue it.

## For developers

- AI and automation abilities now work with one method each; `end-challenge` uses `DELETE`. See [Abilities](../developer-guide/220-abilities.md).
- REST and webhook dates gain `_iso` fields.
- New filters: `wb_gam_display_timezone`, `wb_gam_weekly_job_slot`, `wb_gam_allow_query_api_key`, `wb_gam_prune_protected_actions`. See [Filters Reference](../developer-guide/130-filters-reference.md).
