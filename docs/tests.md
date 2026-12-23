# Test layers and what they cover (Local #45, #49, #54, #55, #62)

| Layer | Purpose | Command |
|---|---|---|
| PHPUnit | Rules, data access, permissions, adapters against real modules | `vendor/bin/phpunit --testsuite local_coursectrl_testsuite` and one suite per subplugin |
| Node tests (`tests/js`) | Pure functions and state of the scripts without a browser: delta, pinned plan, wall-clock arithmetic, simulation state, dialogs | `node --test tests/js/*.test.js` |
| Behat | Installation in a real course, roles, core data | `@local_coursectrl` |
| Playwright with axe (`tests/playwright`) | Workflows in the browser, network errors, languages, keyboard, screen sizes, themes | `npx playwright test` with the seed |
| k6 (`tests/performance`) | Response times and queries for 20, 100 and 500 activities | `tests/performance/run.sh` |

The layers do not replace each other. A test that cannot run says why; nothing is counted as passed that
did not run.

## User stories

| Story | Where |
|---|---|
| Shift dates: choose, preview, execute, undo | `workflow.spec.js`, `shift_mode.spec.js`; `tests/manager` |
| Clock change: calendar days or elapsed time | `shift_mode.spec.js`; `tests/local/shift` |
| See what a change did | `tests/local/impact/impact_test.php` |
| The network or the server fails during a scan | `dashboard_resilience.spec.js` |
| Find out why learners cannot get on, export the evidence, open the witness scenario | `deep_analysis.spec.js`; `tests/local/evidence` |
| Simulate a learner, several windows, course changed meanwhile, 500 activities | `simulation.spec.js`; `tests/local/simulation` |
| Get from a finding to the activity, its settings and back | `navigation.spec.js` |
| Use every page and dialog with the keyboard, on a phone, zoomed, in both themes | `presentation.spec.js` |
| German and English without mixture | `i18n.spec.js`, `navigation.spec.js`; `tests/ui_literals_test.php` |
| Learner: next step, preferences, reminders, calendar | Playwright of `block_coursectrllearntip`; `tests/local/learner`, `tests/local/reminder` |

## Adapters and calendar providers

`tests/subplugin_contract_matrix_test.php` runs the same contract against every adapter and provider listed in
`tests/fixtures/subplugin_manifest.json`: fields against the real module table, validation, preview equal to
execution, and each field shifted alone. An installed subplugin that is not in the list, a listed one that is
missing, or a module that is absent where the list requires it fails the run. Tests of their own exist for
the adapters of assignment and quiz; attempts and deadlines of six modules are compared with core in
`tests/local/evidence/recovery_facts_test.php`.

Calendar providers: HTTP errors, timeout, unusable answers and the ban on requests during a page in
`tests/local/contract/calendar_provider_response_test.php`; country, region, cache and "unknown" in
`tests/local/calendar/institutional_calendar_test.php` and `tests/manager/calendar_manager_test.php`.

## Proof that the tests can fail

Before a delivery, protections are removed one at a time in a copy and the named tests have to turn red
(wrong target accepted, hidden grade disclosed, broken adapter, other contract version, foreign change
claimed, link without permission, and others). The list with results is part of the delivery evidence.
