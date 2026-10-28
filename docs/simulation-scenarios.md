# Simulation scenarios: form, state model and replay

Issues: [#67](https://github.com/ralferlebach/moodle-local_coursectrl/issues/67), [#68](https://github.com/ralferlebach/moodle-local_coursectrl/issues/68), [#69](https://github.com/ralferlebach/moodle-local_coursectrl/issues/69).
Since: 1.3.0 (2026101800).

## For teachers

* **Activity states** (Simulation tab → "Activity states") is the one place where completion, "passed" and grade are entered. The quick-edit controls under "Recommended next steps" change the same values.
* When one value changes another (for example "passed" sets the grade to the pass grade), a short explanation appears below the form. Nothing changes silently.
* An empty grade means **no grade**; `0` is a grade of zero. Decimal comma and point are both accepted.
* After **Run simulation** the address contains `scenario=<token>`. Reloading, going back and forward or bookmarking reopens exactly this scenario in your session.
* **Link to this scenario** works only in your own session; to share a scenario, use **Download scenario (JSON)**.
* **Reset scenario** removes all stored scenarios of the course from your session.
* Deep-analysis findings have an **Open in Simulation** link that opens the scenario that proves the finding.
* If the course was changed after a scenario was created, the scenario is checked against the current course and the adjustments are listed (removed activities, groups, groupings).
* Groupings follow from groups. A grouping without a selected group of it is ignored and reported.

## State model (#68)

`simulation_state_model` (PHP) and `local_coursectrl/simulation_state` (JavaScript) implement the same contract, checked by the shared golden vectors in `tests/fixtures/simulation_state_vectors.json` (PHPUnit and `node --test tests/js/*.test.js`).

* State per activity: `completed` (bool), `passed` (bool), `grade` (null or 0–100, one decimal). `null` ≠ `0`.
* `apply_action` (interactive): the last deliberate action wins; follow-up changes are returned with a rule code and shown: `pass_sets_grade`, `unpass_clears_grade`, `grade_sets_pass`, `completion_follows_pass`, `completion_implies_pass`.
* `normalise` (server, idempotent, fixed priority): checkboxes before grade; on a conflict the less advanced completion wins; a checkbox is never re-checked from a leftover grade. Conflicts are reported: `passed_grade_below_threshold`, `passed_without_grade`, `unpassed_grade_above_threshold`, `completion_requires_pass`, `field_not_configured`, plus `grade_invalid` and `grade_clamped` from parsing.

## Form (#67)

* Exactly one named input per activity and field: `sim_complete[cmid]`, `sim_passed[cmid]`, `sim_grade[cmid]`, plus a hidden `sim_present[cmid]` so that an unchecked box is an explicit false.
* The canonical inputs sit in a `<details>` element and work without JavaScript. Quick-edit controls are unnamed proxies; without JavaScript they show a static state.
* With JavaScript one client store holds the states, renders all views and serialises them into the hidden `scenario` field on submit. Changes made to the canonical inputs without events are taken over before submitting.
* The server rejects requests in which a per-activity field occurs more than once (`scenario_duplicate_field`) instead of guessing which copy is current.

## Transport and replay (#69)

* The form is sent with **POST** and `sesskey`; the server validates the input into a versioned `simulation_scenario` (format 1), stores it and redirects to `checks.php?courseid=…&tab=simulation&scenario=<token>` (post/redirect/get).
* Scenario JSON (deterministic, sorted keys):

  ```json
  {"version":1,"state_version":2,"courseid":2,"timestamp":1767225600,
   "groupids":[3],"groupingids":[1],"revision":"1767000000",
   "cms":{"14":{"completed":true,"passed":true,"grade":80.0}}}
  ```

* Storage: `scenario_store` keeps scenarios in the Moodle **session** only (20 per course, 8 hours). Nothing is written to the database, so there is no personal data to export or delete; the scenario is a teacher's hypothesis and ends with the session. A token is bound to course and session.
* Old links (`simulation.php` or `checks.php?…&run=1&sim_complete[…]=…`, `completions[]`, `groupids[]`) are converted once into a stored scenario and redirected to its token.
* Deep-analysis findings store a witness scenario; `fromfinding=<riskid>` (same course only) creates the scenario from it.
* Date and time are interpreted and shown in the teacher's timezone.

## Tests

* PHP: `simulation_state_model_test`, `scenario_request_parser_test` (duplicates, plain form, legacy, JSON, timezone), `simulation_controller_test` (store, replay, hash, revision change, foreign course, expired and foreign-session tokens, cap, findings, grouping derivation), `simulation_state_normalizer_test` (deprecated adapter).
* JavaScript: `tests/js/simulation_state.test.js`.
* Behat: `tests/behat/simulation_scenario.feature` – select/clear "passed", 0 vs. empty, threshold 49.9/50, invalid grade, proxies, one named input per field, no-JavaScript form, reset, legacy link.
