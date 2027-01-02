#!/usr/bin/env bash
# Tests of the CI scripts themselves: every way to miss a test or a job must end red.
#
# Usage: selftest.sh <repo-dir> [<log-directory>]
#
# Works in temporary copies with a stand-in for moodle-plugin-ci; needs no Moodle, no database and
# no network. Takes a few seconds. Result: <log-directory>/selftest.md.
# shellcheck disable=SC2317 # the functions are called through check()
set -uo pipefail

repo=$(cd "$1" && pwd)
logs="${2:-$PWD/ci-logs}"
mkdir -p "$logs"
logs=$(cd "$logs" && pwd)
report="$logs/selftest.md"
printf '| case | expected | exit | result |\n|---|---|---|---|\n' > "$report"
work=$(mktemp -d) || exit 1
bad=0
count=0
component=$(jq -r '.component' "$repo/.github/coursectrl-family.json")
unset GITHUB_OUTPUT GITHUB_STEP_SUMMARY GITHUB_ACTIONS

# check <green|red> <case> <command>...
check() {
  local want="$1" name="$2" status=0 result=ok
  shift 2
  "$@" > "$work/out.log" 2>&1 || status=$?
  if [[ ("$want" == green && "$status" -ne 0) || ("$want" == red && "$status" -eq 0) ]]; then
    result=WRONG
    bad=1
    tail -15 "$work/out.log"
  fi
  echo "| $name | $want | $status | $result |" | tee -a "$report"
}

