#!/usr/bin/env bash
# Fetch the sibling plugins and third-party modules for one Moodle branch.
#
# Usage: fetch_family.sh <repo-dir> <moodle-branch> <target-dir> [--thirdparty-only|--siblings-only]
#
# Nothing is pinned. A sibling (.github/coursectrl-family.json) comes from the newest commit of
# the first of its branches that exists (development, then main). A third-party module
# (.github/ci-matrix.json) comes from the branch named for the Moodle release; null means the
# module has no release for that Moodle version and is not installed. Whether the fetched
# sibling satisfies this plugin is checked by Moodle itself ($plugin->dependencies) when
# moodle-plugin-ci installs it with "--extra-plugins <target-dir>". The resolved commits are
# appended to ci-logs/family.txt. A fetch that fails is an error, never a silent skip.
set -euo pipefail

repo="$1"
branch="$2"
target="$3"
mode="${4:-all}"
mkdir -p "$target" ci-logs

# clone_branch <url> <dest> <branch>...: newest commit of the first branch that exists.
clone_branch() {
  local url="$1" dest="$2"
  shift 2
  local ref
  for ref in "$@"; do
    rm -rf "${dest:?}"
    if git clone --quiet --depth 1 --branch "$ref" "$url" "$dest" 2>/dev/null; then
      echo "$ref $(git -C "$dest" rev-parse HEAD)"
      rm -rf "${dest:?}/.git"
      return 0
    fi
  done
  return 1
}

if [[ "$mode" != "--thirdparty-only" ]]; then
  while IFS=$'\t' read -r name url refs; do
    # shellcheck disable=SC2086 # refs is a space-separated branch list
    if ! got=$(clone_branch "$url" "$target/$name" $refs); then
      echo "::error::$url has none of the branches: $refs"
      exit 1
    fi
    echo "sibling $name $got" | tee -a ci-logs/family.txt
  done < <(jq -r '.siblings | to_entries[] | [.key, .value.repository, (.value.branches | join(" "))] | @tsv' \
    "$repo/.github/coursectrl-family.json")
fi

if [[ "$mode" != "--siblings-only" ]]; then
  while IFS=$'\t' read -r name ref url; do
    if [[ "$ref" == "-" ]]; then
      echo "thirdparty $name not available for $branch" | tee -a ci-logs/family.txt
      continue
    fi
    if ! got=$(clone_branch "$url" "$target/$name" "$ref"); then
      echo "::error::$url has no branch $ref"
      exit 1
    fi
    echo "thirdparty $name $got ($branch)" | tee -a ci-logs/family.txt
  done < <(jq -r --arg b "$branch" '(.thirdparty // {}) | to_entries[] | [.key, (.value.branch[$b] // "-"), .value.repository] | @tsv' \
    "$repo/.github/ci-matrix.json")
fi
