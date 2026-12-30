#!/usr/bin/env bash
# Fetch the sibling plugins and third-party test modules for one Moodle branch.
#
# Usage: fetch_family.sh <repo-dir> <moodle-branch> <target-dir> [--thirdparty-only|--siblings-only]
#        fetch_family.sh <repo-dir> --resolve
#
# --resolve prints the newest commits of the siblings as JSON. The plan job does that once; with its
# result in SIBLING_REFS every job of the run gets the same commits, also when a sibling is pushed meanwhile.
#
# CourseCtrl siblings (.github/coursectrl-family.json) come from the newest commit of
# development. main is used only when development does not exist on the remote
# (git ls-remote --exit-code: status 2). Any other failure (network, authentication, clone,
# checkout) stops the job with its real cause; it is never turned into a fallback. Whether the
# sibling satisfies this plugin is checked by Moodle itself ($plugin->dependencies) when
# moodle-plugin-ci installs it with "--extra-plugins <target-dir>".
#
# Third-party test modules (.github/ci-matrix.json) come from the exact, checked commit for the
# Moodle release; null means the module has no release for that Moodle version (not installed).
#
# Branch, commit and numeric version of everything fetched are appended to ci-logs/family.txt.
set -euo pipefail

repo="$1"
branch="$2"
target="${3:-}"
mode="${4:-all}"
if [[ "$branch" == --resolve ]]; then mode=--resolve; else mkdir -p "${target:?}" ci-logs; fi

version_of() {
  grep -oE 'plugin->version[[:space:]]*=[[:space:]]*[0-9]+' "$1/version.php" | grep -oE '[0-9]+$' || echo '?'
}

# first_existing_branch <url> <branch>...: prints the first branch that exists on the remote.
# Exit status 2 of ls-remote means "no such ref"; anything else is a real error and aborts.
first_existing_branch() {
  local url="$1" ref rc
  shift
  for ref in "$@"; do
    rc=0
    git ls-remote --exit-code --heads "$url" "refs/heads/$ref" >/dev/null || rc=$?
    if [[ $rc -eq 0 ]]; then
      echo "$ref"
      return 0
    fi
    if [[ $rc -ne 2 ]]; then
      echo "::error::git ls-remote $url failed (exit $rc); not treated as a missing branch" >&2
      return 1
    fi
    echo "branch $ref does not exist on $url" >&2
  done
  echo "::error::$url has none of the branches: $*" >&2
  return 1
}

siblings() {
  jq -r '.siblings | to_entries[] | [.key, .value.repository, (.value.branches | join(" "))] | @tsv' \
    "$repo/.github/coursectrl-family.json"
}

if [[ "$mode" == "--resolve" ]]; then
  refs_of_run='{}'
  while IFS=$'\t' read -r name url refs; do
    # shellcheck disable=SC2086 # refs is a space-separated branch list
    ref=$(first_existing_branch "$url" $refs)
    sha=$(git ls-remote --exit-code --heads "$url" "refs/heads/$ref" | cut -f1)
    refs_of_run=$(jq -c --arg n "$name" --arg r "$ref" --arg s "$sha" '.[$n] = {branch: $r, sha: $s}' <<< "$refs_of_run")
  done < <(siblings)
  echo "$refs_of_run"
  exit 0
fi

if [[ "$mode" != "--thirdparty-only" ]]; then
  while IFS=$'\t' read -r name url refs; do
    dest="$target/$name"
    rm -rf "${dest:?}"
    sha=$(jq -r --arg n "$name" '.[$n].sha // empty' <<< "${SIBLING_REFS:-{\}}")
    if [[ -n "$sha" ]]; then
      ref=$(jq -r --arg n "$name" '.[$n].branch' <<< "$SIBLING_REFS")
      git init --quiet "$dest"
      git -C "$dest" fetch --quiet --depth 1 "$url" "$sha"
      git -C "$dest" checkout --quiet FETCH_HEAD
    else
      # shellcheck disable=SC2086 # refs is a space-separated branch list
      ref=$(first_existing_branch "$url" $refs)
      git clone --quiet --depth 1 --branch "$ref" "$url" "$dest"
    fi
    sha=$(git -C "$dest" rev-parse HEAD)
    rm -rf "${dest:?}/.git"
    echo "sibling $name $ref $sha version $(version_of "$dest")" | tee -a ci-logs/family.txt
  done < <(siblings)
fi

if [[ "$mode" != "--siblings-only" ]]; then
  while IFS=$'\t' read -r name sha url; do
    if [[ "$sha" == "-" ]]; then
      echo "thirdparty $name not available for $branch" | tee -a ci-logs/family.txt
      continue
    fi
    dest="$target/$name"
    rm -rf "${dest:?}"
    git init --quiet "$dest"
    git -C "$dest" fetch --quiet --depth 1 "$url" "$sha"
    git -C "$dest" checkout --quiet FETCH_HEAD
    got=$(git -C "$dest" rev-parse HEAD)
    if [[ "$got" != "$sha" ]]; then
      echo "::error::$name: fetched $got instead of $sha"
      exit 1
    fi
    rm -rf "${dest:?}/.git"
    echo "thirdparty $name $sha version $(version_of "$dest") ($branch)" | tee -a ci-logs/family.txt
  done < <(jq -r --arg b "$branch" '(.thirdparty // {}) | to_entries[] | [.key, (.value.sha[$b] // "-"), .value.repository] | @tsv' \
    "$repo/.github/ci-matrix.json")
fi
