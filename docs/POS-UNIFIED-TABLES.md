# Unified Items-style tables

The existing Items/Customers/Sales Bootstrap Table lists keep their own server search, pagination, permissions, exports and row actions. The modern UI applies the same header/row style to them and to the first-party plan tables. Print templates, receipts, emails and checkout layouts do not receive the enhanced controls.

## Choose a mode
- `local`: search, sort, show/hide columns, and page the current dataset. Use for bounded lists already loaded on the page.
- `page`: search and sort only the current server page; use the page links to move to other records.
- `server`: add a column chooser only. Do not replace the server filters, totals, sort links or pagination.
- `style`: the shared visual style only, for live-updated or specialized tables and document views.

Use `partial/pos_data_table` for simple lists. Supply escaped labels/cell text, or trusted view markup with escaped values. A sortable numeric or date cell may supply raw `sort` and escaped `html` separately. Keep action columns and identifiers accessible. For tables with dedicated mobile cards, preserve their existing per-cell labels. Wide new lists scroll inside the table, not the page.

Coverage: purchase rates/history, supplier invoices/payments/statements, repricing candidate/review/history lists, quick receiving and invoice allocations, customer receivables/statements/follow-up queue/opening balances, inventory deficit/history/costing and stock controls. Repricing choices remain attached to their original controls through search, sort, and paging; no purchase, price, stock, balance or permission rules change.

## Acceptance
- `tools/acceptance/pos-receiving-workspace.py`: 320/390/768/1440px RTL, direct navigation, pricing preview, receiving/stock lookup, supplier invoice/voucher, report print.
- `tools/acceptance/pos-unified-tables.py`: real seeded Items and Customers; debtor/statement/queue access; Arabic-digit search and empty state; numeric sort, column toggles, supplier actions; repricing selections retained through filtering; 32-row pagination and full print data.
- Both use Playwright and a disposable loopback demo, never the shop database. No migration is required for installation.
