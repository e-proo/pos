# POS-77 — approved reports center

The 31 existing report views are grouped into 20 entries by business activity: sales/profit, inventory/purchases, customers, payments/expenses, employees. The approved preview defines the RTL desktop hierarchy, quick links, period controls, cards, result tables, charts, modal details and compact mobile navigation. No preview fixture data is used in the product.

## Contracts

- The existing report permission map remains the source of truth for both the directory and controller entry points. Overview sales metrics are queried only when the sales-report grant is present. All queries use the existing report models and authorized GET routes; no migration or mutation is introduced.
- Actual filter parameters are retained between table and chart; date-time scopes preserve seconds. Payment table and chart now accept the same scope while existing date-only links use complete sales/all locations.
- The existing bootstrap grid and financial PDF/Excel projection pipeline remain responsible for result ordering, search, column selection and export. Cost/profit visibility is a presentation choice, not a security grant. Less-used subtotal/tax columns remain available via Columns.
- Stock views display the current base-unit balance and configured package equivalence; low-stock counts remain based on base-unit reorder thresholds. Mixed units are not summed in the headline inventory cards.
- A pre-existing detailed receiving report failure was reproduced after adding unit profiles: ambiguous receiving_quantity in the SQL join. Qualifying the receipt line snapshot fixes the query without changing its calculation or database.
- The legacy UI remains available with POS_MODERN_UI=off. No external chart/font network requests are added.

## Acceptance

Run only on a disposable seeded development POS with native PHP/MariaDB or equivalent and Playwright Chromium:

```sh
POS_REPORTS_TEST_LAB=disposable POS_URL=http://127.0.0.1:8227 \
POS_TEST_USERNAME=admin POS_TEST_PASSWORD='<lab password>' \
POS_CHROMIUM_EXECUTABLE=/path/to/chromium \
POS_REPORTS_WORKSPACE_OUTPUT=/tmp/reports-evidence \
python tools/acceptance/pos-reports-workspace-browser.py
```

The script checks all 20 entry points (31 report modes), both real file conversions (PDF and XLSX), filters, search, cost visibility, transaction detail dialog, offline-local asset requests, and 320/390/768/1267/1440 px layouts. Focused PHP tests cover the directory's permission map, date parameters, report access/denial and receiving ambiguity. The signed customer updater and cashier installation are outside this development change.
