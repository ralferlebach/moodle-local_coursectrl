# Continuous integration

The files in `.github/` are the source; this page explains them.

## When what runs

| Event | Workflow | Profile |
|---|---|---|
| Push to `development`, pull request to `development` | `ci.yml` | `dev`, 20 jobs |
| Push to `main`, pull request to `main`, tag `v*` | `ci.yml` | `full`, 31 jobs |
| By hand | `ci.yml` | `dev` or `full` to choose |
| The same pushes and pull requests | `codeql.yml` | JavaScript and workflows |
| Push to `main` | `scorecard.yml` | OpenSSF Scorecard |
| By hand | `screenreader.yml` | NVDA on Windows; not part of **CI complete** |

Feature branches are tested through their pull request, not on every push, so a commit does not run twice in
the same context. A pull request tests the merge result and `main` afterwards tests the merged commit; these
are different contents. A newer commit cancels the outdated run of the same branch or pull request; runs of
`main` and of tags are never cancelled. Nothing runs on a schedule.

## Matrix

PHP and database per Moodle version:

| Profile | Moodle | PHPUnit | Behat | Playwright with axe |
|---|---|---|---|---|
| `dev` | 4.5 | 8.2 PostgreSQL | 8.2 MariaDB | yes |
| `dev` | 5.0 | 8.3 MariaDB | – | – |
| `dev` | 5.1 | 8.4 PostgreSQL | – | – |
| `dev` | 5.2 | 8.3 MariaDB | – | – |
| `dev` | 5.3 | 8.4 PostgreSQL, 8.3 MariaDB | 8.3 PostgreSQL | yes |
| `full` | 4.5 | 8.2 MariaDB, 8.3 PostgreSQL | 8.2 MariaDB | yes |
| `full` | 5.0 | 8.2 MariaDB, 8.3 PostgreSQL | 8.3 PostgreSQL | yes |
| `full` | 5.1 | 8.2 PostgreSQL, 8.3 MariaDB, 8.4 PostgreSQL | 8.4 MariaDB | – |
| `full` | 5.2 | 8.3 MariaDB, 8.4 PostgreSQL | 8.3 PostgreSQL | – |
| `full` | 5.3 | 8.3 PostgreSQL, 8.4 MariaDB | 8.3 PostgreSQL, 8.4 MariaDB | yes |

PHP syntax is checked with 8.2 and 8.4; coding style, PHPDoc, Mustache, Grunt, savepoints, validation, PHPMD, PHPCPD and
actionlint on 4.5 and 5.3; PHPStan on 5.3. `ci_plan.py` rejects a combination Moodle does not support, PHP below 8.2, and a test
kind without a cell.

## Plugins and versions under test

This plugin needs none of its siblings. Both blocks install it from the newest commit of `development` in their
own runs, and Moodle checks the version they ask for.

Third-party modules used in tests come from checked, full commit SHAs in `.github/ci-matrix.json`: `mod_questionnaire`, `mod_studentquiz`, `mod_choicegroup`, `mod_capquiz` (not for Moodle 5.0).

Actions are bound to full commit SHAs, tools to versions, downloads to a checksum.

## What must not pass unnoticed

- `run_phpunit.sh` runs each required suite (`local_coursectrl`, `coursectrlmod_assign`, `coursectrlmod_quiz`) with its own configuration and reads the JUnit report. A missing,
  empty or foreign suite, notices and deprecations fail the job.
- `negative_probe.py` breaks the code on purpose in the cell with coverage and expects red: Assignment adapter no longer offers shifting; Quiz adapter no longer offers shifting.
- `upgrade_check.sh` installs `main`, upgrades to the state under test and compares the schema.
- `selftest.sh` checks that a missing suite, a skipped or cancelled job, an unreachable sibling and an invalid
  matrix end red, and that the coverage report names files as in the repository.
- `required_checks.py` compares the rule for `main` with the jobs: a name no job reports would block every merge, and a job
  that can be skipped would count as passed.
- **CI complete** (profile `full`) and **CI complete (dev)** are the names to look at: green only when every planned job
  has succeeded.

## Artifacts

`phpunit-*` (counts per suite, JUnit, environment, upgrade, probes), `behat-*` (screenshots and pages of failures),
`playwright-*` (results, screenshots, axe reports, traces), `static-*` (raw reports). Kept for 7 days.

## Branch rules

`.github/ruleset-main.json` is the rule for `main`: changes only through a pull request for a branch that contains the current
`main`, no force push, no deletion, and these checks green:

| Check | Comes from |
|---|---|
| **CI complete** | `ci.yml`, full profile only: every job has succeeded |
| **Static rules** | `ci.yml`: coding rules and PHPStan on all planned Moodle versions |
| **npm audit** | `ci.yml`: known vulnerabilities in the test tooling |
| **Workflow lint** | `ci.yml`: actionlint, shellcheck and the comparison of this table with the jobs |
| **CodeQL** | GitHub code scanning, from the results of `codeql.yml` |

GitHub compares the names exactly. Whoever renames a job changes the rule as well. The owner switches it on under *Settings → Rules →
Rulesets → New ruleset → Import a ruleset*. If a stricter rule exists, keep it and add only the required check. A second person
for the review is not demanded. The file is a template and says nothing about whether a rule is active; the workflows neither
check nor change it. After each merge `main` is one merge commit ahead of `development`: press *Update branch* right after opening
the next pull request, so that the full profile runs only once.

## External services

State on 31 December 2026:

| Service | State | Where |
|---|---|---|
| CodeQL | runs on GitHub | https://github.com/ralferlebach/moodle-local_coursectrl/actions/workflows/codeql.yml |
| OpenSSF Scorecard | published for `main` | https://scorecard.dev/viewer/?uri=github.com/ralferlebach/moodle-local_coursectrl |
| Coveralls | line coverage per commit, shown publicly; no branch coverage (PCOV does not measure it), no badge | https://coveralls.io/github/ralferlebach/moodle-local_coursectrl |
| OpenSSF Best Practices | not registered, no badge | https://www.bestpractices.dev/ |
| MDL Shield | no scan ordered, no badge | https://mdlshield.com/ |
