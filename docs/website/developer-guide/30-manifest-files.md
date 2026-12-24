# Manifest Files

## How Manifests Work

Any WordPress plugin can award gamification points without depending on WB Gamification at runtime. Create a file named `wb-gamification.php` in your plugin's root directory. The file returns a plain PHP array. WB Gamification discovers and loads it automatically at `plugins_loaded` priority 5 - before any hooks fire.

If WB Gamification is not installed, your manifest file is simply never loaded. No dependency errors, no fatal calls.

## File Location

```
your-plugin/
├── your-plugin.php        (main plugin file)
└── wb-gamification.php    (gamification manifest)
```

## Manifest Structure

```php
<?php
/**
 * WB Gamification manifest for My Plugin.
 *
 * This file is auto-discovered by WB Gamification at plugins_loaded priority 5.
 * It is safe to ship in the free version - WB Gamification is an optional dependency.
 */
return [
    'plugin'   => 'my-plugin',          // Used in Registry collision reports.
    'version'  => '1.0.0',              // Your plugin version (informational).
    'triggers' => [
        // Each array in 'triggers' is a gamification action definition.
        [
            'id'                  => 'my_plugin_action',
            'label'               => 'Did Something',
            'description'         => 'Awarded when a member does something in My Plugin.',
            'hook'                => 'my_plugin_action_hook',
            'user_callback'       => function( $user_id, $data ) { return $user_id; },
            'metadata_callback'   => function( $user_id, $data ) { return [ 'item_id' => $data->id ]; },
            'default_points'      => 10,
            'category'            => 'my_plugin',
            'icon'                => 'icon-star',
            'repeatable'          => true,
            'cooldown'            => 3600,
            'daily_cap'           => 5,
            'async'               => false,
            'standalone_only'     => false,
            'requires_buddypress' => false,
        ],
    ],
];
```

