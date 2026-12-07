#!/usr/bin/env bash
# End-to-end check of the local demo started by bin/demo.sh.
set -u

TOOL_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DEMO="$TOOL_DIR/bin/demo.sh"
PORT=18080
BASE="http://localhost:$PORT"
OUTPUT_FILE="$(mktemp)"
STATE_BEFORE=""
FAILURES=0

stop_demo() { DEMO_PORT=$PORT bash "$DEMO" stop >/dev/null 2>&1; }

cleanup() {
  stop_demo
  rm -f "$OUTPUT_FILE"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

check() {
  local label="$1"; shift
  if "$@"; then
    echo "  PASS $label"
  else
    echo "  FAIL $label"
    FAILURES=$((FAILURES + 1))
  fi
}

is_zero() { [ "$1" -eq 0 ]; }

prints_address() { grep -qF "http://localhost:$PORT/wp-ftp-controltower/" "$OUTPUT_FILE"; }

prints_setup_code() {
  grep -Eq 'Setup code.*[A-Z][a-z]+-[A-Z][a-z]+-[0-9]{4}' "$OUTPUT_FILE"
}

http_code() { curl -s -o /dev/null -w '%{http_code}' --max-time 60 "$1"; }

is_ok() { [ "$(http_code "$1")" = 200 ]; }

is_not_found() { [ "$(http_code "$1")" = 404 ]; }

page_has() { curl -s --max-time 60 "$1" | grep -qF "$2"; }

project_state() {
  local name
  for name in config.php data; do
    if [ -e "$TOOL_DIR/$name" ]; then printf '%s=present ' "$name"; else printf '%s=absent ' "$name"; fi
  done
}

same_project_state() { [ "$(project_state)" = "$STATE_BEFORE" ]; }

no_demo_containers() { [ -z "$(docker ps -aq --filter "label=wp-ftp-controltower-demo=$PORT")" ]; }

echo "== demo on port $PORT"
STATE_BEFORE="$(project_state)"

DEMO_PORT=$PORT bash "$DEMO" start >"$OUTPUT_FILE" 2>&1
start_status=$?
check "start exits 0" is_zero "$start_status"
check "start prints the tool address" prints_address
check "start prints a setup code" prints_setup_code
check "tool page returns 200 with the register form" \
  bash -c "curl -s --max-time 60 '$BASE/wp-ftp-controltower/' | grep -qF 'id=\"register-form\"'"
check "tool page has the administrator name field" \
  bash -c "curl -s --max-time 60 '$BASE/wp-ftp-controltower/' | grep -qF 'id=\"admin-name\"'"
check "site-one answers 200" is_ok "$BASE/site-one/"
check "site-two answers 200" is_ok "$BASE/site-two/"
check "WpConfig.php is not served" is_not_found "$BASE/wp-ftp-controltower/src/WpConfig.php"
check "project config.php and data/ are unchanged" same_project_state

echo "== stop on port $PORT"
DEMO_PORT=$PORT bash "$DEMO" stop >"$OUTPUT_FILE" 2>&1
stop_status=$?
check "stop exits 0" is_zero "$stop_status"
check "no containers carry the demo label" no_demo_containers

if [ "$FAILURES" -ne 0 ]; then
  echo "$FAILURES check(s) failed."
  exit 1
fi
echo "All checks passed."
