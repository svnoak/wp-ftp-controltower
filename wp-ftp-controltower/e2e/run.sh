#!/usr/bin/env bash
# End-to-end check of the tool against real WordPress installations.
set -u

TOOL_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
RUN_ID="wpftpct-e2e-$$-$RANDOM"
LABEL="wpftpct-e2e=$RUN_ID"
WORK_DIR="$(mktemp -d)"
DB_ROOT_PASSWORD='Root-Pass-1'
DB_PASSWORD='Db-Pass-1'
ADMIN_LOGIN='siteadmin'
ADMIN_PASSWORD='Old-Admin-Pass-1'
FAILURES=0

IMAGES=("wordpress:6.7-php8.1-apache" "wordpress:php8.3-apache")
HASH_PREFIXES=('$P$' '$wp$')

cleanup() {
  local ids
  ids="$(docker ps -aq --filter "label=$LABEL")"
  [ -n "$ids" ] && docker rm -f -v $ids >/dev/null 2>&1
  ids="$(docker network ls -q --filter "label=$LABEL")"
  [ -n "$ids" ] && docker network rm $ids >/dev/null 2>&1
  ids="$(docker volume ls -q --filter "label=$LABEL")"
  [ -n "$ids" ] && docker volume rm -f $ids >/dev/null 2>&1
  rm -rf "$WORK_DIR"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

die() { echo "FATAL: $*" >&2; exit 1; }

check() {
  local label="$1"; shift
  if "$@"; then
    echo "  PASS $label"
  else
    echo "  FAIL $label"
    FAILURES=$((FAILURES + 1))
  fi
}

negate() { ! "$@"; }

http_code() { # cookie jar, path
  curl -s -o /dev/null -w '%{http_code}' --max-time 60 -b "$1" "$BASE/$2"
}

opens() { [ "$(http_code "$1" "$2")" = 200 ]; }

login() { # jar, user, password
  rm -f "$1"
  local code
  code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 60 -c "$1" \
    -b 'wordpress_test_cookie=WP Cookie check' \
    --data-urlencode "log=$2" --data-urlencode "pwd=$3" \
    --data-urlencode 'wp-submit=Log In' --data-urlencode "redirect_to=$BASE/wp-admin/" \
    --data-urlencode 'testcookie=1' "$BASE/wp-login.php")"
  [ "$code" = 302 ] && grep -q wordpress_logged_in "$1"
}

stored_hash() {
  docker exec "$DB" mariadb -uroot -p"$DB_ROOT_PASSWORD" -N -e \
    "SELECT user_pass FROM wordpress.wp_users WHERE user_login='$1'"
}

hash_has_prefix() { [[ "$(stored_hash "$1")" == "$2"* ]]; }

page_lists() { # jar, path, text
  curl -s --max-time 60 -b "$1" "$BASE/$2" | grep -qF "$3"
}

tool() { docker exec "$WP" php /opt/wp-ftp-controltower/e2e/cli.php "$1" /var/www/html "${@:2}"; }

wait_for() { # attempts, command...
  local attempts="$1"; shift
  for _ in $(seq "$attempts"); do "$@" && return 0; sleep 2; done
  return 1
}

