# POS-39 / POS-40 — customer workspace retest

Date: 2026-12-21. Branch: `pos/customers-management`. Reference before this patch: `44a468b4dbc9f4172315afa3c8779cbab2440aac`. Tested on PHP 8.4.28, MariaDB 11.8.9 (`ospos_` prefix), and headless Chromium over loopback, following a clean migration into a synthetic database. No store data, live rollout, or new migration.

| Prior failure | Acceptance result |
| --- | --- |
| Historical spending displayed outside reporting permissions | A customer-only employee retains normal CRUD, with no spending field in the directory/row and no stats panel in the edit form. A cashier without the reports grant can select the customer without the spending row. Authorized users retain the same historical amount shown in the existing stats panel; collectors still need the applicable sales and reporting grants. |
| Invalid saved customer date returned HTTP 500 | A malformed date, an impossible but syntactically plausible date, and a blank date return localized field feedback without changing the record. The browser dialog stays open, preserves entered fields and re-enables Save. |
| Activity page zero silently showed the first page | Zero returns 400. Omitted page and explicit page 1 still succeed. |
| Customer search ran repeated queries for each visible row | Permission checked once; authorized totals use one grouped read without multiplying by item line count. On 2,000 synthetic customers, five requests per page size gave 16 median SELECTs at 10, 25 and 100 results, vs 34, 64 and 214 before. Loopback elapsed medians in this run: 75.0, 75.8 and 107.9 ms; not a production latency claim. |

## Reproduction

- Use a clean, disposable loopback MariaDB schema named `pos40_workspace_<digits>_test`. Set `POS_URL`, `POS_ACCEPTANCE_DATABASE`, `POS_DB_CLI`, `POS_WORKSPACE_FIXTURE_CLI` (a wrapper allowed to add synthetic test rows to the same schema only), and `POS_CHROMIUM_EXECUTABLE`. Use the fixture application's local test credentials only. Migrate App before testing and build frontend assets for this checkout. Do not point either CLI wrapper at operational data.
- Run, in order, `python tools/acceptance/pos-phase2.py` (40 passing checks), `python tools/acceptance/pos-customer-activity.py` (13), `python tools/acceptance/pos-customer-workspace-browser.py` (9), then `python tools/acceptance/pos-customer-workspace.py` (50). The last script adds synthetic employees and 2,000 contacts, so restore a pristine test snapshot or create a fresh test schema before running it again.
- The browser checks exercise forms and the focused dialog at 390, 640 and 1280 CSS pixels. The financial checks independently match recorded sales, collections, returns, and outstanding balances; comparisons of ledger and stock fingerprints confirm that viewing these records does not write to them.
- PHP lint and 49 focused PHPUnit tests (56 assertions) for checkout, due dates, and collection follow-up passed; one PHPUnit deprecation was reported. This is not a pass of the full project PHPUnit suite: the initial broad attempt lacked a dedicated test DB configuration and stopped at the PHP memory limit. Physical devices and actual browser zoom at 200% were not tested.
