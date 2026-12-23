# POS route authorization hardening

Base: `pos/development`, `22de78696979da2735c756bc651833ee78322a4d`
Scope: authentication and authorization at the application HTTP boundary, not TLS/deployment or database configuration. All execution tests use isolated local MariaDB databases and synthetic accounts.

## Audit and design

The application enabled CI4 improved auto-routing. Its route inventory exposed 335 automatically derived method handlers, including inherited placeholder CRUD methods and internal helpers. Reports additionally mapped request-controlled wildcard captures into method names and used wildcard HTTP verbs. CI4 4.7.7 already fixes the previously documented double-encoded report routing issue; this change removes dynamic dispatch from the POS surface as a defense in depth.

- Disable automatic routing in configuration and in the route collection. Declare supported core actions in `app/Config/CoreRoutes.php` with a specific HTTP verb, a literal action name and bounded path segments. Keep the existing camel-case/lowercase URLs and optional parameter shapes, without allowing the client to select a controller or method. Remove 59 inherited placeholders/internal helper handlers that do not represent application actions. Module index aliases remain explicit.
- Replace wildcard report methods and verbs with an allowlist of known report input pages and result handlers (GET only); retain supported date/filter path shapes. Keep report-specific grants and normalize case before checking them. This does not change existing reporting scope for employees explicitly granted a report.
- Require the exact base module permission; require a related child grant for previously scoped modules, using the permission's declared module membership instead of treating multiple matching prefixes as authorization. Match requested subpermissions exactly. A missing login never acquires controller privileges.
- Resolve warehouse permissions by declared owning module and active location, not by string prefix.
- Check every original/target warehouse before editing, cancelling, discarding, suspending or reopening a saved sale; reject unavailable or disallowed documents without altering the existing register. A regular stock line cannot use the amount-entry-only total control to change its derived quantity. Restrict suspended-list visibility to the actor's own records unless the employee has the existing sales-report grant, and apply stock-location scope.
- Apply the existing receiving-location restriction to its historical edit form as well as receipt/save routes. Require access to every active item location before global item deletion, because deleting an item resets inventory across locations.
- Restrict public webhook exceptions to the exact known WhatsApp callback, not every plugin URL ending in webhook. Its controller's existing signature validation is unchanged; no outgoing messages were sent. New integrations need an explicit authentication/CSRF-exemption review.

Existing permissions for financial reads, collections, correction, cash drawer assignment, inventory, supplier liabilities, pricing, office settings and report exports are preserved; no role is granted new financial privileges by this work. Accounting calculations, schema and stored data are unchanged. No migration is needed. New core controller methods require an explicit route; new public plugin callbacks require exact reviewed filter exceptions.

## Verification

- `php spark routes`: core declarations are GET/POST only; no auto-route entries, wildcard HTTP verb, or request-selected method. Before: 335 auto-derived handlers; after: 276 of them deliberately mapped and 59 internal/stub handlers no longer exposed. The configured core inventory contains 526 concrete method/URI registrations (including aliases and argument arities).
- `tests/Config/RouteSecurityTest.php` guards explicit route dispatch; model and controller tests verify exact module grants, forged amount-entry controls, and cross-location sale editing/resuming.
- `tools/acceptance/pos-route-authorization.py` verifies real HTTP requests from anonymous users, cashier, delegated child-only grants, expenses-category operator, reporter, customer-directory operator, receiving clerk, stock operator and admin. Revoke a grant during an existing session and check the next request. Assert no denied request creates financial movements; global item deletion leaves both warehouses intact.
- Test error responses are verified with status/redirect and data invariants, rather than simply looking for hidden UI buttons.
- Related acceptance: CSRF, session revocation, inventory/concurrency-related stock checks, shift operations, customer debt and receipts, supplier purchase documents and Arabic exports. See final results below.

### Results (PHP 8.4.29, CI 4.7.7, MariaDB 11.8.9, Chromium)

| Check | Successful assertions/checkpoints |
|---|---:|
| Final authorization HTTP matrix | 191 |
| CSRF protection | 55 |
| Framework/strict session regression | 9 |
| Cash shifts | 72 |
| Inventory and scoped movements (POS-24) | 96 |
| Financial print | 163 |
| Receipts, collection and reprint | 204 |
| Administrative PDF/Excel, graphs, barcodes | 173 |
| Session revocation | 36 |
| Native purchase/supplier documents | 75 |
| Actual Arabic UI navigation at 320/390/1280 px | 60 |
| **Total successful HTTP/browser/integration checkpoints (deduplicated by scenario, not by assertion)** | **1,134** |

Full PHPUnit run on the initial candidate: 8,213 tests, 13,529 assertions, one error (the previous uppercase report alias returned 404 rather than the expected permission-denied redirect). Restored the safe case-insensitive literal alias and normalization without dynamic dispatch. Final targeted PHPUnit run on the updated source: **175 tests, 2,224 assertions, zero failures/errors**, including the uppercase bypass regression, exact webhook exceptions and new route/permission tests. The existing PHPUnit deprecation notice remains. The full suite was not rerun after the final alias/exemption changes; the affected packages were retested and the expanded real HTTP matrix passed.

An older Phase 1 script stopped after 18 successful checks at its historical HTML receipt presentation assertion (requiring the old text/currency-symbol layout). The dedicated current receipt suite passed 204 checks, including committed amounts, reprinting and access restrictions. The older assertion remains to be adapted separately; it is not counted in the total above.

No live data or settings were changed, no external messages were sent, and no production deployment or database migration was performed. This is the route/scope hardening milestone, not a claim of complete production security. Next: login throttling/session policy, sensitive file/data boundary review, LAN/HTTPS deployment, and operational acceptance.
