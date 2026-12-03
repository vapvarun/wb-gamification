# Public Profile Pages

WB Gamification ships member profile pages at `/u/{user_login}` - sharable, OG-tagged, member-controllable, search-engine-friendly. Use them for social proof, recruiting, or just to give members something to be proud of.

## What's On a Profile

Each public profile shows:

- **Member name + avatar**
- **A stats line**: total points, badge count, current level (e.g. "1,240 Points · 6 badges · Contributor")
- **Their badge showcase** (the same [Badge Showcase](30-badge-sharing.md) grid you can place elsewhere)
- **Their last 10 points-history events**, shown only to the member and to administrators. Visitors and other members see the stats line and badges without the history, and no log-in prompt.

The browser tab shows the member's display name. That is the whole page - there is no separate streak, challenges, top-actions or kudos section, and no bio or social-links field. If you want more on a member's public page, place additional Gamification blocks on your own theme template; the plugin's own `/u/{user_login}` page renders only the sections above.

## Privacy Controls

As of 1.5.2 public profiles are **on by default (opt-out)**. Three layers:

1. **Site-wide setting** - admin can disable public profiles entirely (**Gamification > Experience > Profiles and habits**). This kill switch always wins.
2. **Member preference** - each member can opt out by setting the per-user `wb_gam_profile_public` flag to `0`. An unset/empty value means public.
3. **Per-section toggles** - a member can show their badges but hide their streak, etc.

By default, when public profiles are enabled site-wide, each member's profile is **visible** until they explicitly opt out. (Before 1.5.2 the per-user flag was opt-IN, but no member-facing UI ever wrote it, so every `/u/` profile returned 404 - that is fixed in 1.5.2.) The owner of a profile and administrators (`manage_options`) can always view it regardless of the flag.

The `wb_gam_profile_publicly_visible` filter (`bool $visible, int $user_id`) lets a site override visibility per member - see the [Filters reference](../developer-guide/130-filters-reference.md).

A profile that is opted out (per-user flag `0`) shows a short page that says "This profile is private", with no name, avatar or stats, and asks search engines not to index it. A username that does not exist shows exactly the same page, so the URL never reveals whether an account exists.

## URL Structure

There is one profile page per member. It always shows the full page above; there is no `/badges`-only or per-year variant. The address uses `user_login` (the WordPress login name), which is stable - WordPress core does not allow username changes, so the link never breaks.

- **Pretty permalinks** (any setting except Plain): `/u/{user_login}`. The `u` prefix is configurable under **Gamification > Experience > Profiles and habits > Slug base**; re-save Permalinks after changing it.
- **Plain permalinks**: the page works too, at the plain query address the plugin builds for you. Every profile and badge-share link the plugin prints uses the right form for your setting, so no link points at a page that doesn't exist.

## Theme Header and Footer

The profile page and the badge share page use your theme's own header and footer. On block themes (such as Twenty Twenty-Five) the plugin draws the theme's header and footer template parts; on classic themes it uses the theme's regular header and footer. Either way the page looks like the rest of your site.

## SEO + Social

Each profile page renders:

- **Open Graph tags** - `og:title`, `og:description`, `og:url`, `og:type` (profile) and `og:image`, which is the member's avatar
- **Twitter Card** - a summary card
- **Schema.org JSON-LD** - a `Person` with the member's name, avatar, page address and the same description
- **Canonical URL** - points to the profile page so duplicate-content scoring stays clean

The description reads, for example, "Sam has earned 1,250 points, 8 badges, and reached Contributor." If the member unticked "Show my level and points on my profile", the share preview shows the badge count only, the same as the page itself, so their points and level are never shown to other people or to search engines.

## BuddyPress Coexistence

If BuddyPress is active, the profile URL `/members/{user}/` continues to work for the BP profile. The WB Gamification profile at `/u/{user}/` is a separate, complementary surface - admins choose which to feature in their navigation.

## Configuration

**Gamification > Experience > Profiles and habits** > Public profile pages.

| Setting | Default |
|---|---|
| Enabled site-wide | On |
| Default per-member visibility | On (members opt out explicitly; owner + admins always view) |
| Show badges | On (when profile is public) |
| Show streak | On |
| Show challenges | On |
| Show top actions | On |
| Show kudos | Off |
| Show bio | On (when member fills it) |
| OG image generator | On |

## See Also

- **[Privacy](200-privacy.md)** - full GDPR export and erasure behavior
- **[Year Recap](140-year-recap.md)** - shareable per-year recap that uses the same opt-in flag
- **[Badge Sharing](30-badge-sharing.md)** - sharable URL per badge with OG image
