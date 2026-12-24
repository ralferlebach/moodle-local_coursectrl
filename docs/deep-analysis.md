# Deep analysis: findings, evidence and migration

Issue: [#71](https://github.com/ralferlebach/moodle-local_coursectrl/issues/71) · depends on the [evidence graph](evidence-graph.md) (#70).
Since: 1.3.0 (2026101800).

## How the analysis works

`risk_assessment_runner::run()` combines three sources:

1. **Rule checks** – dead-end detector (hidden prerequisites, cycles, chains) and consistency checks (dates). Deterministic, status `confirmed` unless mapped otherwise below.
2. **Evidence findings** (`analysis\evidence_findings`) – for every group profile the evidence graph is built for two hypothetical learners:
   * **constructive**: starts without progress and passes everything it can reach;
   * **critical**: fails every reachable activity that has a pass grade and uses up all attempts.
3. **Course completion** – criteria that the constructive learner cannot reach.

The profile set comes from `group_profile_extractor` (groups of group conditions of activities and sections, groups behind grouping conditions and activity groupings, one group for "any group"). When its cap cuts the set short, `is_truncated()` is true and the coverage line says so.

## Finding model

Every finding has:

| Field | Meaning |
|---|---|
| `status` | `confirmed` (proven for the analysed profiles), `conditional` (depends on performance, group membership or incomplete coverage), `unknown` (a rule could not be decided), `not_applicable` (informational) |
| `case_class` | `timing_deadlock`, `impossible_prerequisite`, `group_conflict`, `deadline_too_early`, `impossible_completion_criterion`, `retake_exhausted`, `unknown_behavior` (rule checks may also use `date_consistency`, `structure_hint`, `rule_check`) |
| `evidence_code` | `evidence.<case_class>` |
| `certainty` | `certain` / `uncertain` |
| `cause` | the most specific blocking condition (`code`, `cmid`, dates, group) |
| `blocking_reasons` | all blocking conditions with their future value |
| `questions` | the five questions: access now, future access (+ earliest date), fulfilled, what depends on it, still feasible |
| `cascade_cmids` | downstream activities that are only blocked because of this root cause |
| `witness_scenario` | a simulation scenario (format v1) reproducing the blockage; opened via `checks.php?tab=simulation&fromfinding=<riskid>` |
| `actions` | teacher actions in three kinds: `position` (course page), `view` (timeline, groups, dependency graph), `settings` (activity or course settings). Actions only link to Moodle's own forms – nothing is changed without the teacher |
| `coverage` | profiles, profile labels, truncation, time base, number of activities |

There is **no probability**. `score` remains an internal sort key (status points: confirmed 20, conditional 10, unknown 5) and is not shown.

Rules that protect against false certainty:

* "Nobody can reach it" is `confirmed` only if the profile set is complete; otherwise `conditional`.
* Group-dependent reachability is reported only when it matters (course completion criterion, or no profile with a group reaches it).
* Unsupported condition plugins, unresolved activity groupings, unknown retake rules → `unknown`.

## Report

* Overview: **critical** (confirmed errors and warnings), **worth checking** (conditional and confirmed notices), **unclear** (unknown), informational.
* Coverage line: analysed profiles, activities, time base, truncation warning.
* Filters: status, case class, section, profile, "affects course completion".
* Each card: status badge, case class, plain-language cause, actions by kind, evidence drill-down with the five questions and blocking conditions, link to the witness scenario in the simulation.
* Export: `checks.php?courseid=<id>&tab=risks&export=json` (format `local_coursectrl/deep-analysis`, version 1: `coverage`, `findings`).

## Migration: old finding types → evidence codes

`analysis\finding_migration::annotate()` applies this table to new rule-check findings and to findings persisted by older versions. Persisted results with a `probability` field are marked `legacy`; the report asks for a new run.

| Old type | Case class | Status |
|---|---|---|
| `journey_unreachable`, `journey_unreachable_group` (legacy) | `unknown_behavior` | conditional, legacy |
| `completion_unreachable` (legacy) | `impossible_completion_criterion` | conditional, legacy |
| `completion_reachable` | `completion_reachable` | not_applicable |
| `remedial_path_available` | `remedial_path` | not_applicable |
| `dep_on_hidden`, `hidden_with_dependents` | `impossible_prerequisite` | confirmed |
| `circular_dep`, `circular_dep_transitive` | `impossible_prerequisite` | confirmed |
| `completion_required_no_tracking`, `completion_no_tracking` | `impossible_prerequisite` | confirmed |
| `dangling_dep`, `impossible_dep`, `r1_hidden` | `impossible_prerequisite` | confirmed |
| `r1_not_accessible` | `impossible_prerequisite` | conditional |
| `dangling_group`, `dangling_grouping` | `group_conflict` | confirmed |
| `deadline_before_dep_window`, `completionexpected_after_deadline`, `completionexpected_window` | `deadline_too_early` | confirmed |
| `temporal_conflict` | `timing_deadlock` | confirmed |
| `completionexpected_gap_exceeds_threshold`, `date_coupling`, `r0_*` | `date_consistency` | confirmed |
| `long_dep_chain` | `structure_hint` | not_applicable |
| any other type | `rule_check` | confirmed |

New types: `evidence_blockage` (constructive or critical blockage), `deadline_before_access` (expected completion before the activity can open), `completion_unreachable` (now evidence-based).

Export compatibility: the persisted rows keep their table layout; the JSON export adds fields and removes `probability`. Consumers that read `probability` must switch to `status`.

## Tests

* `tests/local/analysis/evidence_findings_test.php` – one matching and one non-matching fixture per case class, root folding, truncation, witness scenario validity, migration table.
* `tests/output/checks_page_test.php::test_risks_tab_evidence_view` – overview, five questions, actions, reload without probability.
* `tests/behat/deep_analysis.feature` – report, evidence drill-down, filters, witness scenario link (Moodle 4.5 and 5.3).
* `tests/output/finding_suggestions_test.php` – a realistic course with one mistake of every case class: the report names exactly these, in words a teacher can read, and every suggestion of the kind “settings” is followed through its own link and removes the finding without creating a new one.
