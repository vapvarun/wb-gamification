# REST API Overview

WB Gamification ships a full REST API under a single namespace. Every endpoint in this guide lives beneath that base URL.

## Base URL

```
/wp-json/wb-gamification/v1/
```

A full machine-readable spec is served at the namespace root:

```bash
curl https://example.com/wp-json/wb-gamification/v1/
```

## Authentication

Two authentication methods are supported. Public read endpoints (catalogs, leaderboard, OG share pages, OpenBadges credentials, the capabilities discovery endpoint) need no credentials at all.

| Method | How | When to use |
|--------|-----|-------------|
| Cookie + nonce | Standard `X-WP-Nonce` header | Same-site JavaScript requests |
| API key | `X-WB-Gam-Key` header (plugin routes only) | Remote sites, mobile apps, Zapier/Make |

See [Cross-Site API](90-cross-site-api.md) for API key creation and remote site setup.

### Cookie and nonce (same-site JS)

```bash
curl https://example.com/wp-json/wb-gamification/v1/members/42 \
  -H "X-WP-Nonce: YOUR_NONCE" \
  --cookie "wordpress_logged_in_xxx=..."
```

### API key (remote)

```bash
curl https://example.com/wp-json/wb-gamification/v1/leaderboard \
  -H "X-WB-Gam-Key: YOUR_API_KEY"
```

A key reaches `/wb-gamification/v1` only, and only through the header. See [Cross-Site API](90-cross-site-api.md) for the opt-back-in filter.

## List Envelope Shape

Paginated list endpoints return a count plus the rows for the current page. The total count is also exposed in response headers so clients can build pagination without parsing the body.

| Header | Meaning |
|--------|---------|
| `X-WP-Total` | Total number of rows across all pages |
| `X-WP-TotalPages` | Total number of pages at the current `per_page` |

Standard list query parameters:

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `page` | int | 1 | Page number |
| `per_page` | int | 20 | Rows per page (max 100) |

Example list body (points history):

```json
{
  "total": 1250,
  "history": [
    {
      "id": 99,
      "event_id": "uuid",
      "action_id": "publish_post",
      "points": 10,
      "object_id": 55,
      "created_at": "2026-03-18 12:00:00"
    }
  ]
}
```

All `*_at` values are UTC `Y-m-d H:i:s` (since 1.6.5). Convert to the viewer's or the site's time zone for display.

## Error Format

All errors use the standard WordPress REST error envelope.

```json
{
  "code": "rest_forbidden",
  "message": "You do not have permission to manage points.",
  "data": { "status": 403 }
}
```

| Status | Meaning |
|--------|---------|
| 400 | Bad request. Missing or invalid parameters |
| 401 | Not authenticated |
| 403 | Insufficient capability |
| 404 | Resource not found |
| 410 | Gone. Credential has expired |
| 422 | Unprocessable. Business rule violation (e.g. kudos daily limit) |

## Discovery

Machine-readable endpoints for AI agents, SDK generators, and API explorers.

| Method | Endpoint | Permission |
|--------|----------|------------|
| `GET` | `/abilities` | Public |
| `GET` | `/openapi.json` | Public |

### GET /abilities

Lists every gamification ability the WP Abilities API (6.9+) exposes, with its label, description, endpoint, HTTP methods, parameters, and auth level. On WP versions without the Abilities API this route is the only way to discover the same catalog; each ability proxies to its documented REST route under the hood, so calling an ability enforces that route's own permission check.

```bash
curl https://example.com/wp-json/wb-gamification/v1/abilities
```

```json
{
  "plugin": "wb-gamification",
  "version": "1.6.5",
  "description": "Complete gamification engine for WordPress - points, badges, levels, leaderboards, challenges, streaks.",
  "abilities": {
    "wb-gamification/read-leaderboard": { "label": "Read gamification leaderboard", "endpoint": "https://example.com/wp-json/wb-gamification/v1/leaderboard", "methods": [ "GET" ], "auth": "none" }
  }
}
```

#### The abilities

Each ability runs through the REST route named in its `endpoint`, so that route's permission check applies. Run one with `POST /wp-json/wp-abilities/v1/abilities/{name}/run` and `{ "input": { ... } }`, or `GET` for a read with no input.

| Who | Ability | What it does |
|---|---|---|
| Anyone | `read-leaderboard`, `read-badges`, `read-actions`, `read-levels`, `list-rewards` | Read the boards and catalogs |
| Anyone (own data when logged in) | `read-member`, `read-member-points`, `read-member-level`, `read-member-badges`, `read-member-streak`, `read-challenges` | A member's standing. Leave `id` out to read your own. A member who unticked "Show my level and points" is never shown to another viewer (admins excepted) |
| Member | `read-member-history`, `read-my-rank`, `read-my-kudos`, `read-my-redemptions` | Your points history (paged), rank, kudos and redemptions |
| Member | `manage-my-visibility` | Read or change: show my level and points, stay off leaderboards, notification mode |
| Member | `give-kudos`, `submit-event` | Recognise another member; report an action |
| Member | `redeem-reward` | Spend points on a reward (destructive) |
| Owner (`wb_gam_award_manual`) | `award-points`, `deduct-points` | Give or take points (`points`), with a `note` saying why (required to take). Up to 10,000 points per member in one call. The note shows in the member's history and in Recent Manual Awards |
| Owner (`wb_gam_manage_badges`) | `manage-badges`, `award-badge` | Edit badges; give one by hand |
| Owner (`wb_gam_manage_rules`) | `set-action` | Switch an action on or off, set its points, type and limits; `DELETE` restores defaults. The answer includes `previous` so the change can be undone |
| Owner (`wb_gam_manage_challenges`) | `create-challenge`, `end-challenge` | Start or delete a challenge |
| Administrator | `manage-api-keys` | Create, list, revoke and delete API keys |

Owner abilities follow Staff permissions: a role you grant the capability to can run them too.

### GET /openapi.json

Auto-generates a full OpenAPI 3.0.3 specification from every registered route on this namespace, including schemas and argument definitions. Public and unauthenticated so Swagger UI, Postman, and AI agents can import the API surface directly. See [Getting Started](00-getting-started.md) for where this fits in the SDK/tooling workflow.

```bash
curl https://example.com/wp-json/wb-gamification/v1/openapi.json
```

## Making a Request

A complete authenticated read against a member profile:

```bash
curl https://example.com/wp-json/wb-gamification/v1/members/42 \
  -H "X-WP-Nonce: YOUR_NONCE" \
  --cookie "wordpress_logged_in_xxx=..."
```

```json
{
  "id": 42,
  "display_name": "Jane Smith",
  "points": 1250,
  "level": { "id": 3, "name": "Contributor", "progress_pct": 75 },
  "badges_count": 8
}
```

From here, the API is split across focused reference pages:

- [Members, Points, Point Types, Conversions](150-rest-members-points.md)
- [Badges, Levels, Leaderboard, Recap](160-rest-badges-levels.md)
- [Challenges, Community Challenges, Kudos, Submissions, Redemption](170-rest-challenges-kudos.md)
- [Admin: Rules, Webhooks, API Keys, Actions, Capabilities](180-rest-admin-webhooks.md)
