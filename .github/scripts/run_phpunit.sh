#!/usr/bin/env bash
# Run the PHPUnit suite of the plugin and every suite of its subplugins, each on its own.
#
# Usage: run_phpunit.sh <component> [--coverage]
#
# moodle-plugin-ci writes one phpunit.xml per component and always passes the one of the main
# plugin to PHPUnit. Naming the subplugin suites in --testsuite therefore ran only the main suite.
# Here every suite runs with the configuration of its own directory; the JUnit report says which
# tests really ran.
#
# .github/ci-matrix.json lists the required suites ("suites": component -> directory). The run
# fails when a required suite is missing, empty or reports tests of another component, when a
# subplugin has tests that are not listed, and on failures, warnings, notices or deprecations.
# ci-logs/phpunit-suites.md holds suite, tests, assertions and exit code.
set -uo pipefail

component="$1"
coverage="${2:-}"
here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
repo=$(cd "$here/../.." && pwd)
logs="$PWD/ci-logs"
mkdir -p "$logs"
rm -f "$logs"/junit-*.xml "$logs"/phpunit-*.log "$logs"/phpunit-suites.*

mapfile -t suites < <(jq -r '(.suites // {}) | to_entries[] | [.key, .value] | @tsv' "$repo/.github/ci-matrix.json")
if [[ ${#suites[@]} -eq 0 || "${suites[0]%%$'\t'*}" != "$component" ]]; then
  echo "::error::.github/ci-matrix.json does not list $component as its first suite"
  exit 1
fi

# No pipe into "grep -q": with pipefail the closed pipe would now and then look like "no tests".
has_tests() { [[ -n "$(find "$1" -name '*_test.php' -print -quit 2>/dev/null)" ]]; }

rc=0
# A subplugin with tests must be listed; otherwise its tests would never run.
for path in "$repo"/mod/*/tests "$repo"/cal/*/tests; do
  if ! has_tests "$path"; then continue; fi
  dir=${path#"$repo/"}
  dir=${dir%/tests}
  listed=no
  for line in "${suites[@]}"; do
    if [[ "${line#*$'\t'}" == "$dir" ]]; then listed=yes; fi
  done
  if [[ "$listed" == no ]]; then
    echo "::error::$dir has tests but is not listed in .github/ci-matrix.json (suites)"
    rc=1
  fi
done

for line in "${suites[@]}"; do
  suite=${line%%$'\t'*}
  dir=${line#*$'\t'}
  log="$logs/phpunit-$suite.log"
  if ! has_tests "$repo/$dir/tests"; then
    echo "::error::required suite $suite has no tests in $dir/tests"
    python3 "$here/junit_counts.py" "$suite" missing none "$logs"
    rc=1
    continue
  fi
  config=phpunit.xml
  [[ "$dir" == "." ]] || config="$dir/phpunit.xml"
  args=(--fail-on-warning --log-junit --configuration "$config")
  if [[ "$coverage" == "--coverage" && "$suite" == "$component" ]]; then
    args+=(--coverage-pcov --coverage-clover)
  fi
  echo "== $suite ($config)"
  rm -f junit.xml
  moodle-plugin-ci phpunit "${args[@]}" 2>&1 | tee "$log"
  status=${PIPESTATUS[0]}
  if [[ -f junit.xml ]]; then mv junit.xml "$logs/junit-$suite.xml"; fi
  if [[ "$status" -ne 0 ]]; then
    echo "::error::$suite: PHPUnit exit $status"
    rc=1
  fi
  # Since PHPUnit 10 deprecated core functions show up as notices, which do not change the exit code.
  if grep -qE '^Tests:.*(Notices|Deprecations|Warnings): [1-9]' "$log"; then
    echo "::error::$suite: warnings, notices or deprecations in the test run"
    rc=1
  fi
  python3 "$here/junit_counts.py" "$suite" "$status" "$logs/junit-$suite.xml" "$logs" || rc=1
done
# Baseline and rest of the notices and deprecations of this Moodle version.
baseline=$(jq -r '.baseline // {} | select(.notices) | "\(.notices) before \(.since)"' "$repo/.github/ci-matrix.json")
rest=$(awk -F'\t' 'NR > 1 { sum += $9 } END { print sum + 0 }' "$logs/phpunit-suites.tsv")
printf '\nNotices and deprecations: %s now%s.\n' "$rest" "${baseline:+, $baseline (Moodle 5.x, PHPUnit 11)}" >> "$logs/phpunit-suites.md"
if [[ -n "${GITHUB_STEP_SUMMARY:-}" ]]; then cat "$logs/phpunit-suites.md" >> "$GITHUB_STEP_SUMMARY"; fi
exit "$rc"
