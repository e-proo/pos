#!/usr/bin/env bash
# Run as a child of the isolated runner on the pre-feature commit with populated fixtures.
set -euo pipefail
candidate=$(cd -- "${1:?prepared staged checkout path}" && pwd)
test -n "${POS24_RUN_DIR-}" && test "$(head -1 .env)" = '# POS24 synthetic isolated runner'
schema=${POS_ACCEPTANCE_DATABASE:?}
[[ "$schema" =~ ^pos[a-z0-9_]*acceptance[a-z0-9_]*$ &&
  "$(test-query -NBe 'SELECT DATABASE()')" == "$schema" &&
  "$candidate" != "$PWD" && -f "$candidate/vendor/autoload.php" && ! -e "$candidate/.env" ]]
run=$POS24_RUN_DIR
python3 -u tools/acceptance/pos-phase2.py
if [[ $# -gt 1 ]]; then
  # A fixture command may make a real legacy receipt before snapshotting; no operational data allowed.
  shift
  "$@"
fi
tables=(ospos_sales ospos_sales_items ospos_sales_payments ospos_inventory
 ospos_item_quantities ospos_items ospos_receivings ospos_receivings_items
 ospos_suppliers ospos_cash_up ospos_purchase_fx_rates ospos_customer_receivables
 ospos_customer_collection_receipts ospos_customer_return_credits ospos_pos_linked_returns
 ospos_quick_receipts ospos_quick_receipt_invoice_lines ospos_inventory_history_window)
: >"$run/pos36-legacy-columns.sql"
for t in "${tables[@]}"; do
  cols=$(test-query -NBe "SELECT GROUP_CONCAT(CONCAT(CHAR(96),column_name,CHAR(96)) ORDER BY ordinal_position) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='$t'")
  [[ -n "$cols" && "$cols" != NULL ]]
  printf 'SELECT %s FROM %s;\n' "$cols" "$t" >>"$run/pos36-legacy-columns.sql"
done
snapshot() { test-query -BN <"$run/pos36-legacy-columns.sql" | LC_ALL=C sort; }
snapshot >"$run/pos36-before.tsv"
key=$(printf %s "$candidate" | sha256sum | cut -d' ' -f1)
exec 9>"$POS_RUNTIME_HOME/locks/$key.lock"
flock -n 9 || { echo 'Candidate already running' >&2; exit 2; }
cp .env "$candidate/.env"
trap 'rm -f "$candidate/.env"' EXIT
cd "$candidate"
php spark migrate --all >"$run/pos36-upgrade-migration.log" 2>&1 || {
    cat "$run/pos36-upgrade-migration.log"; exit 3;
}
grep -q 'Migrations complete' "$run/pos36-upgrade-migration.log"
snapshot >"$run/pos36-after.tsv"
cmp "$run/pos36-before.tsv" "$run/pos36-after.tsv"
echo 'PASS POS-36 populated upgrade preserved existing purchase, receivable, cash and stock data byte for byte'
test "$(test-query -NBe "SELECT CONCAT_WS(',', (SELECT COUNT(*) FROM ospos_purchase_currency_invoices), (SELECT COUNT(*) FROM ospos_purchase_supplier_terms), (SELECT COUNT(*) FROM ospos_purchase_supplier_payments))")" = 0,0,0
echo 'PASS POS-36 upgrade does not guess historical currency or open old supplier debts'
