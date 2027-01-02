# Moodle versions, upgrades and deprecations (Local #56)

| Moodle | PHP | Databases | Tree |
|---|---|---|---|
| 4.5 | 8.2, 8.3 | PostgreSQL, MariaDB | plugins in the root |
| 5.0 | 8.2 to 8.4 | PostgreSQL, MariaDB | plugins in the root (`mod_capquiz` has no release for 5.0) |
| 5.1 | 8.2 to 8.4 | PostgreSQL, MariaDB | `public/` |
| 5.2 | 8.3, 8.4 | PostgreSQL, MariaDB | `public/` |
| 5.3 | 8.3, 8.4 | PostgreSQL 17, MariaDB 11.4 | `public/` |

`.github/ci-matrix.json` holds the combinations that run in CI; `tests/fixtures/subplugin_manifest.json`
names what has to be there in each version.

## Upgrade

An upgrade from 2026121000 to release 1.3.0 adds three tables for reminders and calendar subscriptions and one
nullable column for the effect of changes. Existing batches keep their state, can still be undone, and show
no invented effect. Before a delivery this path runs on every version: a site with the published
development state, a shifted course and both blocks, then the new code, Moodle's own schema check, and the
undo of the old batch with the new code.

## Deprecations

- Own code calls no function that one of the supported versions marks as deprecated. In the tests of Moodle
  4.5 to 5.1 a deprecation notice of core is a failure; with 5.2 and later PHPUnit only counts it as a notice.
  `run_phpunit.sh` therefore fails when the summary contains notices or deprecations.
- PHPUnit 11 (Moodle 5.x) reports test metadata in comments as deprecated. All test classes carry the
  attributes; the comments stay because PHPUnit 9 (Moodle 4.5) reads only them. When both are present,
  PHPUnit 11 uses the attribute and reports nothing. The suites run with `--display-all-issues`, so
  anything left would be listed.
- Bootstrap: templates use the Bootstrap 5 names; `styles.css` supplies the ones Moodle 4.5 lacks. A
  browser story checks that every class exists in the theme.
- `ci-logs/phpunit-suites.md` in the artifacts of every PHPUnit job names the count per suite and compares it with
  the 667 deprecations PHPUnit 11 reported before.
- Warnings that come from Moodle itself or from third-party modules are listed with their source in the
  delivery evidence and are not suppressed here.
