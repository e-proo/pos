#!/usr/bin/env bash
# One fresh DB/container per selected browser flow; never run on owner/customer PC.
set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${GITHUB_REPOSITORY:-}" == e-proo/pos ]] || exit 90
source_root=$(realpath "$1"); app_root=$(realpath "$2"); script="$3"
[[ "$source_root" == "$GITHUB_WORKSPACE/"* && "$app_root" == "$RUNNER_TEMP/"* ]] || exit 91
case "$script" in
  tools/acceptance/pos-item-units.py) schema=pos_units_test; seed=0 ;;
  tools/acceptance/pos-item-import-browser.py) schema=pos_import_test; seed=1 ;;
  tools/acceptance/pos-item-import-custom-browser.py) schema=pos_import_test; seed=0 ;;
  tools/acceptance/pos-form-system-browser.py) schema=pos_forms_test; seed=0 ;;
  tools/acceptance/pos-customer-financial-exceptions.py|tools/acceptance/pos-linked-return-browser.py) schema=pos_finance_test; seed=0 ;;
  tools/acceptance/pos-sales-mode-browser.py|tools/acceptance/pos-sales-workspace-browser.py|tools/acceptance/pos-app-header-browser.py|tools/acceptance/pos-reports-workspace-browser.py) schema=pos_workspace_test; seed=1 ;;
  tools/acceptance/pos-purchase-preview-browser.py) schema=ospos_demo; seed=1 ;;
  tools/acceptance/pos-inventory-currency-browser.py) schema=ospos_demo; seed=1 ;;
  tools/acceptance/pos-package-currency-repricing-browser.py|tools/acceptance/pos-fx-proposal-layout-browser.py) schema=pos_units_test; seed=0 ;;
  tools/acceptance/pos-opening-debt-browser.py) schema=pos_opening_acceptance_test; seed=0 ;;
  tools/acceptance/pos-fx-auto-tracking.py|tools/acceptance/pos-34-payables.py) schema=pos_scoped_acceptance_test; seed=0 ;;
  tools/acceptance/pos-cash-shifts.py) schema=pos_cash_test; seed=0 ;;
  tools/acceptance/pos-44-customer-journeys.py) schema="pos40_workspace_${GITHUB_RUN_ID}_test"; seed=0 ;;
  *) echo 'Unreviewed browser fixture refused'; exit 92 ;;
esac
[[ -f "$source_root/$script" && ! -L "$source_root/$script" && ! -e "$app_root/.env" ]] || exit 93
name="pos-private-browser-$GITHUB_RUN_ID"
port=13307
webport=8192
secret='pos-ci-disposable-only'
root_secret=$(openssl rand -hex 24)
dbpid=''
server=''
trap 'if [[ -n "$server" ]]; then kill "$server" 2>/dev/null || true; fi; docker rm -f "$name" >/dev/null 2>&1 || true' EXIT
docker run --rm -d --name "$name" -p "127.0.0.1:$port:3306" \
  -e MARIADB_ROOT_PASSWORD="$root_secret" -e MARIADB_DATABASE="$schema" \
  -e MARIADB_USER=poslab -e MARIADB_PASSWORD="$secret" mariadb:11.8.9 --skip-log-bin
for _ in {1..60}; do
  if docker exec "$name" mariadb-admin -h127.0.0.1 -uroot "-p$root_secret" ping --silent >/dev/null 2>&1; then break; fi
  sleep 1
