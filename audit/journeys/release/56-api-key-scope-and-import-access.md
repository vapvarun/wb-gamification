---
journey: api-key-scope-and-import-access
plugin: wb-gamification
priority: critical
roles: [administrator, manager]
covers: [api-key-scope, query-api-key, cors-key-header, events-import-capability, metadata-control-keys]
prerequisites:
  - "Site reachable at $SITE_URL"
  - "WP-CLI available from the site root"
estimated_runtime_minutes: 5
---

# An API key stays inside this plugin; importing needs the award cap

A key acts as the admin who created it. Before 1.7.2 it authenticated whenever the URL merely contained
`wb-gamification/v1`, so it reached every route in WordPress. `/events/import` was open to the roster role and
accepted `_import` and `points` in request metadata.

## Steps

### 1. Key works on the plugin, not elsewhere
- **Action**: create a key (`ApiKeyAuth::create_key`), then curl with `-H "X-WB-Gam-Key: $K"`: `/wp-json/wb-gamification/v1/members/1/points`, `/wp-json/wp/v2/users?context=edit&x=wb-gamification/v1`, `/?rest_route=/wp/v2/users&x=wb-gamification/v1`.
- **Expect**: 200, 403 `wb_gam_api_key_scope`, 403 `wb_gam_api_key_scope`.
- **On fail**: `ApiKeyAuth::restrict_to_plugin_routes()`.

### 2. A key in the URL is ignored
- **Action**: curl the plugin route with `?api_key=$K` and no header.
- **Expect**: not 200 (403, no key read). With `add_filter( 'wb_gam_allow_query_api_key', '__return_true' )` it returns 200.
- **On fail**: `ApiKeyAuth::get_key_from_request()`.

### 3. A browser on another origin can send the key
- **Action**: from a page on another origin, `fetch()` `/wp-json/wb-gamification/v1/capabilities` with the `X-WB-Gam-Key` header.
- **Expect**: the preflight lists `X-WB-Gam-Key` in `Access-Control-Allow-Headers` and the request returns 200.
- **On fail**: `ApiKeyAuth::allow_key_header()`.

### 4. Import needs `wb_gam_award_manual`
- **Action**: as a user holding only `wb_gam_manage_members`, POST `/events/import`; as one holding `wb_gam_award_manual`, POST with `metadata: { _import: 1, points: 99999 }` and row `points: 7`.
- **Expect**: 403; then 200 and the member gains 7, never 99999; stored metadata has neither key.
- **On fail**: `EventsController::import_permissions_check()`, `sanitize_metadata()`.

## Pass criteria

1. A key never reaches a route outside `/wb-gamification/v1`, including batch sub-requests.
2. The key is read from the header only unless the site opts in.
3. A cross-origin request with the key header succeeds.
4. Import needs the award cap, and clients cannot set engine control keys.
