#!/usr/bin/env bash
# Runs the tool next to two throwaway WordPress sites in Docker.
# Usage: bash bin/demo.sh start|stop   (DEMO_PORT sets the port, default 8080)
set -u

TOOL_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${DEMO_PORT:-8080}"
LABEL="wp-ftp-controltower-demo=$PORT"
PREFIX="wp-ftp-controltower-demo-$PORT"
NETWORK="$PREFIX-net"
VOLUME="$PREFIX-dbdata"
DB="$PREFIX-db"
WEB="$PREFIX-web"
DB_ROOT_PASSWORD='Demo-Root-1'
DB_PASSWORD='Demo-Db-1'
ADMIN_LOGIN='siteadmin'
ADMIN_PASSWORD='Demo-Admin-1'
SECOND_LOGIN='editor'
SITES="site-one site-two"
PHP_TAG="php"

stop_demo() {
  local ids
  ids="$(docker ps -aq --filter "label=$LABEL")"
  [ -n "$ids" ] && docker rm -f -v $ids >/dev/null 2>&1
  ids="$(docker network ls -q --filter "label=$LABEL")"
  [ -n "$ids" ] && docker network rm $ids >/dev/null 2>&1
  ids="$(docker volume ls -q --filter "label=$LABEL")"
  [ -n "$ids" ] && docker volume rm -f $ids >/dev/null 2>&1
  return 0
}

fail() {
  echo "The demo could not start: $*" >&2
  stop_demo
  exit 1
}

wait_for() { # attempts, command...
  local attempts="$1" _
  shift
  for _ in $(seq "$attempts"); do "$@" && return 0; sleep 2; done
  return 1
}

write_wp_config() { # site folder, database name
  docker exec -i "$WEB" sh -c "cat > /var/www/html/$1/wp-config.php && chown www-data:www-data /var/www/html/$1/wp-config.php" <<CONFIG
<?$PHP_TAG
define('DB_NAME', '$2');
define('DB_USER', 'wpuser');
define('DB_PASSWORD', '$DB_PASSWORD');
define('DB_HOST', '$DB');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('AUTH_KEY', 'demo-auth-key');
define('SECURE_AUTH_KEY', 'demo-secure-auth-key');
define('LOGGED_IN_KEY', 'demo-logged-in-key');
define('NONCE_KEY', 'demo-nonce-key');
define('AUTH_SALT', 'demo-auth-salt');
define('SECURE_AUTH_SALT', 'demo-secure-auth-salt');
define('LOGGED_IN_SALT', 'demo-logged-in-salt');
define('NONCE_SALT', 'demo-nonce-salt');
\$table_prefix = 'wp_';
define('WP_DEBUG', false);
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}
require_once ABSPATH . 'wp-settings.php';
CONFIG
}

install_site() { # site folder
  local site="$1" database
  database="$(echo "$site" | tr '-' '_')"
  docker exec "$DB" mariadb -uroot -p"$DB_ROOT_PASSWORD" -e \
    "CREATE DATABASE IF NOT EXISTS $database; GRANT ALL ON $database.* TO 'wpuser'@'%';" || return 1
  docker exec "$WEB" sh -c "cp -a /usr/src/wordpress /var/www/html/$site && chown -R www-data:www-data /var/www/html/$site" || return 1
  write_wp_config "$site" "$database" || return 1
  wait_for 30 curl -sf -o /dev/null --max-time 10 "http://localhost:$PORT/$site/wp-admin/install.php" || return 1
  curl -s --max-time 120 -o /dev/null \
    --data-urlencode "weblog_title=Demo $site" --data-urlencode "user_name=$ADMIN_LOGIN" \
    --data-urlencode "admin_password=$ADMIN_PASSWORD" --data-urlencode "admin_password2=$ADMIN_PASSWORD" \
    --data-urlencode 'pw_weak=1' --data-urlencode 'admin_email=admin@example.com' \
    --data-urlencode 'blog_public=0' --data-urlencode 'Submit=Install WordPress' \
    --data-urlencode 'language=' "http://localhost:$PORT/$site/wp-admin/install.php?step=2" || return 1
  docker exec "$WEB" php -r "
    require '/var/www/html/$site/wp-load.php';
    \$id = wp_insert_user(['user_login' => '$SECOND_LOGIN', 'user_email' => 'editor@example.com',
      'user_pass' => '$ADMIN_PASSWORD', 'role' => 'editor']);
    exit(is_wp_error(\$id) ? 1 : 0);" >/dev/null || return 1
  curl -sf -o /dev/null --max-time 60 "http://localhost:$PORT/$site/"
}

