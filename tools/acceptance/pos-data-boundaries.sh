#!/usr/bin/env bash
# Disposable loopback only; no database or user data required.
set -euo pipefail
cd "$(dirname "$0")/../.."
php_bin=${POS_PHP:-php}
port=${POS_BOUNDARY_PORT:-8194}
[[ "$port" =~ ^81[0-9][0-8]$ ]] || exit 2
other=$((port+1))
tmp=$(mktemp -d)
pids=()
cleanup() { for pid in "${pids[@]}"; do kill "$pid" 2>/dev/null || :; wait "$pid" 2>/dev/null || :; done; rm -rf "$tmp"; }
trap cleanup EXIT
check_deny() {
  local url=$1 label=$2 code
  for i in {1..20}; do
    if code=$(curl -sS --max-time 2 -o "$tmp/body" -w '%{http_code}' "$url" 2>/dev/null); then break; fi
    sleep .2
  done
  [[ "$code" == 503 ]] && [[ $(cat "$tmp/body") == 'Service unavailable.' ]] || { echo "FAIL $label"; exit 1; }
  echo "PASS $label"
}
"$php_bin" -S "127.0.0.1:$port" -t . tools/serve-pos.php >"$tmp/root.log" 2>&1 & pids+=("$!")
check_deny "http://127.0.0.1:$port/.env" 'wrong document root fails closed'
CI_ENVIRONMENT=testing "$php_bin" -S "127.0.0.1:$other" -t public tools/serve-pos.php >"$tmp/testing.log" 2>&1 & pids+=("$!")
check_deny "http://127.0.0.1:$other/login" 'HTTP testing environment fails closed'
