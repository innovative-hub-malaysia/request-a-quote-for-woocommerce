#!/usr/bin/env bash
# RAQ 1.3.2 regression test, HTTP level: a nonce frozen into a full-page-cached page must not stop a
# visitor from refreshing the drawer, adding to the list or submitting a quote, and the writes must
# still refuse a bad nonce.
#
#   tests/cache-nonce-test.sh <wp-dir> <base-url>
#
# Needs a LOCAL site from tests/local-wp-setup.sh, served by `php -S` (see that script's last lines).
# It adds to the list, logs in a local test user and SUBMITS quotes, so it refuses any URL that is
# not 127.0.0.1 / localhost. Never run it against a live site.
#
# Real WordPress, real WooCommerce session, real admin-ajax.php: no stubs. How "stale" is made: the
# test fetches the page, computes the nonce wp_create_nonce() printed 36 hours ago (same formula,
# tick - 3), and stores the page with that nonce in the test cache, which serves it before WordPress
# loads - what a WP Rocket / LiteSpeed copy cached a day and a half ago looks like.
#
# What it does NOT prove:
# - real WP Rocket / LiteSpeed behaviour: the cache is a 20-line advanced-cache.php stand-in;
# - the 7-day window in real time;
# - mail delivery (mail is short-circuited by the harness mu-plugin);
# - the browser side: tests/cache-nonce-browser.mjs drives the JS in headless Brave.
set -uo pipefail

WP_DIR=${1:?usage: tests/cache-nonce-test.sh <wp-dir> <base-url>}
BASE=${2:?usage: tests/cache-nonce-test.sh <wp-dir> <base-url>}
BASE=${BASE%/}
case "$BASE" in
  http://127.0.0.1:*|http://localhost:*) ;;
  *) echo "refusing: $BASE is not a local URL - this test submits quotes" >&2; exit 2 ;;
esac

export WP_CLI_PHP_ARGS="${WP_CLI_PHP_ARGS:--d memory_limit=1024M}"
AJAX="$BASE/wp-admin/admin-ajax.php"
PAGE_PATH=/product/raq-test-product/
T=$(mktemp -d)
trap 'rm -rf "$T"' EXIT
PASS=0
FAIL=0

wpe() { wp --path="$WP_DIR" eval "$1" 2>/dev/null; }
ok() { PASS=$((PASS + 1)); echo "  PASS  $1"; }
no() { FAIL=$((FAIL + 1)); echo "  FAIL  $1"; }
check() { if [ "$2" = "$3" ]; then ok "$1 ($2)"; else no "$1: expected '$3', got '$2'"; fi; }
json() { php -r '$d = json_decode(file_get_contents($argv[1]), true); $v = $d; foreach (explode(".", $argv[2]) as $k) { $v = is_array($v) && array_key_exists($k, $v) ? $v[$k] : null; } echo is_bool($v) ? ($v ? "true" : "false") : (is_scalar($v) ? $v : ""), "";' "$1" "$2"; }
quotes() { wp --path="$WP_DIR" post list --post_type=raq_quote --post_status=any --format=count 2>/dev/null; }

# ajax <jar> <action> <nonce|-> [extra curl args...]  -> prints the HTTP status; body in $T/body, headers in $T/hdr
ajax() {
  local jar=$1 action=$2 nonce=$3
  shift 3
  local args=(--data-urlencode "action=raq_$action")
  [ "$nonce" != "-" ] && args+=(--data-urlencode "nonce=$nonce")
  rm -f "$T/body" "$T/hdr"
  curl -s -b "$jar" -c "$jar" -D "$T/hdr" -o "$T/body" -w '%{http_code}' "${args[@]}" "$@" "$AJAX"
}

# submit_fields <email>  -> fills the SF array with the form fields
submit_fields() {
  SF=(--data-urlencode "name=RAQ Test" --data-urlencode "company=Local Test"
    --data-urlencode "email=$1" --data-urlencode "phone_cc=+60" --data-urlencode "phone=123456789"
    --data-urlencode "message=automated local test")
}

RUN=$(date +%s)
PID=$(wp --path="$WP_DIR" post list --post_type=product --name=raq-test-product --field=ID --format=ids 2>/dev/null)
case "$PID" in ''|*[!0-9]*) echo "no raq-test-product on $WP_DIR - run tests/local-wp-setup.sh first" >&2; exit 2 ;; esac
IP_KEY="raq_rate_$(php -r 'echo md5("127.0.0.1");')"
# Re-runnable: the IP rate limit (5 per 10 min) would block a second run.
wpe "delete_transient('$IP_KEY');" >/dev/null