install_tool() {
  local build=/tmp/make-config item
  docker exec "$WEB" mkdir -p "$build/bin" || return 1
  for item in index.php .htaccess src lib assets; do
    docker cp "$TOOL_DIR/$item" "$WEB:$build/" || return 1
  done
  docker cp "$TOOL_DIR/bin/make-config.php" "$WEB:$build/bin/" || return 1
  docker cp "$TOOL_DIR/bin/check-all.php" "$WEB:$build/bin/" || return 1
  SETUP_LINE="$(printf 'localhost:%s\n\n' "$PORT" | docker exec -i "$WEB" php "$build/bin/make-config.php" | grep 'Setup code')" || return 1
  docker exec "$WEB" sh -c "mv $build/dist/wp-ftp-controltower /var/www/html/wp-ftp-controltower && rm -rf $build && chown -R www-data:www-data /var/www/html/wp-ftp-controltower" || return 1
}

start_demo() {
  docker info >/dev/null 2>&1 || { echo "Docker is not running. Start Docker Desktop and run this command again." >&2; exit 1; }
  stop_demo
  if nc -z 127.0.0.1 "$PORT" >/dev/null 2>&1; then
    echo "Port $PORT is in use. Run the command with another port, for example: DEMO_PORT=8081 bash bin/demo.sh start" >&2
    exit 1
  fi
  echo "Starting the demo. The first run downloads the images and can take a few minutes."

  docker network create --label "$LABEL" "$NETWORK" >/dev/null || fail "Docker could not create the network."
  docker volume create --label "$LABEL" "$VOLUME" >/dev/null || fail "Docker could not create the storage."
  docker run -d --label "$LABEL" --name "$DB" --network "$NETWORK" -v "$VOLUME:/var/lib/mysql" \
    -e MARIADB_ROOT_PASSWORD="$DB_ROOT_PASSWORD" -e MARIADB_USER=wpuser -e MARIADB_PASSWORD="$DB_PASSWORD" \
    mariadb:10.11 >/dev/null || fail "Docker could not start the database."
  wait_for 60 docker exec "$DB" mariadb -uroot -p"$DB_ROOT_PASSWORD" -e 'SELECT 1' >/dev/null 2>&1 \
    || fail "The database did not become ready."
  docker run -d --label "$LABEL" --name "$WEB" --network "$NETWORK" -p "127.0.0.1:$PORT:80" \
    --entrypoint apache2-foreground wordpress:php8.3-apache >/dev/null \
    || fail "Docker could not start the web server."
  wait_for 30 curl -s -o /dev/null --max-time 10 "http://localhost:$PORT/" || fail "The web server did not answer."

  local site
  for site in $SITES; do
    install_site "$site" || fail "WordPress $site could not be installed."
  done
  install_tool || fail "The tool could not be installed."

  echo
  echo "The demo is running. Use Chrome or Firefox. Safari does not accept the tool's cookie on http://localhost."
  echo
  echo "Tool:        http://localhost:$PORT/wp-ftp-controltower/"
  echo "$SETUP_LINE"
  echo "Site one:    http://localhost:$PORT/site-one/"
  echo "Site two:    http://localhost:$PORT/site-two/"
  echo "Demo administrator: $ADMIN_LOGIN  password: $ADMIN_PASSWORD"
  echo "Stop the demo: DEMO_PORT=$PORT bash bin/demo.sh stop"
}

case "${1:-}" in
  start) start_demo ;;
  stop)
    docker info >/dev/null 2>&1 || { echo "Docker is not running." >&2; exit 1; }
    stop_demo
    echo "The demo is stopped."
    ;;
  *) echo "Usage: bash bin/demo.sh start|stop" >&2; exit 1 ;;
esac