# A stand-in that answers like moodle-plugin-ci phpunit; $FAKE picks the behaviour.
mkdir -p "$work/bin"
cat > "$work/bin/moodle-plugin-ci" <<'FAKE'
#!/usr/bin/env bash
config=""
while [[ $# -gt 0 ]]; do
  if [[ "$1" == --configuration ]]; then config="$2"; shift; fi
  shift
done
suite="$COMPONENT_MAIN"
case "$config" in
  mod/*) suite="coursectrlmod_$(cut -d/ -f2 <<< "$config")" ;;
  cal/*) suite="coursectrlcal_$(cut -d/ -f2 <<< "$config")" ;;
esac
if [[ "$FAKE" == main-suite-instead ]]; then suite="$COMPONENT_MAIN"; fi
fault=""
if [[ "$FAKE" == failure ]]; then fault='<failure>x</failure>'; fi
case="<testcase name=\"test_x\" class=\"$suite\\x_test\" assertions=\"2\">$fault</testcase>"
if [[ "$FAKE" == empty ]]; then case=""; fi
if [[ "$FAKE" != no-report ]]; then
  echo "<testsuites><testsuite name=\"s\">$case</testsuite></testsuites>" > junit.xml
fi
if [[ "$FAKE" == notice ]]; then echo "Tests: 1, Assertions: 2, Notices: 1."; else echo "OK (1 test, 2 assertions)"; fi
if [[ "$FAKE" == failure ]]; then exit 1; fi
exit 0
FAKE
chmod +x "$work/bin/moodle-plugin-ci"
export PATH="$work/bin:$PATH" COMPONENT_MAIN="$component"

# Every case that changes files gets its own copy of the repository.
fresh() {
  count=$((count + 1))
  run="$work/run$count"
  mkdir -p "$run/plugin"
  (cd "$repo" && tar --exclude=node_modules --exclude=.git -cf - .) | tar -xf - -C "$run/plugin"
}
suites() { (cd "$run" && FAKE="$1" bash plugin/.github/scripts/run_phpunit.sh "$component"); }

fresh
check green 'suites: all suites run' suites good
check red 'suites: a test fails' suites failure
check red 'suites: PHPUnit reports success, but no test ran' suites empty
check red 'suites: PHPUnit writes no report' suites no-report
check red 'suites: notice or deprecation' suites notice
if [[ $(jq '.suites | length' "$repo/.github/ci-matrix.json") -gt 1 ]]; then
  check red 'suites: the main suite runs in place of a subplugin suite' suites main-suite-instead
  sub=$(jq -r '.suites | to_entries[1].value' "$repo/.github/ci-matrix.json")
  mv "$run/plugin/$sub/tests" "$run/removed"
  check red "suites: required suite $sub has no tests" suites good
  fresh
  mkdir -p "$run/plugin/mod/newmodule/tests"
  echo '<?php' > "$run/plugin/mod/newmodule/tests/adapter_test.php"
  check red 'suites: a new subplugin has tests nobody listed' suites good
  fresh
fi
mv "$run/plugin/tests" "$run/removed"
check red 'suites: the main suite is missing' suites good

done_with() { bash "$repo/.github/scripts/ci_complete.sh" dev '["phpunit", "static"]' "$@"; }
check green 'aggregate: every job succeeded' done_with plan=success phpunit=success static=success release=skipped
check red 'aggregate: a job failed' done_with plan=success phpunit=failure static=success
check red 'aggregate: a job of the profile was skipped' done_with plan=success phpunit=skipped static=success
check red 'aggregate: a job was cancelled' done_with plan=success phpunit=cancelled static=success
check red 'aggregate: a job has no result' done_with plan=success phpunit= static=success
check red 'aggregate: a job was not reported' done_with plan=success phpunit=success
check red 'aggregate: the plan failed' done_with plan=failure phpunit=skipped static=skipped
check red 'aggregate: the plan named no jobs' bash "$repo/.github/scripts/ci_complete.sh" '' '' plan=failure

# The names the rule for main asks for: exact, reported by one job, never skipped.
required() { python3 "$run/plugin/.github/scripts/required_checks.py" "$run/plugin"; }
fresh
check green 'rule for main: every required check exists' required
sed -i 's/^    name: npm audit$/    name: npm audit (tooling)/' "$run/plugin/.github/workflows/ci.yml"
check red 'rule for main: a required name is reported by no job' required
fresh
sed -i 's/^    name: Workflow lint$/&\n    needs: plan/' "$run/plugin/.github/workflows/ci.yml"
check red 'rule for main: a required job could be skipped' required
fresh
sed -i "s/'CI complete' || 'CI complete (dev)'/'CI complete (full)' || 'CI complete (dev)'/" "$run/plugin/.github/workflows/ci.yml"
check red 'rule for main: the full run has another name' required

# Sibling repositories on the local disk: development and main, main only, neither, unreachable.
# sibling <name> <branch>...
sibling() {
  local dir="$work/git/$1" branch
  shift
  git init --quiet --initial-branch="$1" "$dir"
  # shellcheck disable=SC2016 # PHP code, not a shell expansion
  echo '<?php $plugin->version = 2026010100;' > "$dir/version.php"
  git -C "$dir" add version.php
  git -C "$dir" -c user.name=t -c user.email=t@example.invalid commit --quiet -m version
  shift
  for branch in "$@"; do git -C "$dir" branch "$branch"; done
}
sibling both development main
sibling onlymain main
sibling neither other
# siblings_from <url> <text the log must hold>
siblings_from() {
  jq --arg u "$1" '.siblings = {"local_x": {"repository": $u, "branches": ["development", "main"]}}' \
    "$repo/.github/coursectrl-family.json" > "$run/plugin/.github/coursectrl-family.json"
  (cd "$run" && bash plugin/.github/scripts/fetch_family.sh plugin MOODLE_503_STABLE extra --siblings-only \
    && grep -q "$2" ci-logs/family.txt)
}
fresh
check green 'siblings: development is used' siblings_from "file://$work/git/both" ' development '
check green 'siblings: main only without development' siblings_from "file://$work/git/onlymain" ' main '
check red 'siblings: neither branch exists' siblings_from "file://$work/git/neither" .
check red 'siblings: repository unreachable' siblings_from "file://$work/git/missing" .
# The plan resolved a commit; a newer one pushed during the run must not reach the later jobs.
fresh
siblings_from "file://$work/git/both" ' development ' > /dev/null
first=$(git -C "$work/git/both" rev-parse development)
SIBLING_REFS=$(cd "$run" && bash plugin/.github/scripts/fetch_family.sh plugin --resolve)
git -C "$work/git/both" config uploadpack.allowAnySHA1InWant true
git -C "$work/git/both" -c user.name=t -c user.email=t@example.invalid commit --quiet --allow-empty -m newer
export SIBLING_REFS
check green 'siblings: one commit for the whole run' siblings_from "file://$work/git/both" " $first "
unset SIBLING_REFS

# plan <jq filter on the matrix>
plan() {
  jq "$1" "$repo/.github/ci-matrix.json" > "$run/plugin/.github/ci-matrix.json"
  python3 "$repo/.github/scripts/ci_plan.py" "$run/plugin" push refs/heads/development ''
}
fresh
check green 'plan: development' plan .
check red 'plan: PHP 8.1 in a cell' plan '.profiles.dev.phpunit[0].php = "8.1"'
check red 'plan: unknown Moodle version' plan '.profiles.dev.phpunit[0].moodle = "MOODLE_401_STABLE"'
check red 'plan: two cells collect coverage' plan '.profiles.dev.phpunit[].coverage = true'
check red 'plan: a test kind is left out' plan '.profiles.dev.phpunit = []'

# Coveralls needs the paths of the repository; a report without this plugin must not pass.
# coverage <file in the report> <expected path>
coverage() {
  printf '<?xml version="1.0"?>\n<coverage generated="1"><project><file name="%s">%s</file></project></coverage>\n' \
    "/ci/moodle/public$1" '<line num="1" type="stmt" count="1"/><metrics statements="1" coveredstatements="1"/>' > "$work/clover.xml"
  php "$repo/tools/coverage_gate.php" "$work/clover.xml" 50 "$work/own.xml" && grep -q "<file name=\"$2\">" "$work/own.xml"
}
case "$component" in local_*) place="/local/${component#*_}" ;; *) place="/blocks/${component#*_}" ;; esac
check green 'coverage: paths as in the repository' coverage "$place/classes/a.php" classes/a.php
check red 'coverage: only files of other plugins' coverage /mod/quiz/lib.php lib.php
check red 'coverage: only test files' coverage "$place/tests/a_test.php" tests/a_test.php

# A defect in the JavaScript must turn its unit tests red.
if [[ -d "$repo/tests/js" ]]; then
  fresh
  javascript() { (cd "$run/plugin" && node --test tests/js/*.test.js); }
  check green 'JavaScript: unit tests' javascript
  if python3 - "$run/plugin" "$repo/.github/ci-matrix.json" <<'PY'
import json
import sys
probe = json.load(open(sys.argv[2], encoding='utf-8'))['jsprobe']
path = sys.argv[1] + '/' + probe['file']
text = open(path, encoding='utf-8').read()
if text.count(probe['search']) != 1:
    sys.exit('probe text not found exactly once')
open(path, 'w', encoding='utf-8').write(text.replace(probe['search'], probe['replace']))
PY
  then
    check red 'JavaScript: a deliberate defect' javascript
  else
    echo '| JavaScript: a deliberate defect | red | - | NOT RUN |' | tee -a "$report"
    bad=1
  fi
fi
exit "$bad"
