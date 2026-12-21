# POS-40: full suite and workspace acceptance (21 Dec 2026)

Work branch: `pos/customers-management`. Candidate application revision:
`73fbb17c76a75eed9e09e8f9df104ecb12b5ff27`. Comparison revision:
`44a468b4dbc9f4172315afa3c8779cbab2440aac` (before the four workspace fixes).
This run does not authorize a merge, a shop migration or operational use. Synthetic data only.

## Run again safely

**Full PHP suite.** Use PHP 8.4 with the Composer dependencies and MariaDB on a
test instance that has no store data. Configure CodeIgniter's `database.tests.*`
with a disposable schema and a user scoped to that schema only. The test seeder
drops and recreates that schema; the test user needs those permissions on that
schema and nowhere else. Point the other database groups at the same isolated
test environment to avoid accidental fallback. Use fresh local test keys
(`ENCRYPTION_KEY` and `throttle.key`), not store secrets. Run from the repository root:

```sh
CI_ENVIRONMENT=testing php -d memory_limit=1024M vendor/bin/phpunit --no-coverage --log-junit /tmp/pos40-phpunit.xml
```

**Workspace/HTTP and browser.** In a separate disposable MariaDB schema, run
the App migrations and build the frontend as in
[the workspace retest](POS-40-CUSTOMER-WORKSPACE-RETEST.md). Start the application
on loopback with the Arabic test account enabled and set `POS_URL`,
`POS_ACCEPTANCE_DATABASE` (`pos40_workspace_<digits>_test`), `POS_DB_CLI`,
`POS_WORKSPACE_FIXTURE_CLI`, and `POS_CHROMIUM_EXECUTABLE`. The fixture CLI must
only be able to write to this disposable schema. Use normal fixture credentials.
Run in order against the freshly migrated schema:

```sh
python tools/acceptance/pos-phase2.py
python tools/acceptance/pos-customer-activity.py
python tools/acceptance/pos-customer-workspace-browser.py
python tools/acceptance/pos-customer-workspace.py
python tools/acceptance/pos-customer-workspace-crud.py
python tools/acceptance/pos-customer-workspace-reflow.py
```

The CRUD supplement tests permitted customer/supplier writes, denial for the
wrong role, soft deletion of unused test contacts, and unchanged financial and
stock rows. It does not change or approve the business policy for deleting
a customer with financial history. The browser supplement tests six signed-in
screens and both dialogs at 320/390/768/992/1280 CSS px, simulated Android, and
a 640 CSS px / DPR 2 reflow proxy for a 1280px desktop window at 200%. This last
case checks responsive reflow, **not native Chrome browser zoom**. No physical
phone, thermal printer or shop LAN was used.

## Observed results

PHP 8.4.28 / MariaDB 11.8.9 / PHPUnit 11.5.57. The candidate PHP suite
reached 100%: **7,511 tests, 11,165 assertions, 21 failures, 3 errors**,
and one PHPUnit configuration deprecation; no tests were skipped.

| Suite/group | Non-passing checks | Details |
|---|---:|---|
| Language files | 18 failures | One missing Arabic-Lebanon purchase-FX key-parity check and 17 key-order checks across Arabic and English files. |
| Sales controller | 3 failures | Two gift-card return tests and one zero-payment invoice completion test had no expected increment in the sale count. |
| Cash drawer controller | 1 error | Legacy view prefill test raises a defined-route exception. Verify the isolated web route separately before assuming the user-facing route is broken. |
| Customer collection model | 1 error | Existing model test fixture lacks `selected_customer`. The two actual synthetic collections are covered separately through HTTP. |
| Sale model | 1 error | Suspended-sale lock failure test hits the FX query with a false result. |

Do not treat failing fixtures as proof of a production fault or silence the
assertions simply to obtain a passing run. The next work is to reconcile the
legacy fixtures with current routes and checkout rules, address any demonstrated
runtime bug, and rerun the same full suite. No production runtime files changed
in this test-only follow-up.

The comparison run reached 100% on a different fresh schema: **7,511 tests,
11,137 assertions, 21 failures, 3 errors**, and one PHPUnit deprecation. Comparing
the JUnit reports by class, test/dataset and outcome matched all 24 non-passing
cases. There was no new failing test relative to this baseline. This was one
local PHP/MariaDB combination, not a GitHub Actions matrix run.

Workspace runtime: **184 passing checks** across two independent migrated
fixtures: 40 sale/debt/refund flow checks, 13 customer financial activity checks,
9 keyboard/invalid-date browser checks, 50 workspace and role checks, 16
CRUD/permission checks and 56 Arabic responsive and reflow checks. The
cash-drawer shortcut `/cashups` was verified to reach `/cash_drawers` successfully.
Customer lookup over 2,000 synthetic rows in this run used a median of 16
SELECTs at each page size (10, 25, 100).

The stage remains open. A green workspace run and unchanged baseline failures
are not a full project acceptance or authorization to merge.
