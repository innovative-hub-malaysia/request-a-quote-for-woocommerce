#!/usr/bin/env bash
# Build a disposable LOCAL WordPress + WooCommerce for the RAQ tests.
#
#   tests/local-wp-setup.sh <dir> [port]        (port default 8732)
#
# - SQLite (sqlite-database-integration drop-in), PHP's built-in server: no MySQL, no Docker.
# - This plugin is symlinked in from the working tree, so the tests run the code you are editing.
# - A test-only full-page cache (wp-content/advanced-cache.php) serves stored copies of GET pages
#   before WordPress loads, the way WP Rocket / LiteSpeed Cache do. tests/cache-nonce-test.sh fills it.
# - Mail is short-circuited (pre_wp_mail), WP-Cron and every auto-update are off, so nothing leaves
#   the machine and nothing overwrites the symlinked plugin.
#
# LOCAL ONLY. Never point any of this at a live site: the tests add to the list and submit quotes.
set -euo pipefail

DIR=${1:?usage: tests/local-wp-setup.sh <dir> [port]}
PORT=${2:-8732}
URL="http://127.0.0.1:$PORT"
PLUGIN_SRC=$(cd "$(dirname "$0")/.." && pwd)
SLUG=request-a-quote-for-woocommerce
# WooCommerce's first activation on SQLite needs more than wp-cli's default 128M.
export WP_CLI_PHP_ARGS="${WP_CLI_PHP_ARGS:--d memory_limit=1024M}"

mkdir -p "$DIR"
DIR=$(cd "$DIR" && pwd)
cd "$DIR"

if [ ! -f wp-load.php ]; then
  wp core download --quiet
fi

# SQLite drop-in.
if [ ! -f wp-content/db.php ]; then
  TMPZ=$(mktemp -d)
  curl -sSL -o "$TMPZ/sqlite.zip" https://downloads.wordpress.org/plugin/sqlite-database-integration.latest-stable.zip
  unzip -q -o "$TMPZ/sqlite.zip" -d wp-content/plugins/
  rm -rf "$TMPZ"
  sed -e "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$DIR/wp-content/plugins/sqlite-database-integration#" \
      -e "s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#" \
      wp-content/plugins/sqlite-database-integration/db.copy > wp-content/db.php
fi

if [ ! -f wp-config.php ]; then
  wp config create --dbname=wp --dbuser=wp --dbpass=wp --dbhost=localhost --skip-check --quiet
  wp config set WP_CACHE true --raw --quiet
  wp config set DISABLE_WP_CRON true --raw --quiet
  wp config set AUTOMATIC_UPDATER_DISABLED true --raw --quiet
  wp config set RAQ_DISABLE_AUTO_UPDATE true --raw --quiet
  wp config set WP_DEBUG false --raw --quiet
  wp config set WP_MEMORY_LIMIT 512M --quiet
fi

