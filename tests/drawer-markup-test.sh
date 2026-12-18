#!/usr/bin/env bash
# RAQ 1.3.3 regression test, markup level: the drawer lines and Quote Page rows carry their
# layout-critical declarations INLINE (a "remove unused CSS" optimizer strips stylesheet rules for
# markup that only arrives by AJAX), get_display_items() still returns 'thumb', and the WP Rocket
# safelist filter merges correctly and is hooked only when WP Rocket is loaded.
#
#   tests/drawer-markup-test.sh <wp-dir>
#
# Needs a LOCAL site from tests/local-wp-setup.sh with the Master Switch on (no web server needed:
# it runs through wp-cli). It writes user 1's quote list and restores it. Never point it at a live site.
#
# What it does NOT prove: browser layout, or what WP Rocket's used-CSS service does with the patterns.
set -uo pipefail

WP_DIR=${1:?usage: tests/drawer-markup-test.sh <wp-dir>}
HERE=$(cd "$(dirname "$0")" && pwd)
export WP_CLI_PHP_ARGS="${WP_CLI_PHP_ARGS:--d memory_limit=1024M}"
T=$(mktemp -d)
trap 'rm -rf "$T"' EXIT
PASS=0
FAIL=0

OUT=$(wp --path="$WP_DIR" eval-file "$HERE/drawer-markup-test.php" 2>&1)
echo "$OUT" | grep -v '^RESULT '
R=$(echo "$OUT" | sed -n 's/^RESULT \([0-9]*\) \([0-9]*\)$/\1 \2/p')
[ -n "$R" ] || { echo "  FAIL  markup test did not finish"; exit 1; }
PASS=${R% *}
FAIL=${R#* }

echo "== WP Rocket loaded (WP_ROCKET_VERSION defined before WordPress)"
printf '<?php define( "WP_ROCKET_VERSION", "3.24.3" );\n' > "$T/wpr.php"
GOT=$(wp --path="$WP_DIR" --require="$T/wpr.php" eval '
	$active = RAQ_Settings::is_active();
	$out    = apply_filters( "rocket_rucss_safelist", array( ".site-own" ) );
	echo ( $active ? "active" : "inactive" ), "|", ( has_filter( "rocket_rucss_safelist" ) ? "hooked" : "unhooked" ), "|", count( $out ), "|", $out[0];
' 2>/dev/null)
if [ "$GOT" = "active|hooked|7|.site-own" ]; then
  PASS=$((PASS + 1)); echo "  PASS  hooked, and the filter returns the site entry + six patterns ($GOT)"
else
  FAIL=$((FAIL + 1)); echo "  FAIL  expected 'active|hooked|7|.site-own', got '$GOT'"
fi

echo
echo "passed $PASS, failed $FAIL"
[ "$FAIL" -eq 0 ]
