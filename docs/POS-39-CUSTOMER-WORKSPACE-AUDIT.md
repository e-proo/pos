# POS-39 — Customer workspace engineering audit
Date: 2026-12-21. Approved branch: pos/customers-management. Baseline: 3fae24d12cb04f27aed48a7b475cb52ea3078f86 (identical to pos/development before this document). Parent POS-38. Status: static review; runtime acceptance BLOCKED, not passed.

## Architecture and owner decisions
Reuse pos-workspace, pw-head, pw-tabs, pw-panel, pw-btn, pos-tables and RTL styles; modern CSS preferred after regression checks. Share people/manage.php and people/form_basic_info.php and configurable presentation with suppliers, preserve table_support.init, DOM/AJAX contracts and separate financial models, routes and permissions. No new framework. Preserve local LAN and legacy mode. Customer debt statement is not a full cash-sales history. Use Customer_receivable::periodStatement for consistent debt exports. Supplier report CSV is precedent for BOM, fputcsv, formula protection, no-store and nosniff. PDF Arabic shaping and XLSX dependency selection remain open.

## Static findings
Customers::getStatement lacks explicit no-store unlike print. Customers::postSave formats potentially false date parse and lacks visible comprehensive server validation. Customer::delete may anonymize identity with enforce_privacy without visible debt guard; owner decision needed on deletion/privacy policy. Customer and Supplier save methods call parent save_value before subtype existence check; test cross-type IDs. Customers::getSearch calls get_stats per row; verify financial permission and N+1. Collections currently cash-only; bank collection requires financial design and tests, not a cosmetic toggle. Collection model validates positive decimal, UUID, locks original sale/debt, checks replay identity/amount, prevents overpayment, writes receipt/native payment/drawer atomically. Global auth and CSRF filters exist; testing disables CSRF; Routing autoRoute=true, verify HTTP verbs in isolated non-testing environment.

## Existing test source review
Reviewed tools/acceptance/pos-phase2.py (mixed sales, stock, collection replay, returns), pos-10.py (aging, due dates, grants), pos-11.py (period balances, private notes, PDF, anonymous access), pos-12.py (followup revision, CSRF, financial snapshot), pos-13.py (cross-day reconciliation, restore), pos-34-payables.py (supplier allocation, cash, replay), pos-36-chain.py (supplier bank/cash, reversal, stock and sales invariance), tests/Libraries/CollectionFollowupInputTest.php (input validation). phpunit.xml.dist defines App and Plugins suites. Historical evidence: docs/POS-13-RESULTS.md and POS-13-ACCEPTANCE.log; POS-11-RESULTS.md; POS-12-RESULTS.md; POS-36-ACCEPTANCE.md. Prior POS-13 acceptance reports debt 525 YER, cash 400/1075 on separate dates; POS-35 reports 1900 YER FX difference and 18000 drawer outflow. Historical evidence is not a new baseline run.

## Database review (partial)
Logical relationships from models: people -> customers/suppliers; customer_receivables -> sales/customer; customer_collection_receipts -> sale or opening balance, employee and optional native payment; customer_return_credits -> original and return sale; customer_receivable_due_changes -> sale/actor; supplier terms/payments -> purchase_currency_invoices, cash_up when applicable. Verified migration 20261218000500_CustomerCollectionFollowups.php defines customer PK, closed/next_on/customer index, restricted customer and employee FKs, event composite PK customer_id/revision and restricted event FKs. Remaining DDL must be inspected from migrations and actual disposable schema: FK targets and delete rules, unique request keys, sale uniqueness, receipt XOR sale/opening, decimal scales, positive amounts, indexes, orphan checks, InnoDB. No actual database inspected.

## Acceptance matrix (all pending fresh execution)
| ID | Scenario | Expected |
|---|---|---|
| A01 | anonymous direct HTML/JSON/export | deny, no data |
| A02 | customers only | CRUD allowed; debt/financial data denied according to grants |
| A03 | customers + reports_sales without sales | debt read allowed; collection denied |
| A04 | sales + reports_sales | collect and receipt allowed; no unauthorized customer CRUD |
| A05 | due-date and followup grants separately | only granted write; audit actor/revision |
| A06 | suppliers only | no customer financial access; supplier grants independent |
| A07 | cross-type and nonexistent IDs | reject without writes |
| A08 | missing CSRF, wrong verb, malformed date/array, XSS | reject safely; no writes or script execution |
| A09 | private HTML/JSON/export and CSV formula strings | no-store, escaped strings, no private notes |
| F01 | mixed sale 1000, cash 400 | debt 600, cash 400, stock once |
| F02 | collect 250 then 350 | debt 350 then 0, no new sale |
| F03 | same request replay and concurrent overpayment | one receipt; no negative balance |
| F04 | unpaid return 200 from debt 600 | debt 400, stock restored, cash unchanged |
| F05 | opening 20000 + credit 30000 + mixed debt 15000 - cash collection 10000 - return 5000 - bank collection 5000 | debt 45000; cash 15000 including mixed cash 5000; bank 5000 outside drawer (future feature, not current baseline) |
| F06 | today, undated, aging boundaries | correct buckets and totals |
| F07 | period statement, empty period, cross-day, export | opening + movements = closing; read-only |
| F08 | followup edit/close/stale revision | no financial or stock writes |
| F09 | supplier 100 SAR at 413, settle 40 at 450 and 60 at 420 | zero debt, FX difference 1900 YER; cash/bank separation |
| F10 | delete/anonymize with invoice debt or opening balance; settle and retry | block the entire selection while debt remains; preserve financial history after deletion. Owner approved and verified in [POS-44](POS-44-CUSTOMER-RELEASE-ACCEPTANCE.md). |
| D01 | clean install, upgrade, backup/restore | schema and financial integrity |
| U01 | 320/390/768/992/1280, RTL/LTR, keyboard, 200% zoom | no unintended page overflow; accessible controls |
| U02 | suppliers, cash drawers, receiving, legacy mode, A4 | no regression |

## Baseline execution blocker and runbook
Container checked: PHP CLI 8.4.24 and git available; no Composer, MariaDB/MySQL client, Docker, BCMath or MySQL PHP driver; no checkout in inspected paths. git ls-remote failed DNS resolution for github.com. No application tests executed. GitHub connector reads source only. Prepare isolated PHP with required composer extensions, MariaDB, Composer dependencies, Python/Playwright Chromium, loopback app, disposable named database and synthetic data. Follow docs/POS-13-RESULTS.md and docs/POS-36-ACCEPTANCE.md; use POS_URL, POS_ACCEPTANCE_DATABASE, POS_DB_CLI, POS_CHROMIUM_EXECUTABLE. Run migrations on disposable database only, phase2 fixture then independent snapshots for pos-10/11/12/13; supplier suite separately. Run PHPUnit and verify CSRF in non-testing isolated app. Capture SHA, commands, exit codes, logs, schema metadata, screenshots, expected/actual results and restore evidence. Never use shop database. Close POS-39 only after remaining DDL review and fresh baseline acceptance; no production changes or main merge.
