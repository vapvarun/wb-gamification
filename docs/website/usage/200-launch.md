# Launch: Live and Not live

Go to **Gamification > Overview**. While your site is not live, a **Not live yet** card sits at the top.

Use this to set up and test on a running community before members see anything. Added in 1.7.2.

## What each state means

| | Members | Administrators and staff |
|---|---|---|
| **Not live** | Earn nothing. See nothing from WB Gamification: no Hub, leaderboards, blocks, profile or badge pages, toasts, emails, feed posts or webhooks. | Earn and see everything, so you can test. |
| **Live** | Everything works as normal. | Everything works as normal. |

Staff means anyone with an administrator role or one of the Gamification permissions under **Members > Access**.

## When a site starts Not live

- A brand-new install starts Not live. Finishing the Setup wizard with **Launch gamification** opens it.
- A site that updates from an earlier version stays Live. An update never hides anything.

## Launch

1. Click **Launch** on the Overview card. Members can now earn and see rewards from this moment. Activity from before launch is not paid back.
2. To start from zero, click **Clear test data and launch**. This deletes all points, badges earned and streaks (the same as **Tools > Reset member progress**) and keeps your settings, badges, levels and rules. It cannot be undone.

## Close it again

Send `POST /wp-json/wb-gamification/v1/tools/launch` with `{"live": false}` as an administrator. Nothing is deleted.

## For developers

- Option: `wb_gam_live` (`'1'` live, `'0'` not live, absent means live). It is not part of settings export or import.
- `wb_gam_is_live()` tells another plugin whether to show gamification data. Use it instead of re-implementing the rule.
- Action `wb_gam_launch_changed( bool $live )` fires when the state changes.
- While Not live, every `wb-gamification/v1` route answers non-staff with `403 wb_gam_not_live`, and awards by hook are skipped for non-staff.
