# AI integration (WB Gamification copy)

Synced from the portfolio standard `~/.claude/workflows/wp-ai-integration.md`, owner decision 2026-12-02.
Change the portfolio file first, then this copy.

## Today

WB Gamification makes no AI model calls. It is ready for AI through the WordPress Abilities API:
every member and owner outcome is an executable ability (`src/API/AbilitiesRegistration.php`, one table,
one loop). An AI agent on the site uses those abilities; the plugin does not call a model itself.

## Rule for any future AI feature

1. **Core client only.** Every model call goes through one seam in this plugin that calls
   `wp_ai_client_prompt()` behind `wp_supports_ai()`. Provider and key come from Settings > Connectors.
   No provider adapters, no direct provider HTTP calls, no plugin AI key. One optional Model override
   is allowed while WordPress has no model control: a dropdown of the connected provider's models, blank =
   WordPress chooses (owner, 2026-12-03).
2. **Below WordPress 7.0 or no connector:** the feature shows "Needs WordPress 7.0 and an AI provider in
   Settings > Connectors" with a link. Never a fatal, never a blank result.
3. **Only exception:** an operation core cannot do yet (embeddings, speech-to-text) makes one direct call
   that reads the key from the Connectors OpenAI connector, and moves to core once core supports it.
4. **Status and test:** the AI screen shows provider + model, a Test connection button that runs one tiny
   call through the seam and shows the provider error in plain words, and the last failure with its time.
   A failing call is recorded and shown, never swallowed.
5. **Abilities:** an AI feature that acts on site data passes this plugin's abilities to the core client
   with `using_abilities()`. A new member or owner outcome gets its ability row in the same release.

## Abilities rules (apply to every new row)

- Executes through the outcome's REST route, so the route's permission check, validation and
  sanitization run unchanged (`rest_do_request`, in process, not an HTTP call).
- `auth` names the same gate the route uses: `none`, `optional`, `required`, `admin`, or
  `cap:<plugin capability>` for delegable owner work.
- Member reads set `me_default` so an empty `id` means the current member.
- `annotations` set honestly: anything that spends or takes points is `destructive`.
- `tests/Unit/API/AbilitiesDefinitionTest.php` must keep passing (every route placeholder has an input).
