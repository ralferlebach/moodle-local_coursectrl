#!/usr/bin/env bash
# Install the published state of the plugin family, then upgrade to the state under test.
#
# Usage: upgrade_check.sh <repo-dir> <component> <plugin-path> [<sibling>=<path>...]
#
# "Published" is the newest commit of main; when that is the commit under test (a run on main),
# the commit before it. Runs after the test suites on the database of the cell: the site uses the
# normal table prefix, the suites use their own. Checks the exit status of install and upgrade, the
# database schema and that Moodle recorded the version of version.php.
# ci-logs/upgrade.md holds the versions before and after.
set -euo pipefail

repo=$(cd "$1" && pwd)
component="$2"
path="$3"
shift 3
moodle="${MOODLE_DIR:-$PWD/moodle}"
owner="${UPGRADE_SOURCE:-https://github.com/ralferlebach}"
webroot="$moodle"
if [[ -d "$moodle/public" ]]; then webroot="$moodle/public"; fi
logs="$PWD/ci-logs"
mkdir -p "$logs"
old=$(mktemp -d)
new=$(mktemp -d)
report="$logs/upgrade.md"
printf '| plugin | published commit | installed version | version after upgrade | version.php |\n|---|---|---|---|---|\n' > "$report"

version_of() { grep -oE 'plugin->version[[:space:]]*=[[:space:]]*[0-9]+' "$1/version.php" | grep -oE '[0-9]+$'; }
recorded() { (cd "$moodle" && php admin/cli/cfg.php --component="$1" --name=version); }

# Move a plugin out of the way; the target must not exist.
declare -A before=() commit=()
pairs=("$component=$path" "$@")
under_test=$(git -C "$repo" rev-parse HEAD 2>/dev/null || echo unknown)
for pair in "${pairs[@]}"; do
  name="${pair%%=*}"
  dir="${pair#*=}"
  git clone --quiet --depth 2 --branch main "$owner/moodle-$name.git" "$old/$name"
  if [[ "$name" == "$component" && "$(git -C "$old/$name" rev-parse HEAD)" == "$under_test" ]]; then
    git -C "$old/$name" checkout --quiet HEAD~1
  fi
  commit[$name]=$(git -C "$old/$name" rev-parse --short=12 HEAD)
  before[$name]=$(version_of "$old/$name")
  mv "$webroot/$dir" "$new/$name"
  mkdir "$webroot/$dir"
  git -C "$old/$name" archive HEAD | tar -xf - -C "$webroot/$dir"
done

(cd "$moodle" && php admin/cli/install_database.php --agree-license --fullname=Upgrade --shortname=up \
  --adminpass='Upgrade-1!' --adminemail=ci@example.invalid) > "$logs/upgrade-install.log" 2>&1 \
  || { tail -30 "$logs/upgrade-install.log"; echo "::error::installing the published state failed"; exit 1; }
for pair in "${pairs[@]}"; do
  name="${pair%%=*}"
  got=$(recorded "$name")
  if [[ "$got" != "${before[$name]}" ]]; then echo "::error::$name: installed $got instead of ${before[$name]}"; exit 1; fi
done

for pair in "${pairs[@]}"; do
  name="${pair%%=*}"
  dir="${pair#*=}"
  mkdir -p "$old/installed"
  mv "$webroot/$dir" "$old/installed/$name"
  mv "$new/$name" "$webroot/$dir"
done
(cd "$moodle" && php admin/cli/purge_caches.php && php admin/cli/upgrade.php --non-interactive --allow-unstable) \
  > "$logs/upgrade-run.log" 2>&1 \
  || { tail -30 "$logs/upgrade-run.log"; echo "::error::the upgrade failed"; exit 1; }
(cd "$moodle" && php admin/cli/check_database_schema.php) 2>&1 | tee "$logs/upgrade-schema.log"

rc=0
for pair in "${pairs[@]}"; do
  name="${pair%%=*}"
  dir="${pair#*=}"
  want=$(version_of "$webroot/$dir")
  got=$(recorded "$name")
  echo "| $name | ${commit[$name]} | ${before[$name]} | $got | $want |" >> "$report"
  if [[ "$got" != "$want" ]]; then echo "::error::$name: version $got after the upgrade, expected $want"; rc=1; fi
done
cat "$report"
if [[ -n "${GITHUB_STEP_SUMMARY:-}" ]]; then cat "$report" >> "$GITHUB_STEP_SUMMARY"; fi
exit "$rc"
