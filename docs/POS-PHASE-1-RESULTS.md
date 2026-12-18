# Phase 1 runtime evidence (POS-1 / POS-2)

Run on 2026-12-18, Asia/Aden. Application revision: `e9fcc7c1fffea72e870b8c43d3de70bf181db31c` on `pos/development`. No application code was changed for the run. Inputs were synthetic in a new loopback-only MariaDB database; no shop database or stock was accessed.

## Environment and execution

PHP 8.4.29, MariaDB 11.8.9, Node.js 24.24.0 and Chromium 156. Build completed using locked Composer and npm dependencies. Fresh application migrations completed. The acceptance runner exercised authenticated application routes and submitted their normal form fields and CSRF tokens. A separate read-only SQL account verified persisted sales, payments and quantities. The browser replay entered barcode digits followed by Enter through the actual register; it did not substitute a direct API or SQL write for those key events.

| Case | Observed result | Disposition |
|---|---|---|
| P1-01 | Arabic (Egypt) register and receipt worked; YER and `ر.ي` persisted and displayed. | Pass |
| P1-02 | Two A pieces and one B pack made receipt 1,000 YER (sale ID 1); cash 1,000; stock A 18 / B 9. | Pass |
| P1-03 | Unknown `2000000000039` added no item and changed neither totals nor persisted inventory. | Pass |
| P1-04 | Normal sale of three A with no payment was refused; sale count and stock unchanged. | Pass |
| P1-05 | Invoice mode completed a 600-YER invoice for the test customer (sale ID 2), with zero cash. A fell to 15 and B stayed at 9. | Pass |
| P1-06 | Adding 250 to that invoice left 350 due; no second sale or additional stock deduction. | Pass |
| P1-07 | Across both dates, Daily Sales returned 1,600 sales, 1,250 cash and 350 outstanding. Customer-specific sales showed the linked invoice, not a running debt ledger. The payment row recorded 250 on 18 Dec, but the standard Daily Sales cash summary included it on the 17 Dec invoice date; 18 Dec displayed only 1,000 cash. | Gap reproduced, not accounting acceptance |
| P1-08 | Chromium received A, A, B, unknown by digits + Enter. Totals changed to 200, 400, 1,000, then stayed 1,000. Only the cart was used; database unchanged. | Keyboard/USB-HID behavior emulated; accepted for phase closure by the owner on 2026-12-18; physical reader not run |

The 17 Dec date was set through the normal edit form on the synthetic invoice before taking the 18 Dec payment so the two dates could be tested in one run. The payment action itself preserved the invoice date. Do not shift real invoice dates to make the daily report match. This phase measures native behavior; independent collection, customer balances, and day-of-collection reporting belong to later work. One language was used throughout the run. The [upstream translated payment label issue](https://github.com/opensourcepos/opensourcepos/issues/3790) is a separate reason to standardize cashier language; mixed-locale operation was not tested here.

## Reproduce

1. Use this branch in a separate checkout. Point `.env` at a new, dedicated database and use unique local credentials and keys. Do not repoint the shop or an existing instance. See [BUILD](BUILD.md) and [INSTALL](INSTALL.md). Use a supported PHP patch release and required modules (including intl, mbstring, mysqli, bcmath and GD). Run `composer install --no-dev`, `npm ci`, `npm run build`, and `php spark migrate --all`. Serve `public/` on loopback only. When using `127.0.0.1:8099`, include that exact Host in the local whitelist so form URLs retain the port. This is a test-only configuration.
2. Set `POS_ACCEPTANCE_DATABASE` to the schema name, e.g. `pos_p1`; set `POS_URL` to the loopback app URL, and set `POS_DB_CLI` to an executable wrapper for the read-only MariaDB client whose default schema is that exact test database. The wrapper must accept the MariaDB CLI arguments passed through by the script; store credentials in a private local client file, not in Git. Optionally set `POS_TEST_USERNAME` and `POS_TEST_PASSWORD` if the disposable seed login is different.
3. From the repo root, run `python3 tools/acceptance/pos-phase1.py` (Python 3.12 was used). This test writes fixtures via OSPOS, and refuses to run if there are already sales, items or customers. Recreate **only the disposable database** to rerun. With fixtures still present, install Playwright and its Chromium runtime and run `python3 tools/acceptance/pos-phase1-barcode.py` with the same environment. Set `POS_CHROMIUM_EXECUTABLE` if using a local Chromium executable, or set `POS_BARCODE_SCREENSHOT` for an optional capture. The second test does not complete a sale.
4. For physical P1-08, reset to an isolated fixture, connect the actual barcode reader in its normal mode, focus the register item box, and scan `2000000000015` twice, `2000000000022` once and unknown `2000000000039` once. Verify the cart stays at 1,000 YER, then complete one test receipt and verify A 18 / B 9. Record the reader model, its input mode and the observed result (no live transactions).

[Terminal evidence](POS-PHASE-1-RUN.txt)
