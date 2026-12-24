#!/usr/bin/env bash
# Prove on an installed site that Moodle refuses the plugin without its sibling or with one too old.
#
# Usage: dependency_probe.sh <moodle-dir> <component> <sibling> <sibling-path> <log-directory>
set -euo pipefail

moodle="$1"
component="$2"
sibling="$3"
path="$4"
logs="$5"
webroot="$moodle"
if [[ -d "$moodle/public" ]]; then webroot="$moodle/public"; fi
mkdir -p "$logs"
report="$logs/dependency-probe.md"
printf '| situation | upgrade exit | Moodle names the plugin | result |\n|---|---|---|---|\n' > "$report"
hold=$(mktemp -d)
rc=0

# Moodle must stop the upgrade because of this plugin; any other error is no proof.
refused() {
  local status=0 named=no result='refused as expected'
  (cd "$moodle" && php admin/cli/upgrade.php --non-interactive --allow-unstable) > "$logs/dependency-probe.log" 2>&1 || status=$?
  if grep -q "$component" "$logs/dependency-probe.log"; then named=yes; fi
  if [[ "$status" -eq 0 || "$named" == no ]]; then
    result='NOT refused'
    rc=1
    tail -20 "$logs/dependency-probe.log"
  fi
  echo "| $1 | $status | $named | $result |" | tee -a "$report"
}

mv "$webroot/$path" "$hold/sibling"
refused "$sibling missing"
mv "$hold/sibling" "$webroot/$path"
cp "$webroot/$path/version.php" "$hold/version.php"
sed -i -E 's/(plugin->version[[:space:]]*=[[:space:]]*)[0-9]+/\12020010100/' "$webroot/$path/version.php"
refused "$sibling too old (2020010100)"
cp "$hold/version.php" "$webroot/$path/version.php"
if [[ "$rc" -ne 0 ]]; then echo "::error::Moodle accepted $component without a fitting $sibling"; fi
exit "$rc"
