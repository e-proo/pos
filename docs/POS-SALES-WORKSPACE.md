# Sales workspace (POS-76)

The cashier explicitly approved the desktop/mobile prototype before integration.
The production view now uses the same compact two-panel composition: scan and
basket on the primary side, payment and completion on the secondary side.
On narrow screens the cart becomes readable cards; the fixed payment shortcut
moves focus to the actual payment controls and is not another submit action.
The compact shell retains the authenticated user's authorized modules, logout,
and the existing drawer state when it can be read.

- The row presents the product, barcode, stock (including explicitly labelled
  equivalent packs), permitted original-currency cost, unit price, selected
  quantity, discount, final line total and remove action. Quantity controls
  delegate to the existing signed-in edit form and server validation. The
  discount dialog is centered in the viewport on desktop and mobile, and its
  label, unit and helper distinguish percentage from fixed amount per unit.
  Invalid entries stay in the dialog; Cancel and Escape leave the cart
  unchanged. The existing edit form remains the only write path.
- Payment buttons select the configured existing payment method: cash,
  combined wallets and banks, pay later (credit), and other/split payments.
  Cheques remain in the additional methods only when explicitly enabled; the
  pay-later button is visible without opening that disclosure, selects a zero
  new tender, and still requires a customer and explicit balance confirmation.
  The native selector and additional methods remain available if payment
  enhancement fails to initialize. The directly served register scripts and
  stylesheet use content-versioned URLs to avoid a stale cached UI after upgrade.
  Amount, discount and outstanding values use existing server totals. Price,
  stock exception, linked return, credit, receipt and role rules are unchanged.
- F2 focuses scan, F4 focuses received amount and F9 invokes the existing
  validated checkout; existing Alt shortcuts remain available.
- Receipt settings stay in the checkout. The saved receipt screen uses the
  same native PDF renderer and paper settings, with a scrollable paper preview
  and always-accessible print/download/new-sale buttons. It is not a second
  checkout submission. The compact screen is deliberately not a mock database.
- The approved font is local, with its corresponding license. The legacy
  switch continues to render the previous register.

Acceptance: use only a disposable, seeded local database and a matching read-only
DB CLI with `POS_ACCEPTANCE_DATABASE`. Run
`tools/acceptance/pos-sales-workspace-browser.py` with POS_URL, POS_DB_CLI,
POS_CHROMIUM_EXECUTABLE, POS_TEST_USERNAME, POS_TEST_PASSWORD. It checks responsive
layout, server-backed scan/quantity/discount, draft retention, real cash/bank/
credit/split tender completion, replay protection, actual receipt PDF preview,
suspension, linked return review, permission restrictions and carton quantity.
This is development evidence, not production or physical printer acceptance.

The focused payment-control smoke test `tools/acceptance/pos-checkout-payment-controls-browser.py` verifies enabled/disabled tenders, direct credit, method changes, responsive controls, and native fallback if the enhancement cannot load. Use only the disposable seeded `ospos_demo` lab and its matching DB CLI.

`tools/acceptance/pos-sales-discount-browser.py` checks the real centered dialog at five viewport sizes, localized keyboard input, cancel/Escape, invalid values and the server-calculated percentage and per-unit fixed discounts. Set `POS_DISCOUNT_DISPOSABLE` to the isolated database name and use its matching DB CLI.
