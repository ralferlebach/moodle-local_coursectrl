#!/usr/bin/env bash
# Aggregate check of one CI run.
#
# Usage: ci_complete.sh <profile> <expected-jobs-json> <job=result>...
#
# Every job of the profile must have the result "success"; a skipped, cancelled, failed or unknown
# job of the profile fails the check, and so does a profile job nobody reported. A job outside the
# profile may be skipped, but not fail.
set -euo pipefail

profile="$1"
expected="$2"
shift 2
rc=0
echo "profile: $profile; expected: $expected"
if ! jq -e 'type == "array" and length > 0' >/dev/null 2>&1 <<< "$expected"; then
  echo "::error::the plan named no jobs"
  exit 1
fi
declare -A seen=()
for entry in "$@"; do
  name="${entry%%=*}"
  result="${entry#*=}"
  seen[$name]=1
  if [[ "$name" == "plan" ]] || jq -e --arg n "$name" 'index($n) != null' >/dev/null <<< "$expected"; then
    if [[ "$result" == "success" ]]; then echo "$name: success"; else echo "::error::$name: ${result:-no result}"; rc=1; fi
  elif [[ "$result" == "failure" || "$result" == "cancelled" ]]; then
    echo "::error::$name: $result"
    rc=1
  else
    echo "$name: $result (not in profile)"
  fi
done
while IFS= read -r name; do
  if [[ -z "${seen[$name]:-}" ]]; then echo "::error::$name belongs to the profile but was not reported"; rc=1; fi
done < <(jq -r '.[]' <<< "$expected")
exit "$rc"
