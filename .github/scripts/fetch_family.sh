#!/usr/bin/env bash
# Fetch the pinned sibling plugins and third-party modules for one Moodle branch.
#
# Usage: fetch_family.sh <repo-dir> <moodle-branch> <target-dir> [--thirdparty-only|--siblings-only]
#
# Each plugin lands in <target-dir>/<name> at the exact commit pinned in .github/
# (coursectrl-family.json for siblings, ci-matrix.json for third-party modules), without .git.
# moodle-plugin-ci install must then get "--extra-plugins <target-dir>"; a plain clone into a
# directory is not installed by itself. The resolved commits are appended to
# ci-logs/family.txt. A pin that cannot be fetched is an error, never a silent skip.
set -euo pipefail

repo="$1"
branch="$2"
target="$3"
mode="${4:-all}"
mkdir -p "$target" ci-logs

fetch() {
  local url="$1" sha="$2" dest="$3"
  rm -rf "${dest:?}"
  git init --quiet "$dest"
  git -C "$dest" fetch --quiet --depth 1 "$url" "$sha"
  git -C "$dest" checkout --quiet FETCH_HEAD
  local got
  got=$(git -C "$dest" rev-parse HEAD)
  if [[ "$got" != "$sha" ]]; then
    echo "::error::$url resolved to $got instead of $sha"
    exit 1
  fi
  rm -rf "${dest:?}/.git"
}

if [[ "$mode" != "--thirdparty-only" ]]; then
  while IFS=$'\t' read -r name sha url; do
    fetch "$url" "$sha" "$target/$name"
    echo "sibling $name $sha" | tee -a ci-logs/family.txt
  done < <(jq -r '.siblings | to_entries[] | [.key, .value.sha, .value.repository] | @tsv' \
    "$repo/.github/coursectrl-family.json")
fi

if [[ "$mode" != "--siblings-only" ]]; then
  while IFS=$'\t' read -r name sha url; do
    if [[ "$sha" == "-" ]]; then
      echo "thirdparty $name not used on $branch" | tee -a ci-logs/family.txt
      continue
    fi
    fetch "$url" "$sha" "$target/$name"
    echo "thirdparty $name $sha ($branch)" | tee -a ci-logs/family.txt
  done < <(jq -r --arg b "$branch" '(.thirdparty // {}) | to_entries[] | [.key, (.value.sha[$b] // "-"), .value.repository] | @tsv' \
    "$repo/.github/ci-matrix.json")
fi
