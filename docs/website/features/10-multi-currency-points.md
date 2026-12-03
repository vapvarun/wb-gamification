# Multi-Currency Points

WB Gamification supports multiple distinct point currencies running on the same site. Use this to model real-world economies that don't reduce to a single number - coins for in-game purchases, XP for level progress, reputation for moderation privileges, etc.

## When to Use Multiple Currencies

Single currency (the default) covers most communities. Use multiple currencies when:

- You want a **separate XP track** for level progression that's not affected by every action ("only forum participation counts toward leveling")
- You're running a **game economy** with spendable coins (redeem at the store) and unspendable rep (drives ranking)
- You want **distinct leaderboards** per currency ("Top contributors" vs "Top spenders")
- Each integration has its **own scale** ("LearnDash coursework points" vs "WooCommerce loyalty points")

## How Currencies Work

Each currency has:

- **Slug** - a short identifier (`coins`, `xp`, `reputation`)
- **Display name** - shown in member-facing UIs ("250 Coins")
- **Name for one** - optional singular ("1 Coin"); leave it blank for names that read the same at any amount, like XP or Karma
- **Symbol** - optional prefix (`⭐`, `🪙`, `💎`)
- **Icon** - optional Lucide icon name; each balance shows its own currency's icon in the members directory, the profile, the leaderboard, the status bar and the Member Points block
- **Default flag** - exactly one currency is the site default; if action manifests don't specify, this is what they award

The default site has one currency: `points`, named Points / Point. To add more, go to **Gamification > Earning > Point types** and create them. To rename a currency (including the default), or change its description or icon, use **Edit** on its row. The icon shows next to the name in the table.

Renaming the default currency renames it everywhere members read it: the Hub ("ways to earn Stars", "Your recent Star activity"), the points, level, leaderboard, streak, history, recap and submission blocks, toasts and emails. Set both the display name and the name for one, so a single unit reads correctly too (otherwise one Star shows as "1 Point").

Once created, you can:

- **Assign a currency to actions** - set `point_type` on the action manifest entry
- **Assign a currency to redemption rewards** - store catalogs can be currency-scoped
- **Configure conversions** - let members convert one currency to another (e.g. "10 XP = 1 coin")

## Member Surface

Members see their balances:

- **Member Hub block** - a tile per currency, with the configured symbol and label
- **Member Points block** - accepts a `type` parameter to show a specific currency
- **Leaderboard block** - same `type` parameter for currency-scoped rankings
- **Points History block** - shows the currency next to each event, color-coded

If your site uses one currency, none of this UI changes - currency labels are hidden when there's only one.

## Currency Conversions

Conversions let a member trade one currency for another. Common patterns:

- **XP → coins** - "spend your XP on store rewards"
- **Reputation → privileges** - "unlock moderation tools at 1000 rep"
- **Currency rebalancing** - admin migrates a community from `points` to `xp`

Each conversion is configured in **Gamification > Earning > Conversions** with:

- Source currency + target currency
- Conversion rate (`from` per `to`, e.g., `10 → 1`)
- Whether members can self-convert or only admins
- Optional minimum balance to convert (anti-spam)

Before a member confirms a conversion, the preview shows exactly what they will receive after the rate and any rounding, so the result never differs from the preview.

Conversions are **atomic**: the source debit and target credit happen in a single MySQL transaction with a row-level lock on the user's balance row. If the operation fails midway, both rows roll back. The same `event_id` links the two ledger rows so audit trails show the conversion as a coupled pair.

## Action Configuration

Set the currency for an action via the action manifest entry:

```php
'wp_publish_post' => array(
    'label'       => 'Publish a post',
    'category'    => 'wordpress',
    'default_points' => 10,
    'point_type'  => 'xp',  // <-- award XP, not the default currency
),
```

If `point_type` is omitted, the action awards the site default currency.

The site owner can override per-action in **Gamification > Earning > Actions and points** - change the **Currency** dropdown next to each action's point value (shown once you have more than one currency). The award lands in the currency you pick, and saving the tab does not switch actions off. Deleting a currency clears the choice on every action that used it; those actions go back to the currency their manifest sets, or the default currency.

## Materialised Totals

Each member has a row in `wb_gam_user_totals` per currency. The leaderboard, hub, and member-points blocks read this materialised view rather than aggregating the ledger on every request - sub-100ms response even with millions of rows in `wb_gam_points`.

## Privacy

Currencies inherit the same export/erasure rules as the default points engine. All balances per currency export with the user's data and are erased on deletion.

## Configuration

**Gamification > Earning > Point types** and **Gamification > Earning > Conversions**.

| Setting | Default |
|---|---|
| Currencies | `points` (default, no symbol) |
| Default currency | `points` |
| Auto-convert on redemption | Off |
| Show currency labels in single-currency mode | Off |

## Developer Integration

If your plugin awards points, declare the currency in your manifest:

```php
return array(
    'actions' => array(
        'my_action' => array(
            'label' => 'Custom action',
            'default_points' => 5,
            'point_type' => 'coins',  // optional, defaults to site default
        ),
    ),
);
```

Or, when calling the helper directly:

```php
wb_gam_award_points( $user_id, 'my_action', array(
    'point_type' => 'coins',
) );
```

See [Manifest Files](../developer-guide/30-manifest-files.md) for the full manifest spec.

## See Also

- **[Points](00-points.md)** - single-currency basics
- **[Leaderboard](90-leaderboard.md)** - currency-scoped rankings
- **[Redemption Store](110-redemption-store.md)** - currency-scoped reward catalogs
- **[Helper Functions](../developer-guide/40-helper-functions.md)** - `wb_gam_award_points` API
