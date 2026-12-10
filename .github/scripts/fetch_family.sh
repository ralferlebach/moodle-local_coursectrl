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
#
# Siblings may also carry "tree" (full git tree id of the frozen sibling, modes included) and
# "source_ref". The fetched commit must have exactly that tree. If the pinned commit is not
# (yet) on the remote - a hand-over before the owner publishes it - the script may resolve a
# concrete commit on source_ref whose tree is identical, verifies it and logs its SHA. This
# is a hand-over aid, not a replacement for the exact SHA pin; there is no branch-tip fallback.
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

fetch_sibling() {
  local name="$1" sha="$2" tree="$3" ref="$4" url="$5" dest="$6"
  rm -rf "${dest:?}"
  git init --quiet "$dest"
  local got=""
  if git -C "$dest" fetch --quiet --depth 1 "$url" "$sha" 2>/dev/null; then
    got=$(git -C "$dest" rev-parse FETCH_HEAD)
    if [[ "$got" != "$sha" ]]; then
      echo "::error::$url resolved to $got instead of $sha"
      exit 1
    fi
    echo "sibling $name $sha (pinned commit)" | tee -a ci-logs/family.txt
  elif [[ "$tree" != "-" ]]; then
    echo "::warning::pinned $name commit $sha is not on $url; resolving by tree $tree on $ref"
    git -C "$dest" fetch --quiet --depth 200 "$url" "refs/heads/$ref"
    local c
    for c in $(git -C "$dest" rev-list FETCH_HEAD); do
      if [[ "$(git -C "$dest" rev-parse "$c^{tree}")" == "$tree" ]]; then
        got="$c"
        break
      fi
    done
    if [[ -z "$got" ]]; then
      echo "::error::no commit on $ref of $url has tree $tree; the frozen $name state is not published"
      exit 1
    fi
    echo "sibling $name $got (resolved by tree $tree; pinned $sha not published)" | tee -a ci-logs/family.txt
  else
    echo "::error::$url has no commit $sha and no tree pin to verify a substitute"
    exit 1
  fi
  git -C "$dest" checkout --quiet "$got"
  if [[ "$tree" != "-" && "$(git -C "$dest" rev-parse "HEAD^{tree}")" != "$tree" ]]; then
    echo "::error::$name commit $got has tree $(git -C "$dest" rev-parse "HEAD^{tree}"), expected $tree"
    exit 1
  fi
  rm -rf "${dest:?}/.git"
}

if [[ "$mode" != "--thirdparty-only" ]]; then
  while IFS=$'\t' read -r name sha tree ref url; do
    fetch_sibling "$name" "$sha" "$tree" "$ref" "$url" "$target/$name"
  done < <(jq -r '.siblings | to_entries[] | [.key, .value.sha, (.value.tree // "-"), (.value.source_ref // "development"), .value.repository] | @tsv' \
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
