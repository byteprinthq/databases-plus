#!/usr/bin/env bash
# run.sh <stand> "<name of the panel's database host>": every test, in the panel <stand>-panel-1. DBPLUS_POSTGRES, DBPLUS_MONGO and DBPLUS_REDIS name real hosts
# (see hosts.php), ZRZURBOT the folder of an installed Zrzur Bot in that panel. ONLY="copies walls" runs some of them. One line for each part.
cd "$(dirname "$0")"; export MSYS_NO_PATHCONV=1; P=$1-panel-1; H=$2; T=/tmp/wire-databases-plus; wrong=0
here() { command -v cygpath >/dev/null && cygpath -m "$1" || echo "$1"; }
in_panel() { docker exec -u "${AS:-nginx}" -e DBPLUS_POSTGRES -e DBPLUS_MONGO -e DBPLUS_REDIS -e DBPLUS_BAD -e DBPLUS_AWAY "$P" "$@"; }
docker exec "$P" rm -rf $T; docker exec "$P" mkdir -p $T; for f in extension.json plans.json zrzur.json php resources database routes tests; do docker cp "$(here "$PWD/..")/$f" "$P:$T/" >/dev/null 2>&1; done
docker exec "$P" chown -R nginx:nginx $T; docker exec "$P" sh -c 'touch storage/logs/laravel.log; wc -l < storage/logs/laravel.log' > .lines
part() { local n=$1; shift; [ -z "$ONLY" ] || [[ " $ONLY " == *" $n "* ]] || return 0; local o c; o=$("$@" 2>&1); c=$?
  if [ $c = 0 ] && ! grep -qE "WRONG|Fatal|Exception" <<< "$o"; then echo "$n: $(tail -1 <<< "$o" | cut -c1-120)"; else wrong=1; echo "$n: WRONG (code $c)"; grep -E "WRONG|Fatal|Exception|Name a" <<< "$o" | head -8 | cut -c1-300; tail -2 <<< "$o" | cut -c1-300; fi
  grep "LEFT OUT" <<< "$o" | sort -u; }
part units in_panel php $T/tests/units.php
part scan node --test scan.test.mjs
part plans in_panel php $T/tests/plans.php
part idle in_panel php $T/tests/idle.php
AS=root part place in_panel php $T/tests/place.php
for one in panel walls undo kinds postgres mongo redis copies shares fetch rights leftovers; do part $one in_panel php -d memory_limit=512M $T/tests/bench.php $one "$H"; done
new=$(docker exec "$P" sh -c "tail -n +$(($(cat .lines) + 1)) storage/logs/laravel.log" | grep -E "^\[.*(ERROR|CRITICAL)" | cut -c1-260); rm -f .lines
[ -z "$new" ] && echo "log: clean" || { echo "log: $(wc -l <<< "$new") entries"; sort <<< "$new" | cut -c23- | sort | uniq -c | sort -rn | head -6; }
exit $wrong
