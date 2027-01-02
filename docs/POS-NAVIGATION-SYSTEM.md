# epro POS — unified navigation and purchasing workspace map

## Design contract

- The authenticated header is the same component everywhere. Daily shortcuts remain directly available; the cashier never loses cart space to a permanent sidebar. The all-sections menu is grouped by work, uses only visible modules and already-authorized purchasing destinations, and highlights the logical destination.
- A breadcrumb is a hierarchy (parent → current view), not a history stack. Contextual return links restore the original list query, page and sort using bounded, same-origin state. A missing state falls back to a regular safe link. Browser Back/Forward stays native.
- Small workspaces use the shared link-based tab navigation; mobile shows the current destination and a labeled switch. Large workspaces such as Reports keep a collapsible sidebar. All links show current state, have meaningful names and keyboard focus, and support RTL. Never put mission-critical actions behind hover.
- A record workspace keeps one identity and one primary set of tabs; the customer's summary, purchases/returns and collections are now in that set, not a second navigation strip. Report detail and document subviews preserve period parameters. Supplier profiles reuse the customer profile design and show read-only balances separately by original currency only with the existing supplier-report grant.
- Financial forms and existing endpoints retain their server authorization, transactions, request keys, history, printing and export. No migration or grant mutation is required by this navigation refactor.

## Placement of existing receiving features

| Destination | Existing route/feature | Access stays |
|---|---|---|
| Receiving | `receivings`, `quick_receipts` | Receiving module |
| Receiving history | `reports/detailed_receivings` | Reports + receiving report grant |
| Suppliers | `suppliers`, `suppliers/profile/{id}`, `supplier-payables` | Supplier directory or existing receiving + payable grant |
| Supplier account statement | `purchase-supplier-reports?supplier_id={id}&workspace=supplier` | Existing receiving + supplier report grant |
| Reports / finance | `purchase-supplier-reports` (aggregate balances, aging, FX differences, cash movement if allowed) | Reports directory plus existing receiving supplier report grant; direct authorized destination remains available |
| Items / pricing | `purchase-fx`, `fx-retail` | Existing receiving + rate permission / administrator |
| Items / stock controls | `receivings/stockControl` | Existing receiving administrator |
| Items / negative inventory | `items/negativeStock` | Items module and existing stock-location policy |

Do not duplicate financial controllers or create separate ledgers. A supplier statement from the profile is the same report with supplier fixed in its query. An aggregate report filtered to one supplier remains in Reports; only an explicit supplier-account link retains supplier context. Receiving history is a direct report shortcut, not a local tab that unexpectedly changes the section title. A purchase invoice still links directly to its payable and voucher. For users with only legacy receiving grants, the grouped menu retains an authorized path even if the new visual parent module is unavailable.

## Section chrome (shared visual contract)

All modern workspaces render the shared `partial/pos_section_header` component (with family adapters for purchasing and management). The parent title is always fixed while navigating its subsections. The active location is the smaller subtitle and highlighted tab. The same tab order, width, type, row position, and mobile switch are preserved within each family; contextual actions and record breadcrumbs are separate slots. Use the shared `pos-section-page` container, not a new page-specific title bar. Reports retain their approved sidebar and use this title component for content; Sales deliberately retains its compact checkout layout and the same global header.

When changing a header, inspect every subsection in the affected family and check the related families. Run `tools/acceptance/pos-section-shell-browser.py` in a seeded disposable POS-40 loopback lab; it compares actual Chromium geometry, labels, selected tabs, real link transitions, narrow layouts, report context, management destinations, and ledger checksums. A screenshot of a single page is not evidence of consistency.

## Acceptance

- Grouping must neither invent permission nor lose extension/visible modules. Current routes/links and Arabic and English labels must remain discoverable.
- Navigate account summary, purchase/return and collections with a selected date range; then return from filtered debtor and supplier lists, including mobile. Check exactly one active local destination.
- Verify stock/receiving, supplier account and aggregate report links, permission denial, 320–1280 px layouts, keyboard navigation, and financial/inventory checksums before and after read-only journeys.
- Review additional protected policy / route changes using the normal release process. This work is separate from the previously signed 3.4.10 private release; do not substitute its evidence for a new version.

## Local verification (owner's development environment not modified)

- PHP 8.4.29: 7 focused navigation/report catalog tests, 90 assertions.
- Seeded loopback browser: customer journeys at 320, 390, 768, 992 and 1280 px; grouped navigation and relocated supplier/purchase/report destinations at 320, 390, 768 and 1280 px, including supplier filtered return, current tab, and unchanged ledgers.
- Additional 390/1280 px checks for management, deficit history and cash shift history breadcrumbs.
- Three real synthetic restricted employees (supplier directory only, receiving/payables, report-only): authorized entries remain available; direct unauthorized URLs rejected; finance/inventory checksums unchanged.
- Reviewed actual 390/1280 px renderings and corrected supplier-specific copy and empty-balance presentation. Final focused recheck passed on both sizes.
- No full release CI or field acceptance on this new revision yet; the previous 3.4.10 signed package is untouched.
