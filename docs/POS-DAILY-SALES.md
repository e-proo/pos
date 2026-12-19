# Daily Sales: sale value, tenders and credit

Open **Sales → Daily Sales**. Each sale shows its original transaction type, total sale value, net amount paid on the sale to date, and remaining balance on account. Fully unpaid and partially paid credit sales keep their original type after later collections. A linked debt-reducing return reduces the outstanding balance without increasing paid; a cash refund is negative on its own return row.

Page totals cover the rows on the current page. The separate period payment summary counts tenders by payment date, including later collections on the actual collection day. Cash change, rounding adjustments and legacy unpaid markers are not receipts.

The view reads existing payment and receivable records. This update requires no migration or data repair.

## Regression checks

- `tools/acceptance/pos-checkout-browser.py`: Arabic Chromium at 390 and 1280 px; full/partial credit, cash tender and change, bank and split tender, later/complete collection, row refresh, cash and credit filters and paginated totals.
- `tools/acceptance/pos-phase2.py`: isolated MariaDB fixture; collections, debt-reducing returns, negative cash refunds and separate payment dates when the optional fixture hook is set.
