# Phase 1 — isolated OSPOS acceptance run (POS-1 / POS-2)

Status: runtime acceptance completed for software; the physical barcode scanner check remains pending. See [actual results and reproduction](POS-PHASE-1-RESULTS.md). Baseline: 3aaf4bd92329f491e9225652beabf29959669016. Approved branch: pos/development (see Linear project P-POS-4).

## Environment
Use a separate checkout and empty test database, never the shop database. Follow [BUILD](BUILD.md) and [INSTALL](INSTALL.md). Composer requires PHP >=8.2.36 in 8.2, >=8.3.37 in 8.3, >=8.4.28 in 8.4 or >=8.5.13 in 8.5, ext-intl and CodeIgniter 4.7.6. Install other extensions per INSTALL, MySQL >=8.0.1 or MariaDB >=10.6, Node >=22. Run composer install, npm install, npm run build; configure a private .env from .env.example, unique test DB credentials and allowed hostname localhost; serve public/ on loopback only. Follow documented secret provisioning; do not commit secrets. Fresh schema is created by migrations on first access. Record git rev-parse HEAD, PHP/DB versions and app version. The default docker-compose.yml pulls an upstream master image, so it is not proof of testing this checkout. The development compose builds locally but uses fixed container names and port 80; check conflicts and isolate before use.

## Static findings (not runtime results)
- app/Helpers/locale_helper.php get_languages(): Arabic Egypt and Lebanon available; Yemen locale not listed. app/Controllers/Config.php accepts configured currency symbol and validates language. Test Arabic and a trial YER symbol; do not change production defaults.
- app/Controllers/Sales.php around 813: insufficient payments rejected for ordinary sale, except invoice/quote modes. Quote is not proof of debt. Verify completed invoice status and stock.
- app/Controllers/Sales.php around 1680: existing sale edit can append a payment; app/Models/Sale.php saves sales_payments. This is not proof of standalone collection, audit trail or correct customer balance/cash report.
- app/Models/Sale.php around 645: completed stock sale decreases quantity and writes inventory movement. app/Models/Item.php item_number lookup and app/Controllers/Items.php barcode validation exist. Physical scanner and pack semantics unverified.

## Test fixtures (synthetic, no tax/discount for baseline only)
One stock location; customer TEST-P1 with no prior activity. A: TEST-P1-A, piece, price 200, cost 150, stock 20. B: TEST-P1-B, pack as separate sellable SKU, price 600, cost 450, stock 10. Use distinct numeric barcodes 2000000000015 and 2000000000022 (EAN-13). Unknown barcode 2000000000039. Pack here means one sellable pack, not automatic conversion into pieces; verify conversion separately if needed. Trial currency YER; no production tax or pricing decision.

| Case | Action | Expected / acceptance |
|---|---|---|
| P1-01 | Set Arabic and trial currency | UI, totals, receipt display correctly; record locale and gaps |
| P1-02 | Scan A twice and B once; cash 1000 | Receipt 1000; stock A18 B9; cash +1000 |
| P1-03 | Scan unknown code | No unintended item or stock change |
| P1-04 | Select TEST-P1; attempt ordinary sale A x3 with zero payment | Record rejection or actual behavior; no unintended stock change if rejected |
| P1-05 | Complete invoice A x3, zero paid | Desired debt 600; A15 if completed; cash unchanged; record actual status |
| P1-06 | Add payment 250 to same invoice via supported UI | Desired balance 350; cash +250; no new sale or stock change |
| P1-07 | Inspect customer statement and sales/cash reports | Desired one invoice 600, payment 250, debt 350; cash total 1250, sales 1600 (assuming P1-05 completed) |
| P1-08 | Repeat barcode tests with actual scanner | Correct SKU, quantity, price, receipt and stock; record hardware |

If an earlier case fails, stop dependent cases or reset to a fresh isolated baseline and record it. Never force a debt using direct SQL or bypass validation. For each case record actual values, sale ID, screenshots or sanitized report evidence, PASS/FAIL/BLOCKED and whether native/configuration/development is required. See the linked results for observed outcomes: P1-01 through P1-06 pass, P1-07 measured an accounting gap, and P1-08 passed in keyboard emulation but still needs the physical reader. POS-1 blocks POS-3; POS-2 blocks POS-6 and POS-7.

## Remaining hardware check
The isolated runtime blocker was resolved. Run P1-08 with a physical reader on a disposable checkout and record the model, successful and unknown scans, totals and stock. No shop database should be used.
