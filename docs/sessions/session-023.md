# Session 023 — Re-audit 2026-10-19: rollback, shift plan, learner semantics, Learn Tip MVP

**Date:** 2026-10-21
**Scope:** local_coursectrl 1.4.0, block_coursectrldates 1.2.1, block_coursectrllearntip 0.2.0 alpha (all 2026102100);
adapters quiz/assign/lesson 1.2.0, feedback 1.0.1
**Input:** *CourseCtrl-Pluginfamilie – strenger Re-Audit der ZIP-Codebases 2026101800* (F01–F13)
**Delivery:** release ZIPs with `RELEASE-MANIFEST.json`, git bundles, `REAUDIT-2026-10-19_resolution.md`, issue files

---

## Findings and changes

| Finding | Change | Main evidence |
|---|---|---|
| F01 rollback (#41) | `restore_result` contract, binding, read-back, all-or-nothing, calendar refresh | `rollback_manager_test` (fault injection, real transactions) |
| F02/F03 shift (#42–#44) | `shift_plan` shared by preview/execution; strict delta; range/order checks; stale preview; calendar days | `shift_plan_test`, `shift_execution_test` |
| F04 dates AJAX (#6) | confirmed success only; accessible errors; retry; assistant only for shifters | `assistant_errors.spec.js`, Behat role case |
| F05 groupings (#65) | recordset memberships; subset profiles; folding; truncation | `group_profile_extractor_test` |
| F06–F08 learner semantics (#61) | `outcome`; still open = accessible now; hidden-grade redaction | `learner_outcome_test` (truth table, side channel) |
| F09 Learn Tip (#2, #8, #58) | `learner_service`, `local_coursectrl_get_my_recommendations`, block tip + matrix | `learner_service_test`, Learn Tip PHPUnit/Behat/Playwright |
| F10 navigation (#64, #54, dates #7) | `activity_links` | `activity_links_test`, Playwright navigation stories |
| F11 findings (#70, #71) | `finding_merger` (source, id, fold) | `finding_merger_test` |
| F12 release evidence (#62) | README release gate, badges, `RELEASE-MANIFEST.json`, family pin | `readme_test` (3 plugins) |
| F13 rest (#53, #47) | completion calendar sync, secondary grade items unknown, batched attempts | `batch_attempts_test` |

Bugs found on the way: CCH-L14 (feedback adapter field map), CCH-L15 (failed batch stayed pending),
CCH-L16 (empty next-step links), CCH-B07 (assistant offered to students).

## Verification (local)

| Check | Moodle 4.5.15 | Moodle 5.3+ |
|---|---|---|
| PHPUnit, all suites of the three plugins | 886 ✅ | 886 ✅, no deprecations |
| Behat `@local_coursectrl,@block_coursectrldates,@block_coursectrllearntip` | 95 scenarios / 1101 steps ✅ | 95 scenarios / 1101 steps ✅ |
| Playwright local / dates / learntip | 10 / 12 / 4 ✅ | 10 / 12 / 4 ✅ |
| phplint, phpdoc, validate, savepoints, mustache, phpcs 0 warnings, grunt 0 warnings | ✅ | ✅ |
| Coverage (lines) local / dates / learntip | 72.3 / 61.1 / 96.2 % | – |
| Fresh install from the release ZIPs | ✅ fresh install | ✅ fresh install |

## Notes for the next session

- Tests that must observe a database rollback need `$this->preventResetByRollback()`; otherwise
  the test's own reset transaction swallows the inner rollback.
- `moodle-plugin-ci phpdoc` rejects generic parameter types such as `array<int, \stdClass>`; use
  `\stdClass[]` or `array`.
- ESLint `no-throw-literal` is active: throw `Error` objects (with extra properties), not literals.
- Open: first GitHub Actions run; backup/restore and MariaDB checks; Learn Tip XP/calendar (#4, #10).
