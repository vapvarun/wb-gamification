# wppqa baseline - 2026-12-23

Branch `1.7.3`. Static checks, run on the repo with the wp-plugin-qa MCP.

| Check | Passed | Failed | Skipped |
|---|---:|---:|---:|
| `plugin_dev_rules` | 5 | 4 in bundled Action Scheduler, **0 in plugin code** | 0 |
| `rest_js_contract` | 17 | **0** | 0 |
| `wiring_completeness` | 0 | **0** | 1 |
| `template_contract` | 0 | **0** | 1 |

The four high findings are in `libs/woocommerce/action-scheduler/` (bundled unmodified): the same files as the
2026-11-17 baseline. Warnings, not failures: admin buttons of 34 and 36 px in `assets/css/admin/components.css`,
and five breakpoints.

wiring_completeness and template_contract are skipped by design: settings render through blocks and `src/Admin/`.

WordPress.org Plugin Check on the built zip (Docker, WordPress 7.2): 0 errors in `src/`, `integrations/` and
`wb-gamification.php`.
