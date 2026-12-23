#!/usr/bin/env bash
# Run the PHPUnit suites of the plugin under test, including every subplugin suite.
#
# Usage: run_phpunit.sh <component> [--coverage]
#
# moodle-plugin-ci runs only the main suite by default; coursectrlmod_* and coursectrlcal_*
# subplugins register their own suites. Every suite found below plugin/ must run and report
# at least one test; "No tests executed" or a missing suite is a failure, not a pass.
set -euo pipefail

component="$1"
coverage="${2:-}"
suites="${component}_testsuite"
for dir in plugin/mod/*/tests plugin/cal/*/tests; do
  [[ -d "$dir" ]] || continue
  sub=$(basename "$(dirname "$dir")")
  type=$(basename "$(dirname "$(dirname "$dir")")")
  suites="$suites,coursectrl${type}_${sub}_testsuite"
done
echo "Testsuites: $suites"
args=(--fail-on-warning --testsuite "$suites")
if [[ "$coverage" == "--coverage" ]]; then
  args+=(--coverage-pcov --coverage-clover)
fi
set +e
moodle-plugin-ci phpunit "${args[@]}" 2>&1 | tee ci-logs/phpunit.log
rc=${PIPESTATUS[0]}
set -e
if grep -q "No tests executed" ci-logs/phpunit.log; then
  echo "::error::No tests executed - a suite is missing or empty."
  exit 1
fi
# Moodle 5.2 and later report deprecated core functions as notices, which do not change the exit code.
if grep -qE '^Tests:.*(Notices|Deprecations): [1-9]' ci-logs/phpunit.log; then
  echo "::error::Notices or deprecations in the test run."
  exit 1
fi
exit "$rc"