# Router for `php -S`: real files are served as-is (PHP files executed), the rest goes to WordPress.
cat > router.php <<'PHP'
<?php
$root = __DIR__;
$path = urldecode( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
if ( '/' !== $path && file_exists( $root . $path ) && ! is_dir( $root . $path ) ) {
	return false;
}
if ( is_dir( $root . $path ) && file_exists( rtrim( $root . $path, '/' ) . '/index.php' ) ) {
	return false;
}
$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root . '/index.php';
require $root . '/index.php';
PHP

# Test-only full-page cache.
mkdir -p wp-content/raq-test-cache
cat > wp-content/advanced-cache.php <<'PHP'
<?php
// TEST-ONLY full-page cache (tests/local-wp-setup.sh). Serves a stored copy of a GET page before
// WordPress loads, like WP Rocket / LiteSpeed Cache, to anyone not logged in.
if ( 'GET' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) {
	return;
}
foreach ( array_keys( $_COOKIE ) as $raq_test_cookie ) {
	if ( 0 === strpos( $raq_test_cookie, 'wordpress_logged_in_' ) ) {
		return;
	}
}
$raq_test_copy = __DIR__ . '/raq-test-cache/' . md5( $_SERVER['REQUEST_URI'] ) . '.html';
if ( is_file( $raq_test_copy ) ) {
	header( 'Content-Type: text/html; charset=UTF-8' );
	header( 'X-RAQ-Test-Cache: hit' );
	readfile( $raq_test_copy );
	exit;
}
PHP

mkdir -p wp-content/mu-plugins
cat > wp-content/mu-plugins/raq-test-harness.php <<'PHP'
<?php
/**
 * Plugin Name: RAQ test harness (local only)
 * Description: No mail leaves this install; optional legacy-WooCommerce guest nonce mode.
 */
add_filter( 'pre_wp_mail', '__return_true' );

/*
 * WooCommerce before the `woocommerce*` prefix check swapped a guest's nonce uid for the session
 * customer id on EVERY action, so a guest's nonce changed the moment their first Add to Quote issued
 * the session cookie. `wp option update raq_test_legacy_wc_nonce 1` replays that here.
 */
add_filter(
	'nonce_user_logged_out',
	static function ( $uid ) {
		if ( get_option( 'raq_test_legacy_wc_nonce' ) && function_exists( 'WC' ) && WC()->session && WC()->session->has_session() ) {
			return WC()->session->get_customer_id();
		}
		return $uid;
	},
	20
);

/*
 * Page-cache purge stand-ins for the upgrade-purge check (tests/cache-nonce-test.sh section 6):
 * `wp option update raq_test_purge_stubs 1` makes LiteSpeed's API action and WP Rocket's
 * rocket_clean_domain() exist, each counting its calls in an option.
 */
if ( get_option( 'raq_test_purge_stubs' ) ) {
	add_action(
		'litespeed_purge_all',
		static function () {
			update_option( 'raq_test_purge_litespeed', (int) get_option( 'raq_test_purge_litespeed' ) + 1 );
		}
	);
	if ( ! function_exists( 'rocket_clean_domain' ) ) {
		function rocket_clean_domain() {
			update_option( 'raq_test_purge_rocket', (int) get_option( 'raq_test_purge_rocket' ) + 1 );
		}
	}
}

/*
 * Stale persistent object cache stand-in: `wp option update raq_test_stale_version 1.3.1` makes
 * get_option( 'raq_version' ) return that value whatever the database holds, the way a stale cached
 * alloptions would (update_option() then finds nothing to change in the DB and returns false).
 */
if ( get_option( 'raq_test_stale_version' ) ) {
	add_filter(
		'pre_option_raq_version',
		static function () {
			return get_option( 'raq_test_stale_version' );
		}
	);
}
PHP

if ! wp core is-installed 2>/dev/null; then
  wp core install --url="$URL" --title="RAQ test" --admin_user=admin \
    --admin_password="$(openssl rand -hex 12)" --admin_email=admin@example.test --skip-email --quiet
  wp rewrite structure '/%postname%/' --quiet
fi

if ! wp plugin is-installed woocommerce; then
  wp plugin install woocommerce --quiet
fi
wp plugin activate woocommerce --quiet

ln -sfn "$PLUGIN_SRC" "wp-content/plugins/$SLUG"
wp plugin activate "$SLUG" --quiet

wp option update woocommerce_coming_soon no --quiet
wp option update raq_settings '{"master_switch":true,"submit_mode":"drawer","after_submit":"countdown","redirect_delay":0}' --format=json --quiet

# One simple product + a customer account for the logged-in checks.
if [ -z "$(wp post list --post_type=product --name=raq-test-product --field=ID --format=ids)" ]; then
  wp eval '$p = new WC_Product_Simple(); $p->set_name("RAQ Test Product"); $p->set_slug("raq-test-product"); $p->set_regular_price("10"); $p->set_status("publish"); echo $p->save();' >/dev/null
fi
if [ -z "$(wp post list --post_type=page --name=request-a-quote --field=ID --format=ids)" ]; then
  wp post create --post_type=page --post_status=publish --post_title="Request a Quote" --post_name=request-a-quote \
    --post_content='[raq_quote_form]' --quiet
fi
if ! wp user get raqcustomer >/dev/null 2>&1; then
  wp user create raqcustomer raqcustomer@example.test --role=customer --user_pass=raq-local-test-only --quiet
fi
wp rewrite flush --quiet

echo "ready: $DIR"
echo "serve: PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:$PORT -t $DIR $DIR/router.php"
echo "url:   $URL"
echo "test:  tests/cache-nonce-test.sh $DIR $URL && node tests/cache-nonce-browser.mjs $DIR $URL"
# Negative control (the tests must FAIL on 1.3.1): extract `git archive <old-tag>` somewhere, point
# wp-content/plugins/$SLUG at it, then RESTART php -S - its workers cache the symlink's realpath
# (realpath_cache_ttl, 120 s), so without a restart they keep serving the old target.
# Restart = stop the parent AND its PHP_CLI_SERVER_WORKERS children (killing only the parent can
# leave workers serving the old target), check the port is free, then start it again:
#   pkill -f "php.*-S 127.0.0.1:$PORT"; sleep 1; lsof -nP -iTCP:$PORT -sTCP:LISTEN   # must print nothing
