# Shared POS workspace components

The cash drawer and receiving views use the same screen components. Load
`view('partial/pos_workspace_styles')` once before page-specific styles. Receiving
already loads it through `receivings/workspace_styles` when the modern UI is on.
Use `pos-workspace` on the page root. Keep module-specific rules scoped under that
module and use logical CSS properties for Arabic and English.

| Component | Usage |
| --- | --- |
| Page header | Group a heading and its action in `pw-head`. |
| Navigation | Apply `pw-tabs` to the navigation or its list. Identify the current link with `aria-current`. |
| Mobile section switch | Place a `button.pw-switch` immediately before the tab list. Set `aria-controls` to the list ID and `aria-expanded="false"`. Load `js/pos-workspace.js` with defer. Links remain available without JavaScript. |
| Panel | Group one task in `pw-panel`. Keep the form and its submit action together. |
| Controls | Use `pw-fields` on the field group. Use `pw-btn` for the main action, add `pw-secondary` for alternatives and use `pw-link` for navigation. |
| Optional actions | Use native `details.pw-disclosure` with a descriptive summary. Add `pw-danger` for reversals. Keep permission checks server-side. |
| In-page jumps | Set `data-pw-jump` to the target ID and provide a full current-page fragment URL. Targets must be focusable. The shared script survives AJAX replacement. |
| Mobile tables | Set `data-pos-cards` on a container to an escaped, localized sort label. Use the existing `partial/pos_data_table` with a single header row. The table script preserves the original rows and form controls. |

Page-level CSS belongs in the module stylesheet. Change shared colors, field sizes,
button styles and focus indicators in `public/css/pos-workspace.css`. The table
enhancement is opt-in and lives in `public/js/pos-tables.js` and `public/css/pos-tables.css`.
Keep print views independent of screen layouts.

## Acceptance checks

Use demo records in a disposable test installation. Check Arabic and English at
320, 390, 520, 768, 992 and 1366 CSS pixels.

1. Compare the drawer directory, active shift, history and dialog actions. Verify keyboard focus, cancel and return to the initiating button.
2. Open receiving as a cashier and as an administrator. Check the permitted links. Expand the mobile switch and press Escape. Repeat after adding a line via AJAX.
3. Scan two items. Edit quantity, pack, discounts and comments, select a supplier and verify that drafts and focus survive a refresh. Move to the summary and back to search. Repeat in return and transfer modes.
4. Check purchase preview in YER, SAR and USD. Confirm that disabled fields stay out of the submission. Compare the printed receipt with the saved amounts.
5. Search for a supplier and item in quick receiving. Check manual ID changes, draft, posting, allocation and reversal visibility.
6. Review payables, a payment and its voucher. Filter a supplier report, sort in both directions, hide a column and resize across the mobile breakpoint. Check print and the configured export choices.
7. Check rate history, pricing sources, selection counts, preview actions, manual cost entry and batch history. Verify that stock balance lookup stays separate from reversal.
