#!/usr/bin/env bash
# The connector plugin, end to end (quality review M8): a scratch WordPress
# with WooCommerce runs the plugin from this repository against a local Brain
# Bank, with the real signed protocol. Used by the Build workflow (job
# "plugin") and by hand:
#
#   DB_ROOT_PASSWORD=root connector/wordpress/tests/ci.sh
#
# Needs: PHP 8.2+ with mysqli, pdo_mysql and sodium; a MariaDB or MySQL root
# login; the repository's vendor/ (composer install). Everything else goes in
# $WORK (default: a new temporary folder): WordPress, WooCommerce, the .env.
# Never point it at a real site or a real Brain Bank database.
set -euo pipefail

ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)
TESTS="$ROOT/connector/wordpress/tests"
WORK=${WORK:-$(mktemp -d)}
WP_VERSION=${WP_VERSION:-6.8.3}
WC_VERSION=${WC_VERSION:-10.3.4}
DB_HOST=${DB_HOST:-127.0.0.1}
DB_ROOT_USER=${DB_ROOT_USER:-root}
DB_ROOT_PASSWORD=${DB_ROOT_PASSWORD:-}
BB_PORT=${BB_PORT:-8099}
WP_PORT=${WP_PORT:-8098}
WP="$WORK/wordpress"
export BRAIN_BANK_PRIVATE="$WORK/bb-private"

mysql_root() { mysql -h"$DB_HOST" -u"$DB_ROOT_USER" ${DB_ROOT_PASSWORD:+-p"$DB_ROOT_PASSWORD"} "$@"; }
wp() { php "$WORK/wp-cli.phar" --path="$WP" --allow-root "$@"; }
step() { echo; echo "== $*"; }

pids=()
cleanup() {
	php "$TESTS/brain-bank.php" release >/dev/null 2>&1 || true
	for pid in "${pids[@]}"; do kill "$pid" 2>/dev/null || true; done
}
trap cleanup EXIT

step "Scratch databases"
mysql_root -e "
	DROP DATABASE IF EXISTS bbe2e_core; DROP DATABASE IF EXISTS bbe2e_public; DROP DATABASE IF EXISTS bbe2e_wp;
	CREATE DATABASE bbe2e_core; CREATE DATABASE bbe2e_public; CREATE DATABASE bbe2e_wp;
	CREATE USER IF NOT EXISTS 'bbe2e'@'%' IDENTIFIED BY 'bbe2e';
	CREATE USER IF NOT EXISTS 'bbe2e'@'localhost' IDENTIFIED BY 'bbe2e';
	GRANT ALL ON bbe2e_core.* TO 'bbe2e'@'%'; GRANT ALL ON bbe2e_public.* TO 'bbe2e'@'%'; GRANT ALL ON bbe2e_wp.* TO 'bbe2e'@'%';
	GRANT ALL ON bbe2e_core.* TO 'bbe2e'@'localhost'; GRANT ALL ON bbe2e_public.* TO 'bbe2e'@'localhost'; GRANT ALL ON bbe2e_wp.* TO 'bbe2e'@'localhost';"

step "Brain Bank on http://127.0.0.1:$BB_PORT"
mkdir -p "$BRAIN_BANK_PRIVATE"
cat > "$BRAIN_BANK_PRIVATE/.env" <<ENV
APP_NAME="Brain Bank"
APP_ENV=local
APP_DEBUG=false
APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));')
APP_URL=http://127.0.0.1:$BB_PORT
LOG_CHANNEL=single
LOG_LEVEL=warning
DB_CORE_HOST=$DB_HOST
DB_CORE_DATABASE=bbe2e_core
DB_CORE_USERNAME=bbe2e
DB_CORE_PASSWORD=bbe2e
DB_PUBLIC_HOST=$DB_HOST
DB_PUBLIC_DATABASE=bbe2e_public
DB_PUBLIC_USERNAME=bbe2e
DB_PUBLIC_PASSWORD=bbe2e
SESSION_DRIVER=file
CACHE_STORE=file
QUEUE_CONNECTION=sync
MAIL_MAILER=log
BRAINBANK_AUTO_MIGRATE=false
BRAIN_BANK_FILES=$WORK/bb-files
ENV
(cd "$ROOT" && php artisan migrate --force --no-interaction >/dev/null)
read -r CONNECTOR_ID SECRET < <(php "$TESTS/brain-bank.php" company)
(cd "$ROOT/public" && PHP_CLI_SERVER_WORKERS=4 exec php -S "127.0.0.1:$BB_PORT" >"$WORK/brain-bank-server.log" 2>&1) &
pids+=($!)

