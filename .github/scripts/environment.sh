#!/usr/bin/env bash
# Write what a result was produced with: commits, versions, database.
#
# Usage: environment.sh <moodle-dir> <file>
set -euo pipefail

moodle="$1"
file="$2"
mkdir -p "$(dirname "$file")"
{
  echo "run: ${GITHUB_SERVER_URL:-local}/${GITHUB_REPOSITORY:-}/actions/runs/${GITHUB_RUN_ID:-} attempt ${GITHUB_RUN_ATTEMPT:-}"
  echo "event: ${GITHUB_EVENT_NAME:-local} ref: ${GITHUB_REF:-}"
  echo "plugin commit: $(git -C plugin rev-parse HEAD 2>/dev/null || echo unknown)"
  echo "moodle commit: $(git -C "$moodle" rev-parse HEAD 2>/dev/null || echo unknown)"
  # shellcheck disable=SC2016 # PHP code, not a shell expansion
  (cd "$moodle" && php -r '
    define("CLI_SCRIPT", true);
    define("MOODLE_INTERNAL", true);
    define("MATURITY_ALPHA", 50); define("MATURITY_BETA", 100); define("MATURITY_RC", 150); define("MATURITY_STABLE", 200);
    require(is_file("public/version.php") ? "public/version.php" : "version.php");
    echo "moodle release: ", $release, " (", $version, ")\n";
    echo "php: ", PHP_VERSION, "\n";')
  echo "database: ${DB:-pgsql}"
  echo "node: $(node --version 2>/dev/null || echo none)"
  echo "moodle-plugin-ci: $(moodle-plugin-ci --version 2>/dev/null || echo none)"
  if [[ -f ci-logs/family.txt ]]; then cat ci-logs/family.txt; fi
} | tee "$file"