run_image() { # index
  local n="$1" image="${IMAGES[$1]}" prefix="${HASH_PREFIXES[$1]}"
  local net="$RUN_ID-net-$n" DB="$RUN_ID-db-$n" WP="$RUN_ID-wp-$n"
  local jar="$WORK_DIR/$n"
  echo "== $image"

  docker network create --label "$LABEL" "$net" >/dev/null || die "network"
  docker volume create --label "$LABEL" "$RUN_ID-dbdata-$n" >/dev/null || die "volume"
  docker volume create --label "$LABEL" "$RUN_ID-html-$n" >/dev/null || die "volume"
  docker run -d --pull=never --label "$LABEL" --name "$DB" --network "$net" \
    -v "$RUN_ID-dbdata-$n:/var/lib/mysql" \
    -e MARIADB_ROOT_PASSWORD="$DB_ROOT_PASSWORD" -e MARIADB_DATABASE=wordpress \
    -e MARIADB_USER=wpuser -e MARIADB_PASSWORD="$DB_PASSWORD" \
    mariadb:10.11 >/dev/null || die "database start"
  wait_for 60 docker exec "$DB" mariadb -uwpuser -p"$DB_PASSWORD" -e 'SELECT 1' wordpress >/dev/null 2>&1 \
    || die "database not ready"

  docker run -d --pull=never --label "$LABEL" --name "$WP" --network "$net" \
    -p 127.0.0.1::80 -v "$RUN_ID-html-$n:/var/www/html" \
    -v "$TOOL_DIR:/opt/wp-ftp-controltower:ro" \
    -e WORDPRESS_DB_HOST="$DB" -e WORDPRESS_DB_USER=wpuser \
    -e WORDPRESS_DB_PASSWORD="$DB_PASSWORD" -e WORDPRESS_DB_NAME=wordpress \
    "$image" >/dev/null || die "WordPress start"
  wait_for 60 docker exec "$WP" test -f /var/www/html/wp-config.php || die "WordPress files missing"
  docker exec -i "$WP" sh -c 'cat > /var/www/html/wp-config.php && chown www-data:www-data /var/www/html/wp-config.php' <<CONFIG || die "wp-config"
<?php
define('DB_NAME', 'wordpress');
define('DB_USER', 'wpuser');
define('DB_PASSWORD', '$DB_PASSWORD');
define('DB_HOST', '$DB');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('AUTH_KEY', 'e2e-auth-key');
define('SECURE_AUTH_KEY', 'e2e-secure-auth-key');
define('LOGGED_IN_KEY', 'e2e-logged-in-key');
define('NONCE_KEY', 'e2e-nonce-key');
define('AUTH_SALT', 'e2e-auth-salt');
define('SECURE_AUTH_SALT', 'e2e-secure-auth-salt');
define('LOGGED_IN_SALT', 'e2e-logged-in-salt');
define('NONCE_SALT', 'e2e-nonce-salt');
\$table_prefix = 'wp_';
define('WP_DEBUG', false);
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
require_once ABSPATH . 'wp-settings.php';
CONFIG

  local port
  port="$(docker port "$WP" 80/tcp | head -1 | sed 's/.*://')"
  BASE="http://127.0.0.1:$port"
  wait_for 60 curl -sf -o /dev/null --max-time 10 "$BASE/wp-admin/install.php" || die "WordPress not reachable"
  curl -s --max-time 120 -o "$WORK_DIR/install.html" \
    --data-urlencode 'weblog_title=E2E' --data-urlencode "user_name=$ADMIN_LOGIN" \
    --data-urlencode "admin_password=$ADMIN_PASSWORD" --data-urlencode "admin_password2=$ADMIN_PASSWORD" \
    --data-urlencode 'pw_weak=1' --data-urlencode 'admin_email=admin@example.com' \
    --data-urlencode 'blog_public=0' --data-urlencode 'Submit=Install WordPress' \
    --data-urlencode 'language=' "$BASE/wp-admin/install.php?step=2"
  check "install and administrator login" login "$jar.admin" "$ADMIN_LOGIN" "$ADMIN_PASSWORD"
  opens "$jar.admin" wp-admin/ || die "administrator cannot open wp-admin"

  local new_password
  new_password="$(tool reset "$ADMIN_LOGIN")" || die "reset failed: $new_password"
  check "tool lists the administrator" tool users
  check "old cookies are rejected" negate opens "$jar.admin" wp-admin/
  check "old password fails" negate login "$jar.old" "$ADMIN_LOGIN" "$ADMIN_PASSWORD"
  check "new password logs in" login "$jar.new" "$ADMIN_LOGIN" "$new_password"
  check "new session opens wp-admin" opens "$jar.new" wp-admin/
  check "stored hash format after first login ($prefix)" hash_has_prefix "$ADMIN_LOGIN" "$prefix"
  check "second login with new password" login "$jar.again" "$ADMIN_LOGIN" "$new_password"
  check "second session opens wp-admin" opens "$jar.again" wp-admin/

  local editor_password subscriber_password
  editor_password="$(tool add e2e-editor editor@example.com editor)" || die "add editor: $editor_password"
  subscriber_password="$(tool add e2e-subscriber subscriber@example.com subscriber)" || die "add subscriber: $subscriber_password"
  check "editor logs in" login "$jar.editor" e2e-editor "$editor_password"
  check "editor opens post-new.php" opens "$jar.editor" wp-admin/post-new.php
  check "subscriber logs in" login "$jar.subscriber" e2e-subscriber "$subscriber_password"
  check "subscriber cannot open post-new.php" negate opens "$jar.subscriber" wp-admin/post-new.php
  check "users page lists the editor as editor" page_lists "$jar.again" 'wp-admin/users.php?role=editor' '>e2e-editor</a>'
  check "users page lists the subscriber as subscriber" page_lists "$jar.again" 'wp-admin/users.php?role=subscriber' '>e2e-subscriber</a>'
  check "editor is not listed as subscriber" negate page_lists "$jar.again" 'wp-admin/users.php?role=subscriber' '>e2e-editor</a>'
  check "subscriber is not listed as editor" negate page_lists "$jar.again" 'wp-admin/users.php?role=editor' '>e2e-subscriber</a>'
}

lint_tool() {
  docker run --rm --pull=never --label "$LABEL" -v "$TOOL_DIR:/tool:ro" php:8.0-cli sh -c \
    'status=0; for file in $(find /tool -name "*.php"); do php -l "$file" >/dev/null || status=1; done; exit $status'
}

echo "== php -l in php:8.0-cli"
check "every PHP file passes php -l" lint_tool

for index in "${!IMAGES[@]}"; do
  run_image "$index"
done

if [ "$FAILURES" -ne 0 ]; then
  echo "$FAILURES check(s) failed."
  exit 1
fi
echo "All checks passed."
