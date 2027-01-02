# Redemption Store

The Redemption Store lets members spend their accumulated points on rewards you define. It closes the loop on your points economy - points become worth something tangible, which increases the motivation to earn them.

## Creating a Reward Item

1. Go to **Gamification > Rewards > Redemption store** and use the reward form.
2. Enter a **title** and **description** visible to members.
3. Set the **points cost** required to redeem.
4. Choose a **reward type**:

| Reward Type | What It Does |
|---|---|
| `discount_pct` | Generates a percentage-off coupon code |
| `discount_fixed` | Generates a fixed-amount coupon code |
| `custom` | You define the fulfillment manually |

5. Under **Stock**, pick **Unlimited**, or **Limited to** and enter how many are left. When a limited reward reaches zero it shows as sold out.
6. Set **Status** to **Active** to show the reward in the store, or **Inactive** to keep it hidden while you prepare it.
7. Click **Publish**.

## How Members Redeem

As soon as one reward is active, members see a **Redemption store** card on the Gamification page. It lists the rewards, their balance and what they redeemed before. You can also put the store on any other page with the `[wb_gam_redemption_store]` shortcode, or read it through the REST endpoint `GET /wp-json/wb-gamification/v1/redemption/items`. When they redeem an item, the `RedemptionController` deducts the points cost and creates a transaction record.

For discount reward types, a WooCommerce coupon code is generated automatically and shown to the member. For `custom` rewards, you handle fulfillment manually and mark the redemption as fulfilled in the admin. The member then gets a **Reward ready** email (see [Email Notifications](../usage/170-email-notifications.md)). The member reads that the site team will arrange the reward. If the redemption email is on for them, the message points to their email instead.

## Transaction Log

Every redemption is recorded with the member ID, reward ID, points spent, timestamp, and fulfillment status. View the log at **Gamification > Rewards > Redemption store**, in the **Recent Redemptions** card.

## Stock Management

Stock counts down by one on each successful redemption. A reward set to **Unlimited** never runs out. You can change stock at any time from the reward edit screen: switching to **Unlimited** removes the count, and entering 0 marks the reward sold out.

Inactive rewards never appear in the member store and cannot be redeemed.
