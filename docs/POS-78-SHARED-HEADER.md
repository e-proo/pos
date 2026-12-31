# POS-78 — one authenticated application header

The approved compact cashier header is now the app-wide modern shell component.
There are no separate modern sales, report, or other-page headers. All authenticated
full pages (including the access-denied page) use `partial/header.php` and
`partial/pos_app_header.php` with `public/css/pos-app-header.css`.
Login, standalone documents, partial/modal views, and the explicit
`POS_MODERN_UI=off` fallback are intentionally separate. The header is hidden
in browser printing and never part of converted financial PDFs.

- The same store identity, branding, current employee, drawer state, module
  disclosure and logout action are available across the system. On phones,
  the identity and actions wrap rather than hide the account action.
- The global module list combines both configured menu groups, excludes
  invisible modules and checks the same module grants as the routes. Home and
  Office page tiles still follow their configured groups. Drawer details are
  requested only for a user allowed to enter the drawer route; non-managers
  see only their assigned drawer. Status lookup failure does not imply an
  open shift.
- The authenticated password action initializes once through the shared JS,
  including views without table-dialog initialization. Logout remains a
  CSRF-protected POST. Keyboard Escape and outside-click dismiss navigation.
- Direct static CSS/JS URLs are content-versioned using
  `BuiltAssetTags::versionedUrl` alongside generated asset tags. This prevents
  stale cached CSS or JS from being silently paired with newly updated markup.
- Project rules require shared components to remain shared and cross-route
  visual/behavioral checks before completion. No database schema, financial
  calculation, or cashier installation changes are needed for this task.

Acceptance script: `tools/acceptance/pos-app-header-browser.py` (seeded,
explicitly disposable, loopback-only development DB; real module routes, five
viewport widths, RTL/LTR restricted employees, real shift, keyboard
navigation, account modal, print boundary, legacy switch and logout).
Model and local-asset unit tests live in their canonical test classes.

The Engineering checks workflow additionally runs `pos-app-header-contract.py`
to reject page-specific header callers, the obsolete modern header paths and
page-local CSS overrides. Static checks do not replace the browser matrix.

## Verified development evidence

- Real MariaDB/PHP seeded lab: 80 successful authenticated route visits across
  320, 390, 768, 1267 and 1440 px; additional menu/keyboard checks on six
  layouts per width, actual open/closed drawer state, Arabic and English
  restricted employee denial and logout, password modal, print and legacy
  switch. No external asset requests or page-script errors.
- On the integrated sales/checkout/header patch, independently compared
  computed header geometry and typography across major routes at all five
  widths; all equal. Checkout still passed its configured controls and
  missing-enhancement fallback tests after integration.
- Module and asset tests: 11 tests / 39 assertions. Language and asset unit
  suite: 7,548 tests / 9,437 assertions. Local build (no tracked generated
  template changes), structural header check and full PHP 8.4.29 style
  regression comparison passed. CI and the cashier device are separate.
