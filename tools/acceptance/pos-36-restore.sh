#!/usr/bin/env bash
# Child of an isolated local run, after the live synthetic chain passes.
set -euo pipefail
[[ -n "${POS24_RUN_DIR-}" && "$(head -1 .env)" == '# POS24 synthetic isolated runner' ]]
source_db=${POS_ACCEPTANCE_DATABASE:?}
[[ "$source_db" =~ ^pos[a-z0-9_]*acceptance[a-z0-9_]*$ && ${#source_db} -lt 54 ]]
[[ "$(test-query -NBe 'SELECT DATABASE()')" == "$source_db" ]]
db="${source_db}_fxrestore"
port=${POS36_RESTORE_WEB_PORT:-8159}
[[ "$port" =~ ^[0-9]{4,5}$ && "$port" -lt 65536 && "$port" -gt 1024 ]]
! timeout 0.5 bash -c "exec 3<>/dev/tcp/127.0.0.1/$port" &>/dev/null
legacy_web=$(printf %s "$POS_URL" | cut -d: -f3 | cut -d/ -f1)
run="${POS24_RUN_DIR:?}"
cp .env "$run/restore-parent.env"
rollback() {
  if [[ -n "${restored_pid-}" ]]; then kill -- "-$restored_pid" 2>/dev/null || true; fi
  mv -- "$run/restore-parent.env" .env
}
trap rollback EXIT
# The source server is made quiescent by the surrounding runner; no mutation this point onward.
mariadb -e "CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL ON $db.* TO pos24@127.0.0.1;"
dump() { mariadb-dump --single-transaction --skip-lock-tables --skip-comments --order-by-primary --routines --events --triggers --hex-blob "$1"; }
dump "$source_db" >"$run/pos36-original.sql"
mariadb "$db" <"$run/pos36-original.sql"
dump "$db" >"$run/pos36-restored.sql"
cmp "$run/pos36-original.sql" "$run/pos36-restored.sql"
echo 'PASS POS-36 independent restore re-exports byte-identical synthetic ledgers and schema'
export POS_URL="http://127.0.0.1:$port/" POS_ACCEPTANCE_DATABASE="$db"
sed -i -e "s/127.0.0.1:$legacy_web/127.0.0.1:$port/g" -e "s/= '$source_db'/= '$db'/g" .env
setsid php -S "127.0.0.1:$port" -t public "$POS_RUNTIME_HOME/router.php" >"$run/pos36-restore-web.log" 2>&1 &
restored_pid=$!
for _ in {1..40}; do
  curl --noproxy '*' -fsS "$POS_URL"login >"$run/pos36-restore-login.html" 2>/dev/null &&
    grep -q login-form "$run/pos36-restore-login.html" && break
  sleep .25
done
grep -q login-form "$run/pos36-restore-login.html"
python3 -u tools/acceptance/pos-36-chain.py --read-only
