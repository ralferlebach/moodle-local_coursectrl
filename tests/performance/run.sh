#!/bin/bash
# k6 baseline of Local #52 against a disposable Moodle site (run as: bash tests/performance/run.sh).
#   MOODLE_ROOT   Moodle public directory (with local/coursectrl installed)
#   K6            k6 binary (default: k6 on PATH)
#   OUT           result directory (default: tests/performance/results/<UTC timestamp>)
# Cold and warm cache: the caches are purged before the first read run; the second run is warm.
# The site gets $CFG->perfdebug = 15 for the run (performance footer) and the old value back after.
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
: "${MOODLE_ROOT:?set MOODLE_ROOT}"
K6=${K6:-k6}
OUT=${OUT:-$here/results/$(date -u +%Y%m%dT%H%M%SZ)}
mkdir -p "$OUT"
# Moodle 5.1+ keeps admin/cli next to public/.
cli=$MOODLE_ROOT/admin/cli
[ -d "$cli" ] || cli=$(dirname "$MOODLE_ROOT")/admin/cli
php "$MOODLE_ROOT/local/coursectrl/tests/performance/seed.php" > "$OUT/seed.env"
# shellcheck disable=SC1091
source "$OUT/seed.env"
old=$(php "$cli/cfg.php" --name=perfdebug)
old=${old:-0}
php "$cli/cfg.php" --name=perfdebug --set=15
trap 'php "$cli/cfg.php" --name=perfdebug --set="$old"' EXIT
{ php --version | head -1; "$K6" version; php "$cli/cfg.php" --name=release 2>/dev/null || true; nproc; } > "$OUT/environment.txt"
php "$cli/purge_caches.php"
for phase in reads:cold reads:warm writes:- contention:-; do
  name=${phase%%:*}; cache=${phase##*:}
  COURSECTRL_PERF_PHASE=$name "$K6" run --quiet --summary-export "$OUT/$name-$cache.json" "$here/coursectrl.k6.js" \
    > "$OUT/$name-$cache.log" 2>&1
done
# DB and RAM numbers of the web services (they have no performance footer).
php "$MOODLE_ROOT/local/coursectrl/tests/performance/probe.php" --courses="$COURSECTRL_PERF_COURSES" \
  --teacher="$COURSECTRL_PERF_TEACHER" --student="$COURSECTRL_PERF_STUDENT" | tee "$OUT/probe.csv"
php "$MOODLE_ROOT/local/coursectrl/tests/performance/reset.php" --course="$COURSECTRL_PERF_WRITECOURSE" | tee "$OUT/reset.txt"
echo "results: $OUT"
