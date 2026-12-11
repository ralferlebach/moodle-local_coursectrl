# Evidence and access graph

Issue: [#70](https://github.com/ralferlebach/moodle-local_coursectrl/issues/70) · related: #66 (group semantics), #61, #65, Learn Tip #8.
Since: 1.3.0 (2026101800).

## Purpose

One engine answers the same five questions for every consumer:

1. Is the activity visible and accessible **now**?
2. If not, can it become accessible **later** – when, under which prerequisites, how certain?
3. Is it already **completed or passed**?
4. a) Which currently locked activities does it **unlock**, directly or indirectly?
   b) Can it still be **completed or improved** (attempts, reopening)?

Consumers only rank or report. They never evaluate availability themselves:

| Consumer | Context | Uses |
|---|---|---|
| Interactive simulation (`checks.php?tab=simulation`) | hypothetical profile (teacher scenario) | access now, future access, next steps, blocked |
| Deep analysis (`checks.php?tab=risks`) | hypothetical profiles (constructive and critical learner per group profile) | future access, blockers, recovery, unlock impact |
| Learn Tip (`block_coursectrllearntip`, planned via Local #61) | real learner (logged-in user) | next step, unlock impact, completion/grade display |

## Components (`classes/local/evidence`)

| Class | Role |
|---|---|
| `course_structure` | Immutable structure snapshot: activities in course order, sections and their subsection owner, activity groupings, grade items and pass grades (`course_meta`), grouping → groups, course completion criteria. Loaded once with batched reads (`load()` from core, `from_snapshot()` from an inventory snapshot). |
| `learner_context` | Interface of a fact source; `get_scope()` is `real_learner` or `hypothetical_profile`. |
| `real_learner_context` | Real data of one user through core only: `cm_info::uservisible` (access), `completion_info` (completion), gradebook (grades, hidden flags), `groups_get_user_groups()` (groups and groupings), `moodle/site:accessallgroups`. |
| `hypothetical_profile_context` | A teacher's scenario or an analysis profile. Groupings are **derived from the groups**; a simulated student never has `accessallgroups`. |
| `activity_evidence_graph_service` | The engine. `build(context, options)` returns an `evidence_graph`. |
| `evidence_graph` | Versioned DTOs per activity, filters (`all_visible`, `still_reachable`, `still_open`), `next_steps()`, `blocked()`, `to_array()` export. |
| `recovery` + `local\contract\recovery_provider` | Question 4b. Adapters of `coursectrlmod_quiz`, `coursectrlmod_assign` and `coursectrlmod_lesson` implement the provider (attempts, reopening, grade method). Modules without a provider are **unknown**, never "finally failed". |

## Rules

* Current access of a single condition comes from `simulation\condition_evaluator` – the same evaluator for every consumer. Fixes from #66:
  * `group` without id (or id 0) needs at least one group membership ("any group").
  * `grouping` with `activity: true` uses the activity's grouping (`cm_info->groupingid`); without one the result is **unknown**.
  * a grade condition without a grade fails like in core; grade items without an activity (course total, categories, secondary items) are unknown.
  * `completion` with `cm: -1` resolves to the previous activity with completion tracking in course order.
* In the real context core decides current access; when the engine disagrees, the DTO carries `core.disagreement` and the certainty becomes `uncertain`.
* Future access is a least fixpoint over the lattice `never < unknown < later < pass`, with AND = minimum, OR = maximum. Activities start at `never`; mutual dependencies (cycles) therefore stay `never`.
* Leaves: `date >=` in the future → later (with date); `date <` in the past → never; completion/grade of another activity → that activity's reachability, combined with its recovery (`exhausted` → never, `unknown` → unknown); missing group or grouping → never (membership is fixed for a learner); unsupported condition plugins → unknown. Negated sets are decided now; their future is never only when they consist of group facts, otherwise unknown.
* Time: each result carries the earliest possible start and the earliest deadline (`date <`). When the earliest start is not before a deadline of the same AND, the result is `never` with `condition.timing_deadlock`.
* Sections gate their activities; delegated sections (subsections) are additionally gated by their subsection activity.

## DTO (version 1)

```json
{
  "version": 1, "cmid": 14, "name": "Quiz 1", "modname": "quiz", "sectionid": 3,
  "access_now": {"visible": true, "accessible": false, "status": "fail", "source": "engine", "reasons": []},
  "future_access": {"status": "scheduled_and_conditional", "value": "later", "earliest_ts": 1767225600,
                    "blocking_reasons": [{"type": "date", "future": "later", "code": "condition.date_future"}]},
  "completion": {"tracking": "automatic", "state": 0, "completed": false, "passed": false, "requires_pass": true},
  "grade": {"has_item": true, "status": "pending", "grade_pct": null, "gradepass_pct": 50.0},
  "recovery": {"status": "possible", "attempts_used": null, "attempts_allowed": 2, "reopen": "none", "source": "coursectrlmod_quiz\\adapter"},
  "prerequisites": [{"cmid": 12, "type": "completion", "expected": 1, "status": "fail", "reachable": "pass"}],
  "unlock_impact": {"direct": [15], "indirect": [16, 17], "recommended_unblock_cmid": null},
  "evidence": ["condition.date_future"],
  "certainty": "certain",
  "is_criterion": false
}
```

`future_access.status`: `available_now`, `scheduled`, `conditional`, `scheduled_and_conditional`, `unreachable`, `unknown`.
`grade.status`: `not_graded`, `pending`, `received_passed`, `received_failed`, `received_unknown_pass_status`, `hidden_or_unavailable`.
`recovery.status`: `not_applicable`, `not_needed`, `possible`, `teacher_dependent`, `exhausted`, `unknown`.

The graph scope (`analysis_scope`): `version`, `scope`, `courseid`, `revision`, `timestamp`, `label`, `profile_count`, `truncated`, `activity_count`. It never contains a user id.

## Capability and privacy review

* The real context is built only for the logged-in learner by the consumer (Learn Tip); nothing is stored.
* Activities the learner cannot see on the course page (`cm_info::is_visible_on_course_page()`) are excluded; a prerequisite on such an activity appears only as `prerequisite.hidden` without id or name.
* Grades hidden from the learner (item or grade hidden, no `moodle/grade:viewhidden`) are reported as `hidden_or_unavailable` with `grade_pct: null`.
* Hypothetical contexts contain no personal data; scenario values can never enter a real context (different classes, scope recorded in every result).
* Deep-analysis findings persist only structural evidence (activity ids, group ids of profiles, witness scenarios without users) in `local_coursectrl_risk`, already declared in the privacy provider.

## Migration of the old engines

| Old | New | Status |
|---|---|---|
| `simulation\visibility_simulator` | `activity_evidence_graph_service::build()` → `access_now` | `@deprecated` since 1.3.0, removal planned for 1.5.0 |
| `simulation\next_step_engine` | `evidence_graph::next_steps()` / `blocked()` | `@deprecated` since 1.3.0, removal planned for 1.5.0 |
| `simulation\simulation_state_normalizer` | `simulation_state_model` (issue #68) | `@deprecated` adapter |
| `analysis\deep_journey_simulator` | `analysis\evidence_findings` | no longer used by the runner; kept for API compatibility |
| `analysis\completion_reachability_checker` | `evidence_findings` with `evidence\completion_model` (all criterion types, core aggregation) | removed in 2026121000 (#46) |

The simulation page and the deep analysis use the new engine. Learn Tip will consume `real_learner_context` through the planned learner API (Local #61); its block (0.1.0) only detects whether that API exists. The old classes still pass their own unit tests until removal.

## Tests

* `tests/local/evidence/activity_evidence_graph_service_test.php` – the five questions on real courses: dates, chains and unlock impact, cycles, untracked prerequisites, any-group/explicit groups, groupings (derived, activity grouping with and without grouping), OR/NOT/previous/unsupported, recovery with limited and unlimited attempts, sections, hidden activities, filters, export.
* `tests/local/evidence/core_comparison_test.php` – **core vs. simulation**: a real student's facts read through core and fed to the engine as a hypothetical profile give the same access decision for 20 condition mixes; privacy of the real context.
* `tests/local/simulation/condition_evaluator_test.php` – #66 cases (any group with 0/1/2 groups, activity grouping, accessallgroups, NOT any group, previous activity, grade semantics).

## Performance baseline

Measured with `tests/local/evidence/performance_baseline_test.php` (Moodle 4.5, PHP 8.3, PostgreSQL 16, container; set `LOCAL_COURSECTRL_PERF=1` for 500 activities). Courses contain completion chains, dates and group restrictions.

| Activities | Structure load | Graph (one profile) | Deep analysis (3 profiles × 2 learners) |
|---|---|---|---|
| 20 | 0.12 s | 0.002 s | 0.004 s |
| 100 | 0.15 s | 0.003 s | 0.03 s |
| 500 | 0.57 s | 0.04 s | 0.20 s |
