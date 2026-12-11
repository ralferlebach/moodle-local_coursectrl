# Session 022 — Simulation scenarios, evidence graph, deep analysis, template CI, Learn Tip P0

**Date:** 2026-10-17/18
**Scope:** local_coursectrl 1.3.0 (2026101800), block_coursectrldates 1.2.0 (2026101800), block_coursectrllearntip 0.1.0 alpha (2026101800, new)
**Status:** ✅ PHPUnit, Behat and Playwright green on Moodle 4.5.15 and 5.3+; all moodle-plugin-ci lint gates with 0 warnings
**Delivery:** `local_coursectrl-2026101800.zip`, `block_coursectrldates-2026101800.zip`, `block_coursectrllearntip-2026101800.zip`

---

## Work items

| Item | Result |
|---|---|
| #67 One authoritative input per activity | done |
| #68 Deterministic state model (PHP + JS, golden vectors) | done |
| #69 Versioned scenario, session store, PRG, token URLs, replay | done |
| #70 Shared evidence and access graph (`local\evidence`) | done |
| #71 Deep analysis on the evidence graph | done |
| #66 Group / grouping conditions | done |
| #56 PHPUnit attributes (all three plugins) | done |
| CI from moodle-plugintemplate, identical for all plugins, no schedules | done |
| Learn Tip P0 (Block #1, #6; Local #61 honoured) | done |
| Playwright user stories for all three plugins | done |

Bugs found on the way (issue files delivered alongside the ZIPs):

| ID | Plugin | Title |
|---|---|---|
| CCH-L09 | local, block | CI fails on database services and release workflow → template pipelines |
| CCH-L10 | local | Simulation never applied section availability (undefined `$snapshot`) |
| CCH-L11 | local | Back/forward shows a different scenario than the URL |
| CCH-L12 | local | Badges unreadable on Moodle 5.x (Bootstrap 4 badge classes) |
| CCH-L13 | all | moodle-plugin-ci lint gates fail with zero tolerance |
| CCH-B06 | block | Calendar month link fails WCAG contrast |
| TPL-01 | template | Placeholders and wrong defaults break a fresh block plugin |

## CI

`tools/ci/gen.py <repo> <component>` writes `moodle-plugin-ci-dev.yml`,
`moodle-plugin-ci-main.yml` and `playwright.yml`; `tools/ci/apply_common.py` adds the
coverage gate, `phpcs.xml`, `.gitattributes` export-ignore rules, `.gitignore` and
`db/removed_files.txt`. Matrices: dev 4.5/8.1/pg, 5.0/8.2/mariadb, 5.3/8.4/pg (PHPUnit),
Behat 4.5 + 5.3; main 12 cells over 4.5–5.3, PHP 8.1–8.4, both databases. Triggers: push
(`main`, `development`), pull request, manual — no `schedule`. Template load tests (k6/JMeter)
were not adopted: they test FlexAccess enrolment flows.

## Verification (local)

| Check | Moodle 4.5.15 | Moodle 5.3+ |
|---|---|---|
| PHPUnit, all suites of the three plugins | 787 tests ✅ | 787 tests ✅, no deprecations |
| Behat `@local_coursectrl,@block_coursectrldates,@block_coursectrllearntip` | 93 scenarios / 1075 steps ✅ | 92/93 in the full run (one `theme_boost/loader` JS timeout while the 4.5 ZIP install ran in parallel); `@block_coursectrldates` re-run 17/17 ✅ |
| Playwright local / dates / learntip | 9 / 3 / 3 ✅ | 9 / 3 / 3 ✅ |
| phplint, phpdoc, validate, savepoints | ✅ | ✅ |
| mustache, phpcs `--max-warnings 0`, grunt `--max-lint-warnings 0` | ✅ | ✅ |
| Coverage (lines, pcov) local / dates / learntip | 70.2 / 60.9 / 95.7 % | – |
| ZIP install (`git archive`, export-ignore honoured) | fresh install, 22 CourseCtrl components up to date ✅ | fresh install, 22 CourseCtrl components up to date ✅ |

Performance baseline (`performance_baseline_test`, 4.5): 20 / 100 / 500 activities —
graph 0.002 / 0.003 / 0.04 s, deep analysis 0.004 / 0.03 / 0.20 s.

## Notes for the next session

- First GitHub Actions run is still open (no push access from the container).
- Learn Tip P1 needs the learner service of local_coursectrl (Local #61).
- On 5.3, purge caches after mirroring `styles.css`, otherwise axe checks run against stale CSS.
- Moodle 5.3 `npm ci` needs the shifter/istanbul tarballs patched to local files (as on 4.5).