echo "== 1. Build the stale cached copy"
rm -f "$WP_DIR"/wp-content/raq-test-cache/*.html
curl -s -o "$T/fresh.html" "$BASE$PAGE_PATH"
PRINTED=$(grep -o '"nonce":"[a-f0-9]*"' "$T/fresh.html" | head -1 | sed 's/.*:"\(.*\)"/\1/')
FORMULA_NOW=$(wpe 'wp_set_current_user(0); echo substr( wp_hash( wp_nonce_tick("raq_nonce") . "|raq_nonce|0|", "nonce" ), -12, 10 );')
STALE=$(wpe 'wp_set_current_user(0); echo substr( wp_hash( ( wp_nonce_tick("raq_nonce") - 3 ) . "|raq_nonce|0|", "nonce" ), -12, 10 );')
check "formula reproduces the nonce WordPress printed (positive control)" "$FORMULA_NOW" "$PRINTED"
check "stale nonce is rejected by wp_verify_nonce" "$(wpe "wp_set_current_user(0); var_export( wp_verify_nonce( '$STALE', 'raq_nonce' ) );")" "false"
check "printed nonce is accepted by wp_verify_nonce (positive control)" "$(wpe "wp_set_current_user(0); echo wp_verify_nonce( '$PRINTED', 'raq_nonce' ) ? 'valid' : 'invalid';")" "valid"
sed "s/\"nonce\":\"$PRINTED\"/\"nonce\":\"$STALE\"/" "$T/fresh.html" > "$WP_DIR/wp-content/raq-test-cache/$(php -r 'echo md5($argv[1]);' "$PAGE_PATH").html"
rm -f "$T/cached.html" "$T/chdr"
curl -s -D "$T/chdr" -o "$T/cached.html" "$BASE$PAGE_PATH"
check "page is now served from the cache" "$(grep -ci '^x-raq-test-cache: hit' "$T/chdr")" "1"
check "cached page carries the stale nonce" "$(grep -c "\"nonce\":\"$STALE\"" "$T/cached.html")" "1"

echo "== 2. Guest on the cached page"
J="$T/guest.jar"
check "raq_refresh with the stale nonce -> 200 (1.3.1: 403)" "$(ajax "$J" refresh "$STALE")" "200"
check "  success" "$(json "$T/body" success)" "true"
F1=$(json "$T/body" data.nonce)
check "  returns a fresh nonce that verifies" "$(wpe "wp_set_current_user(0); echo wp_verify_nonce( '$F1', 'raq_nonce' ) ? 'valid' : 'invalid';")" "valid"
check "  response is no-store" "$(grep -ci '^cache-control:.*no-store' "$T/hdr")" "1"
check "raq_refresh with no nonce at all -> 200" "$(ajax "$J" refresh -)" "200"
check "raq_add with the stale nonce -> 403 (writes stay guarded)" "$(ajax "$J" add "$STALE" --data-urlencode product_id=$PID)" "403"
check "  tagged raq_bad_nonce (what the JS retries on)" "$(json "$T/body" data.code)" "raq_bad_nonce"
check "raq_add with no nonce -> 403" "$(ajax "$J" add - --data-urlencode product_id=$PID)" "403"
Q0=$(quotes)
check "raq_add with the fresh nonce -> 200" "$(ajax "$J" add "$F1" --data-urlencode product_id=$PID)" "200"
check "  count 1" "$(json "$T/body" data.count)" "1"
F2=$(json "$T/body" data.nonce)
check "  WooCommerce session cookie issued (fresh session)" "$(grep -c 'wp_woocommerce_session_' "$J")" "1"
check "raq_refresh on the new session -> count 1" "$(ajax "$J" refresh - >/dev/null; json "$T/body" data.count)" "1"
EMAIL="raq-test-$RUN@example.test"
RATE_BEFORE=$(wpe "var_export( get_transient( '$IP_KEY' ) );")
submit_fields "$EMAIL"
check "raq_submit with the stale nonce -> 403" "$(ajax "$J" submit "$STALE" "${SF[@]}")" "403"
check "  no quote written" "$(quotes)" "$Q0"
check "  rate limit not touched (nonce checked first)" "$(wpe "var_export( get_transient( '$IP_KEY' ) );")" "$RATE_BEFORE"
check "raq_submit with the nonce adopted from the add answer -> 200" "$(ajax "$J" submit "$F2" "${SF[@]}")" "200"
check "  success" "$(json "$T/body" success)" "true"
REF=$(json "$T/body" data.reference)
check "  one quote written" "$(quotes)" "$((Q0 + 1))"
check "  reference returned" "$(printf %s "$REF" | grep -c '^RAQ-')" "1"
check "  answer carries a fresh nonce" "$([ -n "$(json "$T/body" data.nonce)" ] && echo yes)" "yes"
check "list cleared after submit" "$(ajax "$J" refresh - >/dev/null; json "$T/body" data.count)" "0"

echo "== 3. Legacy WooCommerce: guest nonce changes when the session cookie is issued"
wpe "update_option( 'raq_test_legacy_wc_nonce', 1 );" >/dev/null
J2="$T/legacy.jar"
ajax "$J2" refresh "$STALE" >/dev/null
L1=$(json "$T/body" data.nonce)
check "raq_add with the pre-session nonce -> 200" "$(ajax "$J2" add "$L1" --data-urlencode product_id=$PID)" "200"
L2=$(json "$T/body" data.nonce)
check "  the add answer's nonce differs (minted for the new session)" "$([ "$L1" != "$L2" ] && echo differs)" "differs"
EMAIL2="raq-test-$RUN-b@example.test"
submit_fields "$EMAIL2"
check "raq_submit with the pre-session nonce -> 403 (the legacy trap is real here)" "$(ajax "$J2" submit "$L1" "${SF[@]}")" "403"
check "raq_submit with the adopted nonce -> 200" "$(ajax "$J2" submit "$L2" "${SF[@]}")" "200"
check "  one more quote" "$(quotes)" "$((Q0 + 2))"
wpe "delete_option( 'raq_test_legacy_wc_nonce' );" >/dev/null

echo "== 4. Logged-in customer: the nonce is still bound to the user"
J3="$T/user.jar"
curl -s -c "$J3" -o /dev/null "$BASE/wp-login.php"
curl -s -b "$J3" -c "$J3" -o /dev/null --data-urlencode log=raqcustomer --data-urlencode pwd=raq-local-test-only \
  --data-urlencode testcookie=1 --data-urlencode "redirect_to=$BASE/" "$BASE/wp-login.php"
check "logged in" "$(grep -c 'wordpress_logged_in_' "$J3")" "1"
check "raq_add with a guest nonce -> 403 (CSRF protection unchanged)" "$(ajax "$J3" add "$F1" --data-urlencode product_id=$PID)" "403"
check "raq_refresh -> 200" "$(ajax "$J3" refresh -)" "200"
U1=$(json "$T/body" data.nonce)
check "  user nonce differs from the guest nonce" "$([ "$U1" != "$F1" ] && echo differs)" "differs"
check "raq_add with the user's fresh nonce -> 200" "$(ajax "$J3" add "$U1" --data-urlencode product_id=$PID)" "200"
ajax "$J3" remove "$(json "$T/body" data.nonce)" --data-urlencode "key=$(wpe "echo RAQ_Quote_List::line_key( $PID, 0, array() );")" >/dev/null

echo "== 5. Cross-origin read of raq_refresh"
ajax "$J3" refresh - -H "Origin: https://evil.example" >/dev/null
check "foreign Origin gets no Access-Control-Allow-Origin" "$(grep -ci '^access-control-allow-origin' "$T/hdr")" "0"
# WordPress builds its allowed origins without a port (get_allowed_http_origins(), "@todo Preserve
# port?"), so the positive control sends the site's host without the php -S port.
OWN_ORIGIN=$(printf %s "$BASE" | sed -E 's#^(https?://[^:/]+).*#\1#')
ajax "$J3" refresh - -H "Origin: $OWN_ORIGIN" >/dev/null
check "own Origin is echoed (positive control)" "$(grep -ci "^access-control-allow-origin: $OWN_ORIGIN" "$T/hdr")" "1"

echo "== 6. Page-cache purge once per version change"
VER=$(sed -n "s/^define( 'RAQ_VERSION', '\([^']*\)' );/\1/p" "$WP_DIR/wp-content/plugins/request-a-quote-for-woocommerce/request-a-quote-for-woocommerce.php")
PJ="$T/purge.jar"
db_ver() { wpe 'global $wpdb; echo $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = '"'"'raq_version'"'"'" );'; }
purges() { wpe "echo (int) get_option( 'raq_test_purge_litespeed' ) . ',' . (int) get_option( 'raq_test_purge_rocket' );"; }
# reset_state <stored-version|-> <log-to|-> <log-age-seconds>: "-" deletes the option.
reset_state() {
  wpe "update_option( 'raq_test_purge_stubs', 1 ); update_option( 'raq_test_purge_litespeed', 0 ); update_option( 'raq_test_purge_rocket', 0 );
    if ( '-' === '$1' ) { delete_option( 'raq_version' ); } else { update_option( 'raq_version', '$1' ); }
    if ( '-' === '$2' ) { delete_option( 'raq_last_cache_purge' ); } else { update_option( 'raq_last_cache_purge', array( 'from' => '', 'to' => '$2', 'time' => time() - $3, 'purged' => array() ), false ); }" >/dev/null
}
web() { ajax "$PJ" refresh - >/dev/null; }   # one uncached web request

echo "  -- 6a. upgrade 1.3.1 -> $VER"
reset_state 1.3.1 - 0
wp --path="$WP_DIR" option get blogname >/dev/null 2>&1   # a full WP-CLI boot: must NOT purge or record
check "WP-CLI run leaves the stored version alone" "$(db_ver)" "1.3.1"
check "  and purges nothing" "$(purges)" "0,0"
web
check "first web request records the new version" "$(db_ver)" "$VER"
check "  LiteSpeed + WP Rocket purge fired once each" "$(purges)" "1,1"
check "  logged" "$(wpe "\$l = get_option( 'raq_last_cache_purge' ); echo \$l['from'] . '>' . \$l['to'] . ' ' . implode( ',', \$l['purged'] );")" "1.3.1>$VER litespeed,wp-rocket"
web
curl -s -o /dev/null "$BASE/?raq_purge_check=$RUN"
check "later requests purge nothing more" "$(purges)" "1,1"

echo "  -- 6b. mixed versions: a HIGHER version is stored (newer code on another node)"
reset_state 9.9.9 - 0
web
web
check "no purge" "$(purges)" "0,0"
check "  the higher version is not overwritten" "$(db_ver)" "9.9.9"

echo "  -- 6c. throttle: a purge 60 s ago blocks the next one, 700 s ago does not"
reset_state 1.3.1 1.3.0 60
web
check "within 10 min of the last purge: no purge" "$(purges)" "0,0"
check "  version not recorded yet (retried later)" "$(db_ver)" "1.3.1"
reset_state 1.3.1 1.3.0 700
web
check "after the window: purges once" "$(purges)" "1,1"
check "  version recorded" "$(db_ver)" "$VER"

echo "  -- 6d. stale object cache: get_option keeps returning 1.3.1 after the upgrade"
reset_state 1.3.1 1.3.0 3600
wpe "update_option( 'raq_test_stale_version', '1.3.1' );" >/dev/null
web
check "first request purges once" "$(purges)" "1,1"
check "  the DB holds the new version" "$(db_ver)" "$VER"
check "  but reads still see the stale one (the trap is set)" "$(wpe "echo get_option( 'raq_version' );")" "1.3.1"
wpe "\$l = get_option( 'raq_last_cache_purge' ); \$l['time'] = time() - 3600; update_option( 'raq_last_cache_purge', \$l, false );" >/dev/null   # take the throttle out of it
web
web
check "next requests purge nothing more (the log says done)" "$(purges)" "1,1"
wpe "delete_option( 'raq_test_stale_version' );" >/dev/null

echo "  -- 6e. deactivate, new version, activate"
reset_state 1.3.1 1.3.0 3600
wp --path="$WP_DIR" plugin deactivate request-a-quote-for-woocommerce --quiet 2>/dev/null
wp --path="$WP_DIR" plugin activate request-a-quote-for-woocommerce --quiet 2>/dev/null
check "activation keeps the older stored version" "$(db_ver)" "1.3.1"
web
check "next web request purges once" "$(purges)" "1,1"
check "  version recorded" "$(db_ver)" "$VER"

echo "  -- 6f. fresh install: the activator records the version, no purge"
reset_state - - 0
wp --path="$WP_DIR" plugin deactivate request-a-quote-for-woocommerce --quiet 2>/dev/null
wp --path="$WP_DIR" plugin activate request-a-quote-for-woocommerce --quiet 2>/dev/null
check "activator wrote the version" "$(db_ver)" "$VER"
web
check "  no purge" "$(purges)" "0,0"

wpe "delete_option( 'raq_test_purge_stubs' ); delete_option( 'raq_test_purge_litespeed' ); delete_option( 'raq_test_purge_rocket' ); delete_option( 'raq_test_stale_version' ); update_option( 'raq_version', '$VER' );" >/dev/null

echo
echo "passed $PASS, failed $FAIL"
[ "$FAIL" -eq 0 ]
