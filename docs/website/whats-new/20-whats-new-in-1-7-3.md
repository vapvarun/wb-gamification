# What's New in 1.7.3

Your AI assistant can now run the Gamification admin screens for you, and several REST updates no longer reset fields you left out.

## For site owners

- An AI assistant connected to your site can set up the plugin, change its settings and manage levels, badges, currencies, rewards, submissions, members and webhooks. It works for administrators only.
- You can fill a test site with demo content (members, points, badges, levels, kudos and challenges) and remove it again. See [Abilities](../developer-guide/220-abilities.md).
- Joining a course or a group no longer earns the "Activate a membership" points. Only plans and subscriptions do.
- A badge given for a past day expires counting from that day.
- Points are no longer recorded again for a member who has just been deleted.
- How to earn says only what earns points.

## After updating

- If an integration used abilities as a member who is not an administrator, change it to the REST API. Abilities now need an administrator.
- If an integration sends challenges or multipliers with an unknown action, or with an end before the start, it now gets an error instead of a saved record.

## For developers

- Ability lists answer 10 rows at a time, with the total and the address of the admin screen that has the whole list.
- Updating a rule, a currency or a conversion through the REST API keeps the fields you leave out.
- Setting one role's staff permissions leaves the other roles as they are. A mistyped role or permission is refused and changes nothing. See [REST: Admin and Webhooks](../developer-guide/180-rest-admin-webhooks.md).
