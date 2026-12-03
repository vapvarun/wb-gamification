# Outbound Webhooks

![The Webhooks admin screen](../images/webhooks.webp)

Outbound Webhooks let WB Gamification send real-time event data to external services like Zapier, Make (formerly Integromat), or n8n. Each time a qualifying event fires on your site, the `WebhookDispatcher` sends a signed HTTP POST to your configured endpoint.

## Supported Events

| Event | When It Fires |
|---|---|
| `points_awarded` | Any time a member earns points |
| `badge_earned` | A badge is awarded to a member |
| `level_changed` | A member moves to a new level |
| `streak_milestone` | A member hits a streak milestone |
| `challenge_completed` | An individual challenge is completed |
| `kudos_given` | A member gives kudos to another member |

## Creating a Webhook

1. Go to **Gamification > Tools > Webhooks** and find the **Add webhook** form.
2. Enter the **destination URL** (your Zapier webhook URL, Make webhook, etc.).
3. Check the **events** you want this endpoint to receive.
4. Click **Save**. A secret you type must be at least 16 characters. If you left **Secret** blank, the plugin generates one and shows it once at the top of the page with a **Copy** button. Add it to the receiving site straight away: it is not shown again. To change it, delete the webhook and add it again.

The destination must be a public `https://` address. WB Gamification refuses an address that is not https, a host it cannot find, and any address that points at your own server or a private network. The reason shows right under the field that caused it, so you can correct it and save again. Deliveries use WordPress's safe request, so a webhook cannot reach internal services.

A webhook keeps the active setting you choose. Editing a paused webhook does not turn it back on.

You can create multiple webhooks for different destinations or event subsets.

## Payload Format

Each POST request sends a JSON body:

```json
{
  "event": "points_awarded",
  "user_id": 42,
  "data": { ... },
  "timestamp": 1700000000
}
```

The exact `data` keys vary by event type.

## Verifying Signatures

Every request includes an `X-WB-Gam-Signature` header. The value is an HMAC-SHA256 hash of the raw request body, signed with the webhook's secret key.

To verify in your receiving application:

```php
$signature = hash_hmac( 'sha256', $raw_body, $secret_key );
// Compare with the X-WB-Gam-Signature header value.
```

Always verify signatures before processing webhook data. Reject any request where the signature does not match.

## Admin Management

View all registered webhooks, their last delivery status, and recent delivery logs at **Gamification > Tools > Webhooks**. You can pause, edit, or delete any webhook from this screen. Deleting asks you to confirm, then removes the row at once; when you delete the last webhook, the empty state shows again.