done
version=$(docker exec "$name" mariadb -uroot "-p$root_secret" -Nse 'SELECT VERSION()')
[[ "$version" == 11.8.9-* ]] || exit 94
[[ "$(docker exec "$name" mariadb -uroot "-p$root_secret" -Nse 'SELECT @@GLOBAL.log_bin')" == 0 ]] || exit 95
grants=$(docker exec "$name" mariadb -uroot "-p$root_secret" -Nse "SHOW GRANTS FOR 'poslab'@'%';")
if grep -F ' ON *.* ' <<< "$grants" | grep -Eqv '^GRANT USAGE ON \*\.\* TO '; then exit 96; fi
# The only DB client available to the fixture targets the fresh disposable instance.
dbcli="$RUNNER_TEMP/pos-fixture-dbcli"
cat > "$dbcli" <<DBCLI
#!/usr/bin/env bash
exec docker exec "$name" mariadb -u poslab -p"$secret" "$schema" "\$@"
DBCLI
chmod 700 "$dbcli"
cd "$app_root"
cat > .env <<ENV
CI_ENVIRONMENT = development
app.baseURL = 'http://127.0.0.1:$webport/'
app.allowedHostnames = '127.0.0.1:$webport,127.0.0.1,localhost'
POS_EXTRA_EXPORT_FORMATS = on
POS_MODERN_UI = on
throttle.capacity = 10000
ENV
for group in default development; do
cat >> .env <<ENV
database.$group.hostname = 127.0.0.1
database.$group.port = $port
database.$group.DBDriver = MySQLi
database.$group.DBPrefix = ospos_
database.$group.database = $schema
database.$group.username = poslab
database.$group.password = '$secret'
ENV
done
php spark migrate -n App
php spark env:provision
export ENCRYPTION_KEY="$(openssl rand -hex 32)"
if [[ "$script" == tools/acceptance/pos-34-payables.py ]]; then
  "$dbcli" -e "INSERT INTO ospos_app_config (\`key\`,value) VALUES ('language','arabic'),('language_code','ar-EG'),('number_locale','en_US'),('currency_symbol','ر.ي'),('currency_code','YER'),('timezone','Asia/Aden'),('dateformat','Y-m-d'),('timeformat','H:i:s'),('currency_decimals','0'),('cash_decimals','0'),('quantity_decimals','0'),('invoice_enable','1'),('country_codes','YE') ON DUPLICATE KEY UPDATE value=VALUES(value);"
fi
if [[ "$seed" == 1 ]]; then
  # The existing-mode demo seeder intentionally preserves shop config. Match
  # the Arabic/Yemen owner fixture explicitly, only in this disposable DB.
  "$dbcli" -e "INSERT INTO ospos_app_config (\`key\`,value) VALUES ('language','arabic'),('language_code','ar-EG'),('number_locale','en_US'),('currency_symbol','ر.ي'),('currency_code','YER'),('timezone','Asia/Aden'),('dateformat','Y-m-d'),('timeformat','H:i:s'),('currency_decimals','0'),('cash_decimals','0'),('quantity_decimals','0'),('invoice_enable','1'),('country_codes','YE'),('sales_show_purchase_cost','1') ON DUPLICATE KEY UPDATE value=VALUES(value); UPDATE ospos_employees SET language='arabic',language_code='ar-EG' WHERE username='admin';"
  POS_DEMO_SEED=existing POS_DEMO_DATABASE="$schema" php spark db:seed PosDemoSeeder
fi
php spark cache:clear
export POS_ACCEPTANCE_DATABASE="$schema" POS_URL="http://127.0.0.1:$webport" POS_DB_CLI="$dbcli" POS_WORKSPACE_FIXTURE_CLI="$dbcli"
export POS_TEST_USERNAME=admin POS_TEST_PASSWORD=pointofsale POS_HEADER_TEST_LAB=disposable POS_REPORTS_TEST_LAB=disposable POS_RECEIVING_DISPOSABLE=ospos_demo POS_MODERN_UI=on
export POS_CHROMIUM_EXECUTABLE
POS_CHROMIUM_EXECUTABLE=$(python - <<'PY'
from playwright.sync_api import sync_playwright
with sync_playwright() as p:
    print(p.chromium.executable_path)
PY
)
php -S "127.0.0.1:$webport" -t public > "$RUNNER_TEMP/pos-browser-server.log" 2>&1 &
server=$!
for _ in {1..30}; do if curl --fail --silent --max-time 2 "$POS_URL/login" >/dev/null; then break; fi; sleep 1; done
export POS_REPO_ROOT="$source_root"
if [[ "$script" == tools/acceptance/pos-44-customer-journeys.py ]]; then
  python "$source_root/tools/acceptance/pos-phase2.py"
  python "$source_root/tools/acceptance/pos-customer-workspace.py"
fi
python "$source_root/$script"
