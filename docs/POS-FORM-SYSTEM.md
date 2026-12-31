# POS-71 — shared form and field design

## Visual and UX contract

The POS green identity, existing locally hosted fonts, and existing Bootstrap
markup are the foundation. There is one shared component stylesheet
(`public/css/pos-form.css`), with a compatibility adoption layer for older
views (`pos-form-adoption.css` / `pos-form-adoption.js`). Avoid creating another
form theme for a new feature. A user should recognize the same label, field,
section, validation, save/cancel and focus treatment everywhere.

- Use `.pos-form` for a complete redesigned form. Organize related fields
  with `.pos-form-card`, `.pos-form-grid`, `.pos-form-pane-heading`, optional
  `.pos-form-disclosure` and a shared footer. Use `.pos-form-span` for an
  inherently wide control and `.pos-form-help` next to the decision.
- Use `.pos-form-fields` for field-only adaptation in dense registers,
  filters, specialist layouts and existing page forms. Keep their native
  markup and sizing relationships. Dense keyboard-oriented controls may
  be compact on desktop; touch controls are at least 44px on narrow screens.
- The adoption script covers initially loaded and dynamically inserted
  forms, including external controls with HTML `form` associations. It
  distinguishes action-only, compact, loading/login, classic-modal and
  classic-page forms. Simple old field groups use a responsive grid;
  complicated tables/sections remain in their original flow.
- Modal header, footer and content use the same shared shell. Classic
  single-save dialogs get cancel via the **existing dialog-close action**;
  existing multiple-action workflows stay untouched.
- Required text is dark with a small red marker; errors are not conveyed
  solely by color. Maintain explicit labels, logical RTL/LTR, keyboard focus,
  validation messages, disabled/readonly states and scroll recovery.
- Match field widths to what is entered: `.pos-field-compact` caps short
  numeric amounts/prices/quantities at 176px on desktop; `.pos-field-normal`
  caps short identifiers/dates/selections at 264px; `.pos-field-wide`
  remains fluid for description/name/notes. Apply the class to a single
  control, its one-input currency group or its labelled control wrapper.
  Touch layouts fill available space. Compatibility adoption sizes only
  known short numeric/date controls, leaves dense registers/tables/actions
  unchanged, and honors explicit developer sizes. Avoid guessing a width
  for arbitrary text or select options.
- Optional fields must not crowd daily work. Do not make fields mandatory,
  invent defaults, broaden access, or change an accounting/stock rule merely
  to fit the design. A modal design must be coherent from header to footer.
- The new compatibility layer runs only for the modern POS theme, and all
  styling is screen-only. Do not change printed output, transaction payloads,
  authentication, authorization, event handlers, names, or routes.

## Source inventory

Static source count (includes one-action/hidden forms and Php helper calls,
not a claim that all conditional instances were opened in a browser):
81 of 197 PHP views contain 119 form-opening sites.

| Module | Views with forms | Opening sites |
| --- | ---: | ---: |
| Attributes | 1 | 1 |
| Cash drawers | 1 | 5 |
| Cashups | 1 | 1 |
| Settings | 17 | 18 |
| Customers | 11 | 12 |
| Employees | 1 | 1 |
| Expenses | 1 | 1 |
| Expense categories | 1 | 1 |
| Gift cards | 1 | 1 |
| Home/office settings | 4 | 4 |
| Inventory costing | 1 | 3 |
| Item kits | 1 | 1 |
| Items | 9 | 10 |
| Messages | 2 | 2 |
| Shared fragments | 2 | 2 |
| People | 1 | 1 |
| Receivings | 9 | 27 |
| Reports | 4 | 4 |
| Login | 1 | 1 |
| Sales | 7 | 18 |
| Suppliers | 1 | 1 |
| Taxes | 4 | 4 |

## Acceptance

Run `tools/acceptance/pos-form-system-browser.py` on a fresh, migrated,
loopback-only disposable database with a database name beginning
`pos_forms_` and the explicitly configured Chromium and SQL client. The
script covers actual routed pages, report parameter templates, settings
tabs, dynamically opened CRUD/import dialogs, 360/390/768/1280 widths,
Arabic RTL and English LTR, no horizontal overflow, stable header/footer,
localized required message, cancel/save/invalid draft, and unchanged form
payload associations. Other conditional data-dependent flows use the
separate focused application acceptance suites. Do not run the script
against a real shop. Development CI and a separate authorized release gate
remain mandatory before cashier deployment.