step "WordPress $WP_VERSION + WooCommerce $WC_VERSION on http://127.0.0.1:$WP_PORT"
[ -f "$WORK/wp-cli.phar" ] || curl -fsSL -o "$WORK/wp-cli.phar" https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
[ -d "$WP" ] || git clone -q --depth 1 --branch "$WP_VERSION" https://github.com/WordPress/WordPress "$WP"
[ -f "$WORK/woocommerce.zip" ] || curl -fsSL -o "$WORK/woocommerce.zip" "https://github.com/woocommerce/woocommerce/releases/download/$WC_VERSION/woocommerce.zip"
rm -f "$WP/wp-config.php"
wp config create --dbname=bbe2e_wp --dbuser=bbe2e --dbpass=bbe2e --dbhost="$DB_HOST" --skip-check --quiet
wp core install --url="http://127.0.0.1:$WP_PORT" --title="Connector test" --admin_user=admin --admin_password=admin-e2e-only --admin_email=admin@example.test --skip-email --quiet
# wp-cli guesses a /wordpress sub-folder from the folder name; the site is served at the root.
wp option update home "http://127.0.0.1:$WP_PORT" --quiet
wp option update siteurl "http://127.0.0.1:$WP_PORT" --quiet
wp plugin install "$WORK/woocommerce.zip" --activate --force --quiet
# A new store starts in "coming soon" mode: visitors (and the product pages the plugin reads) would get that page.
wp option update woocommerce_coming_soon no --quiet
wp theme activate twentytwentyfive --quiet
mkdir -p "$WP/wp-content/mu-plugins"
cp "$TESTS/mu-scratch-site.php" "$WP/wp-content/mu-plugins/"
rm -rf "$WP/wp-content/plugins/brain-bank-connector"
cp -R "$ROOT/connector/wordpress/brain-bank-connector" "$WP/wp-content/plugins/"
wp plugin activate brain-bank-connector --quiet
(cd "$WP" && PHP_CLI_SERVER_WORKERS=4 exec php -S "127.0.0.1:$WP_PORT" >"$WORK/wordpress-server.log" 2>&1) &
pids+=($!)
for i in $(seq 1 30); do
	curl -fs -o /dev/null "http://127.0.0.1:$WP_PORT/" && [ "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$BB_PORT/")" != 000 ] && break
	sleep 1
done

step "PHP lint"
for f in $(find "$ROOT/connector/wordpress/brain-bank-connector" -name '*.php'); do php -l "$f" >/dev/null; done
echo "  ok   every file parses"

step "Seed products"
php "$TESTS/seed.php" "$WP"

step "Plugin checks inside WordPress (faked answers)"
php "$TESTS/checks.php" "$WP"

step "Send every family to Brain Bank"
export BB_URL="http://127.0.0.1:$BB_PORT" BB_CONNECTOR_ID="$CONNECTOR_ID" BB_SECRET="$SECRET"
php "$TESTS/send-family.php" "$WP" --all

step "Send again: every file is already in Brain Bank"
out=$(php "$TESTS/send-family.php" "$WP" mount-on-metal-tags)
echo "$out"
echo "$out" | grep -q " 0 sent, " || { echo "  FAIL files were sent again"; exit 1; }

step "Brain Bank updating after a deploy (real 503), then Resume"
php "$TESTS/brain-bank.php" hold
out=$(php "$TESTS/send-family.php" "$WP" fixed-readers --restart --no-ping --no-wait || true)
echo "$out"
echo "$out" | grep -q "being updated" || { echo "  FAIL the plugin did not report the update"; exit 1; }
php "$TESTS/brain-bank.php" release
php "$TESTS/send-family.php" "$WP" fixed-readers

step "What Brain Bank received"
php "$TESTS/brain-bank.php" verify

step "Change batches: publish, apply on the site, see the product pages"
php "$TESTS/brain-bank.php" publish
php "$TESTS/sync.php" "$WP" apply --expect='{"MOM-2": ["Read range: 6 m", "Mounting surface: metal containers"], "MOM-3": ["Response time: <5 ms"], "MOM-4": ["IP rating: IP67"]}'
php "$TESTS/brain-bank.php" verify-sync applied '["Read range: 6, Mounting surface: metal containers", "Response time: <5", "IP rating: IP67"]'

step "Change batches: a fact withdrawn, a value corrected"
php "$TESTS/brain-bank.php" change
php "$TESTS/sync.php" "$WP" apply --expect='{"MOM-2": ["Read range: 6 m", "Mounting surface: metal containers"], "MOM-3": [], "MOM-4": ["IP rating: IP68"]}'
php "$TESTS/brain-bank.php" verify-sync applied '["Read range: 6, Mounting surface: metal containers", "IP rating: IP68"]'

step "Change batches: undo puts back only what is still public, then apply again"
php "$TESTS/sync.php" "$WP" undo --expect='{"MOM-2": ["Read range: 6 m", "Mounting surface: metal containers"], "MOM-3": [], "MOM-4": []}'
php "$TESTS/brain-bank.php" verify-sync undone '["Read range: 6, Mounting surface: metal containers"]'
# The RFID Canada site has a classic theme: the tab must show there as well as in the block theme above.
wp theme activate twentynineteen --quiet
php "$TESTS/sync.php" "$WP" apply --expect='{"MOM-2": ["Read range: 6 m", "Mounting surface: metal containers"], "MOM-4": ["IP rating: IP68"]}'
php "$TESTS/brain-bank.php" verify-sync applied '["Read range: 6, Mounting surface: metal containers", "IP rating: IP68"]'

step "Website chat box: a visitor talks to the site's relay, the real Brain Bank answers, the enquiry form is sent"
php "$TESTS/brain-bank.php" advisor on
php "$TESTS/advisor.php" "$WP" "http://127.0.0.1:$WP_PORT" on
php "$TESTS/brain-bank.php" verify-advisor

step "Website chat box: switched off in Brain Bank"
php "$TESTS/brain-bank.php" advisor off
php "$TESTS/advisor.php" "$WP" "http://127.0.0.1:$WP_PORT" off

echo
echo "Connector end-to-end test passed."
