#!/usr/bin/env bash
# RAQ 1.3.4 regression test: the delayed-JavaScript exclusions for WP Rocket ("Delay JavaScript
# execution") and LiteSpeed Cache ("Load JS Deferred: Delayed"). Runs tests/delay-js-test.php three
# times: with no optimizer, with WP_ROCKET_VERSION defined, and with LSCWP_V defined (each defined
# before WordPress loads, as the real plugins do).
#
#   tests/delay-js-test.sh <wp-dir>
#
# Needs a LOCAL site from tests/local-wp-setup.sh with the Master Switch on (no web server needed:
# it runs through wp-cli). Never point it at a live site.
#
# What it does NOT prove: what a real WP Rocket / LiteSpeed install does with the page. The WP Rocket
# patterns are checked through a copy of WP Rocket's own escape + match; LiteSpeed's through strpos,
# which is what its str_hit_array() does for these entries.
set -uo pipefail

WP_DIR=${1:?usage: tests/delay-js-test.sh <wp-dir>}
HERE=$(cd "$(dirname "$0")" && pwd)
export WP_CLI_PHP_ARGS="${WP_CLI_PHP_ARGS:--d memory_limit=1024M}"
T=$(mktemp -d)
trap 'rm -rf "$T"' EXIT
PASS=0
FAIL=0

printf '<?php define( "WP_ROCKET_VERSION", "3.24.3" );\n' > "$T/wpr.php"
printf '<?php define( "LSCWP_V", "7.6" );\n' > "$T/ls.php"

for MODE in none wpr ls; do
  if [ "$MODE" = none ]; then
    OUT=$(wp --path="$WP_DIR" eval-file "$HERE/delay-js-test.php" 2>&1)
  else
    OUT=$(wp --path="$WP_DIR" --require="$T/$MODE.php" eval-file "$HERE/delay-js-test.php" 2>&1)
  fi
  echo "$OUT" | grep -v '^RESULT '
  R=$(echo "$OUT" | sed -n 's/^RESULT \([0-9]*\) \([0-9]*\)$/\1 \2/p')
  if [ -z "$R" ]; then
    FAIL=$((FAIL + 1)); echo "  FAIL  $MODE run did not finish"; continue
  fi
  PASS=$((PASS + ${R% *}))
  FAIL=$((FAIL + ${R#* }))
done

echo
echo "passed $PASS, failed $FAIL"
[ "$FAIL" -eq 0 ]