## Trigger Field Reference

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `id` | string | Yes | Unique action identifier. Use `plugin_name_action` format to avoid collisions |
| `label` | string or closure | Yes | What the member does, as an imperative ("Create a post", "Get a listing approved"), shown in the earning guide, challenges and the admin actions list. A manifest loads before `init`, so pass `static fn(): string => __( 'Create a post', 'your-domain' )` and it is translated when read; a plain string works too |
| `done_label` | string or closure | No | The same action once done ("Created a post"), shown in points history, toasts and the year recap. Without it they show `label`. Since 1.7.3 |
| `description` | string or closure | No | Longer description shown in tooltips. Same rule as `label` |
| `hook` | string | Yes | WordPress action hook name to listen on |
| `user_callback` | callable | Yes | Receives the hook arguments. Must return the WordPress user ID to award points to |
| `metadata_callback` | callable | No | Receives the hook arguments. Returns an array merged into event metadata (available in `wb_gam_points_for_action` filter) |
| `once_per_object` | callable | No | Receives the hook arguments. Returns an object ID, such as a lesson or quiz. A member earns this action once per object, so a retake earns nothing |
| `reverse_on` | array | No | Hook name => callable that receives that hook's arguments and returns the removed object ID (or IDs, or `0` to skip). When the content is trashed, rejected or deleted, the award for it is taken back once. Needs `once_per_object` and `async => false`. Added in 1.6.8 |
| `penalty` | bool | No | The action takes points away: its points setting is the amount taken, a positive number. It never takes a balance below zero, no multiplier applies, no badge or level-up fires, and a `reverse_on` gives the points back (exactly what was taken). Penalties are left out of the earning guide. |
| `restore_on` | array | No | Same shape as `reverse_on`, for hooks that bring the content back (untrash, unspam). Gives back exactly the award that was taken. Added in 1.6.8 |
| `permanent` | string | One of this or `reverse_on` | Why the award is never taken back, for milestones such as a course completed, a quiz passed or a sign-up. Every trigger declares its exit: `reverse_on` for anything that can be removed, `permanent` for what cannot. Added in 1.6.8 |
| `owner_callback` | callable | No | Receives the hook's arguments and returns the user ID that owns the content (the post's author for a reaction, the poll's creator for a vote). When it is the member being paid, the award is skipped with reason `own_content`. Added in 1.6.8 |
| `object_date` | callable | No | Receives the object ID and returns when the content was created, as a UTC `Y-m-d H:i:s` string. Content created before the site updated to 1.6.8 counts as already paid and never pays again. Use `\WBGam\Engine\Registry::post_object_date()` for WordPress posts; comment manifests get it from `Registry::comment_object_hooks()`. Added in 1.6.8 |
| `default_points` | int | Yes | Default points awarded. Admins can override this in the settings UI |
| `category` | string | No | Category slug for grouping in the admin UI (e.g. `buddypress`, `woocommerce`) |
| `icon` | string | No | Lucide icon class (e.g. `icon-heart`), shown on the member-facing How to Earn cards. A `dashicons-*` class also renders. |
| `repeatable` | bool | No | Whether the action can be awarded more than once. Default `true` |
| `cooldown` | int | No | Minimum seconds between repeated awards for the same user. `0` = no cooldown |
| `daily_cap` | int | No | Maximum awards per calendar day per user. `0` = unlimited |
| `async` | bool | No | Route through Action Scheduler instead of processing synchronously. Use for high-volume events |
| `standalone_only` | bool | No | Set `true` to skip this trigger when BuddyPress is active (because BP's own hooks cover the same event better) |
| `requires_buddypress` | bool | No | Set `true` to only register this trigger when BuddyPress is active |

## Complete Working Example

This example awards points when a member submits a contact form in a fictional forms plugin, with a daily cap and metadata enrichment:

```php
<?php
return [
    'plugin'   => 'my-forms-plugin',
    'version'  => '2.1.0',
    'triggers' => [
        // Award points for submitting any form.
        [
            'id'              => 'my_forms_submission',
            'label'           => 'Submitted a Form',
            'description'     => 'Awarded each time a member submits a form.',
            'hook'            => 'my_forms_submission_complete',
            'user_callback'   => function( $form_id, $user_id ) {
                return (int) $user_id;
            },
            'metadata_callback' => function( $form_id, $user_id ) {
                return [ 'form_id' => (int) $form_id ];
            },
            'default_points'  => 5,
            'category'        => 'forms',
            'icon'            => 'icon-message-square',
            'repeatable'      => true,
            'cooldown'        => 0,
            'daily_cap'       => 3,
            'async'           => false,
        ],

        // Award a one-time bonus for the first form submission.
        [
            'id'              => 'my_forms_first_submission',
            'label'           => 'First Form Submission',
            'description'     => 'One-time bonus for a member\'s very first form submission.',
            'hook'            => 'my_forms_submission_complete',
            'user_callback'   => function( $form_id, $user_id ) {
                return (int) $user_id;
            },
            'default_points'  => 25,
            'category'        => 'forms',
            'repeatable'      => false,   // Only once per member.
            'cooldown'        => 0,
            'daily_cap'       => 0,
            'async'           => false,
        ],

        // BP-only trigger: award points for form submissions inside a group.
        [
            'id'                  => 'my_forms_group_submission',
            'label'               => 'Submitted a Group Form',
            'description'         => 'Awarded when a member submits a form inside a BuddyPress group.',
            'hook'                => 'my_forms_group_submission_complete',
            'user_callback'       => function( $form_id, $user_id, $group_id ) {
                return (int) $user_id;
            },
            'default_points'      => 8,
            'category'            => 'forms',
            'repeatable'          => true,
            'cooldown'            => 3600,
            'daily_cap'           => 5,
            'requires_buddypress' => true,  // Only registers when BP is active.
        ],
    ],
];
```

## Conditional Triggers: `standalone_only` and `requires_buddypress`

These two flags let you ship one manifest that works correctly in both BuddyPress and non-BuddyPress environments.

**Scenario:** Your plugin fires `my_plugin_post_published`. When WordPress is running standalone, you want to award points for it. But when BuddyPress is active, the BuddyPress `bp_publish_post` integration already covers this event more richly - so you want to skip your version.

```php
[
    'id'              => 'my_plugin_post_published_standalone',
    'hook'            => 'my_plugin_post_published',
    'standalone_only' => true,   // Skip when BuddyPress is active.
    // ...
],
[
    'id'                  => 'my_plugin_post_published_bp',
    'hook'                => 'my_plugin_post_published',
    'requires_buddypress' => true,   // Only register when BuddyPress is active.
    // ...
],
```

Both flags are stripped from the trigger before it is passed to `Registry::register_action()`.

## Registering Actions Programmatically

You can also call the PHP helper directly instead of using a manifest file. This is useful when your trigger logic is complex enough to warrant a full class:

```php
add_action( 'wb_gam_register', function() {
    wb_gam_register_action( [
        'id'             => 'my_plugin_action',
        'label'          => 'My Action',
        'hook'           => 'my_plugin_hook',
        'user_callback'  => fn( $user_id ) => $user_id,
        'default_points' => 10,
        'category'       => 'my_plugin',
        'repeatable'     => true,
        'cooldown'       => 0,
        'daily_cap'      => 0,
    ] );
} );
```

This fires after `Registry::init()` at `plugins_loaded` priority 6.

## Validation

The ManifestLoader validates every manifest and trigger at load time:

1. **Manifest must return an array.** If the file does not `return array( ... )`, it is skipped. When `WP_DEBUG` is enabled, a message is logged to `debug.log`.
2. **Each trigger must include `id`, `hook`, and `default_points`.** Missing any of these causes the trigger to be skipped with a debug log entry identifying the file and missing key.

This means you can ship a manifest confidently - malformed entries are silently ignored in production and loudly reported during development.

## Developer Hooks

### `wb_gam_manifest_paths` (filter)

Add custom directories for the manifest scanner. The ManifestLoader scans every directory in this array for `*.php` files:

```php
add_filter( 'wb_gam_manifest_paths', function ( array $paths ): array {
    $paths[] = get_stylesheet_directory() . '/gamification/';
    return $paths;
} );
```

### `wb_gam_manifests_loaded` (action)

Fires after all manifests have been loaded and validated. Receives the complete array of action definitions:

```php
add_action( 'wb_gam_manifests_loaded', function ( array $actions ): void {
    error_log( 'WB Gamification loaded ' . count( $actions ) . ' manifest actions.' );
} );
```

## Quick Start

New to manifest files? Follow the [Build Your First Integration](20-build-first-integration.md) tutorial to create a working manifest in 5 minutes.
