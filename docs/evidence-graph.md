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
| Learn Tip (`block_coursectrllearntip`, via Local #61) | real learner (logged-in user) | next step, unlock impact, completion/grade display |

## Components (`classes/local/evidence`)

| Class | Role |
|---|---|
| `course_structure` | Immutable structure snapshot: activities in course order, sections and their subsection owner, activity groupings, grade items and pass grades (`course_meta`), grouping → groups, course completion criteria. Loaded once with batched reads (`load()` from core, `from_snapshot()` from an inventory snapshot). |
| `learner_context` | Interface of a fact source; `get_scope()` is `real_learner` or `hypothetical_profile`. |
| `real_learner_context` | Real data of one user, read through the providers below, `groups_get_user_groups()` (groups and groupings) and `moodle/site:accessallgroups`. Holds only what this learner may know. |
| `hypothetical_profile_context` | A teacher's scenario or an analysis profile. Groupings are **derived from the groups**; a simulated student never has `accessallgroups`. |
| `activity_evidence_graph_service` | The engine. `build(context, options)` returns an `evidence_graph`. |
| `evidence_graph` | Versioned DTOs per activity, filters (`all_visible`, `still_reachable`, `still_open`), `next_steps()`, `blocked()`, `to_array()` export. |
| `recovery` + `local\contract\recovery_provider` | Question 4b. The adapters of quiz, assign, lesson, scorm, h5pactivity and workshop implement the provider. Modules without a provider are **unknown**, never "finally failed". |

## Providers (`classes/local/provider`)

Read-only interfaces with one core implementation each; `real_learner_context` accepts other implementations as constructor arguments (#51).

| Interface | Method | Result | Core source |
|---|---|---|---|
| `grade_provider` | `get_facts(course_meta, userid, now)` | grade item id → `status` (`none`, `graded`, `undisclosed`), `pct` (percentage as core's grade condition computes it), `passed` (absolute grade against the pass grade, as `completion_info` compares it; null without pass grade) | `grade_grades.finalgrade` with overrides; the tests compare it with `grade_get_grades()` |
| `completion_provider` | `get_activity_states(courseid, userid)` | cmid → core `COMPLETION_*` state | `completion_info::get_data()` |
| | `get_course_state(courseid, userid)` | `complete`, `incomplete`, `untracked` | `completion_info::is_course_complete()`; never derived from activities |
| `availability_provider` | `get_access(courseid, userid)` | cmid → `accessible`, `visible_on_page` | `cm_info::uservisible`, `is_visible_on_course_page()` |

* **Unknown stays unknown.** A missing course grade item is not created by reading; the course grade is then unknown.
* **Hidden grades.** Without `moodle/grade:viewhidden` a hidden item or grade is `undisclosed`, also when no grade exists yet. Course and category totals are then undisclosed too, because they contain the hidden grade. A completion that requires the pass grade, or that core recorded as passed or failed, is undisclosed with it: `completion.disclosed` is false and `completion.state` null. Conditions on such facts are `unknown` with the code `condition.grade_hidden`. Outcome, recovery, ranking, counts and reasons are therefore the same for a hidden pass and a hidden fail. What remains visible is what Moodle itself shows: whether core lets the learner into an activity.
* **Locked grades.** Decision of the owner of 31 December 2026 ([#47](https://github.com/ralferlebach/moodle-local_coursectrl/issues/47)): a locked grade that is visible stays visible, as in Moodle. Locking protects a grade against changes; it does not withhold it. Moodle shows a learner a locked grade in the grade report, so its value is reported here too. A grade that is locked and hidden is `undisclosed`, and the lock is not used then, because it would be a hint. For a visible failed or missing grade the lock (of the item or of the single grade) means that no new attempt can count until a teacher unlocks it: `recovery.status` is `teacher_dependent` instead of "try again". The lock itself appears in no answer for learners.
* **No cache for learner data.** Facts live in the context object, i.e. for one request and one user. There is no MUC store, session copy or cache key with learner data, so nothing has to be invalidated and no lifetime applies. Only core's own caches are used. The course structure holds configuration, no learner data.
* **Teacher audit and learner data are separate.** The deep analysis and the simulation use `hypothetical_profile_context` and never call a provider. The learner API has no user id parameter and answers only for the calling user.

### Grade items (`course_meta`)

`gradeitems` (item id → metadata), `gradeitemsbycmid` (cmid → item ids) and `courseitemid` come from one query. `gradeinfobycmid` is a view on them with the item an activity is judged by: the one named by its completion setting, otherwise the first value or scale item. Pass grades are converted to percent from `grademin` to `grademax`, so a scale starting at 1 is correct.

### Recovery facts (`local\contract\recovery_provider`)

`get_recovery_facts(int[] $cmids, ?int $userid, int $now)` is called once per module type; more activities cost no further queries. Without a user it describes the policy of the module (hypothetical profiles). `recovery_facts::make()` defines all keys: `attempts_allowed` (0 = unlimited, null = not known), `attempts_used`, `reopen`, `grade_method`, `window` with `opens`, `can_continue` (a running, draft or reopened attempt), `open_task` (another own task, e.g. a peer assessment) and `final_when_used`.

The facts follow the module, tests compare them with it: overrides of user and groups as quiz, assign and lesson combine them; extensions and locks of assign; the submission of the learner's team; waiting times between quiz attempts; previews do not count.

`recovery::assess()` decides in this order:

| Situation | Status |
|---|---|
| nothing graded | `not_applicable`, or `not_needed` once completed |
| passed, or completed without a pass grade | `not_needed` |
| result hidden from the learner | `unknown`, without any attempt data |
| no provider | failed: `unknown`, otherwise `possible` |
| time is over | `teacher_dependent` |
| an attempt can be continued | `possible` (`possible_later` before the start) |
| failed, only the first attempt counts | `exhausted` |
| attempts used up | `teacher_dependent` when a teacher can reopen, `exhausted` when the module enforces the limit, otherwise `unknown` |
| failed, a teacher has to reopen | `teacher_dependent` |
| failed, limit known, use not known | `unknown` |
| waiting time or later start | `possible_later` with `opens` |
| the module gives no rule | `unknown` |
| otherwise | `possible` |

## Rules

* Current access of a single condition comes from `simulation\condition_evaluator` – the same evaluator for every consumer. Fixes from #66:
  * `group` without id (or id 0) needs at least one group membership ("any group").
  * `grouping` with `activity: true` uses the activity's grouping (`cm_info->groupingid`); without one the result is **unknown**.
  * a grade condition without a grade fails like in core; grade items without an activity (course total, categories, secondary items) are unknown.
  * `completion` with `cm: -1` resolves to the previous activity with completion tracking in course order.
* In the real context core decides current access (`access_now.status` included); when the engine reaches a different definite result, the DTO carries `core.disagreement` and the certainty becomes `uncertain`.
* Future access is a least fixpoint over the lattice `never < unknown < later < pass`, with AND = minimum, OR = maximum. Activities start at `never`; mutual dependencies (cycles) therefore stay `never`.
* Leaves: `date >=` in the future → later (with date); `date <` in the past → never; completion/grade of another activity → that activity's reachability, combined with its recovery (`exhausted` → never, `unknown` → unknown); missing group or grouping → never (membership is fixed for a learner); a deleted or foreign group (`condition.group_deleted`), a deleted grouping (`condition.grouping_deleted`) and a grouping without groups (`condition.grouping_empty`) have their own codes; unsupported condition plugins → unknown. Negated sets are decided now; their future is never only when they consist of group facts, otherwise unknown.
* Time: each result carries the earliest possible start and the earliest deadline (`date <`). When the earliest start is not before a deadline of the same AND, the result is `never` with `condition.timing_deadlock`.
* Contradictions: requirements that all have to be met but exclude each other (at least 75 % and below 50 % of the same grade item, "completed" and "not completed", "passed" and "failed") are `never` with `condition.contradiction`, including those of the section. Alternatives (OR) are not affected.
* Sections gate their activities; delegated sections (subsections) are additionally gated by their subsection activity.

## DTO (version 3)

```json
{
  "version": 3, "cmid": 14, "name": "Quiz 1", "modname": "quiz", "sectionid": 3,
  "access_now": {"visible": true, "accessible": false, "status": "fail", "source": "engine", "restricted": true, "reasons": []},
  "future_access": {"status": "scheduled_and_conditional", "value": "later", "earliest_ts": 1767225600,
                    "blocking_reasons": [{"type": "date", "future": "later", "code": "condition.date_future"}]},
  "completion": {"tracking": "automatic", "state": 0, "disclosed": true, "completed": false, "passed": false, "requires_pass": true},
  "grade": {"has_item": true, "status": "pending", "grade_pct": null, "gradepass_pct": 50.0},
  "recovery": {"status": "possible", "attempts_used": null, "attempts_allowed": 2, "reopen": "none", "grade_method": "highest", "opens": null, "open_task": false, "source": "coursectrlmod_quiz\\adapter"},
  "prerequisites": [{"cmid": 12, "type": "completion", "expected": 1, "status": "fail", "reachable": "pass"}],
  "unlock_impact": {"direct": [15], "indirect": [16, 17], "recommended_unblock_cmid": null},
  "evidence": ["condition.date_future"],
  "certainty": "certain",
  "is_criterion": false
}
```

`future_access.status`: `available_now`, `scheduled`, `conditional`, `scheduled_and_conditional`, `unreachable`, `unknown`.
`grade.status`: `not_graded`, `pending`, `received_passed`, `received_failed`, `received_unknown_pass_status`, `hidden_or_unavailable`.
`recovery.status`: `not_applicable`, `not_needed`, `possible`, `possible_later`, `teacher_dependent`, `exhausted`, `unknown`.

The graph scope (`analysis_scope`): `version`, `scope`, `courseid`, `revision`, `timestamp`, `label`, `profile_count`, `truncated`, `activity_count`. It never contains a user id.

## Learner status (`evidence_graph::status()`, #61)

A view on the node in the vocabulary of the learner contract; nothing is evaluated a second time.

| Question | Fields |
|---|---|
| 1 now | `visible_to_user`, `access_state` (`always_open`, `conditional_open_now`, `locked`, `expired`, `unknown`), `currently_actionable` |
| 2 later | `future_access_state` (null when open now), `blocking_reasons`, `earliest_known_open_ts`, `has_viable_path`, `certainty` |
| 3 reached | `completion_configured`, `completion_state`, `completion_disclosed`, `grade_configured`, `grade_state`, `fulfilled` |
| 4a unlocks | `is_unmet_prerequisite_for`, `unlock_impact_count`, `recommended_unblock_cmid` |
| 4b recovery | `recovery_state`, `remaining_attempts`, `grade_improvable`, `completion_can_still_be_met` |

* An activity the learner may not see has no node and therefore no status, count or mention. `visible_to_user` is the disclosure axis of the contract.
* `currently_actionable` is `yes`, `no` or `unknown`. `unknown` means access is given but the result is not disclosed or the retake rules are not known; it never turns into "no". Activities without any goal, activities waiting for a teacher and those with a later start are `no`.
* `fulfilled`: `yes`, `no`, `partial` (one of completion and pass grade reached), `unknown` (result not disclosed), `not_applicable` (no goal configured, so no tick).
* The filter `still_open` contains `yes` and `unknown`; `still_reachable` contains open now or later on known conditions.

## Capability and privacy review

* The real context is built only for the logged-in learner by the consumer (Learn Tip); nothing is stored.
* Activities the learner cannot see on the course page (`cm_info::is_visible_on_course_page()`) are excluded; a prerequisite on such an activity appears only as `prerequisite.hidden` without id or name.
* Grades hidden from the learner (item or grade hidden, no `moodle/grade:viewhidden`) are reported as `hidden_or_unavailable` with `grade_pct: null`; nothing derived from them is reported either (see Providers). Reasons name the direction of a grade condition, never the grade or the limits, as in core.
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

The simulation page and the deep analysis use the new engine. Learn Tip consumes `real_learner_context` through the learner API (`local_coursectrl_get_my_recommendations`, Local #61). The old classes still pass their own unit tests until removal.

## Tests

* `tests/local/evidence/activity_evidence_graph_service_test.php` – the five questions on real courses: dates, chains and unlock impact, cycles, untracked prerequisites, any-group/explicit groups, groupings (derived, activity grouping with and without grouping), OR/NOT/previous/unsupported, recovery with limited and unlimited attempts, sections, hidden activities, filters, export.
* `tests/local/evidence/core_comparison_test.php` – **core vs. simulation**: a real student's facts read through core and fed to the engine as a hypothetical profile give the same access decision for 20 condition mixes; privacy of the real context.
* `tests/local/evidence/learner_status_test.php` – access states, independent goals, contradictions, broken group references, section groups; **all consumers on one course**: real learner, the same facts as assumption, learner API and simulation page agree for every activity.
* `tests/local/evidence/recovery_facts_test.php` – facts of six modules against the module's own functions; truth table of the assessment.
* `tests/local/provider/provider_test.php` – a hidden pass and a hidden fail give identical answers (learner API and graph) for five ways of hiding and completing, and different ones once published; parity with the gradebook API; user, course and role scope; no writes; course completion from core.
* `tests/local/simulation/condition_evaluator_test.php` – #66 cases (any group with 0/1/2 groups, activity grouping, accessallgroups, NOT any group, previous activity, grade semantics).

## Performance baseline

Measured with `tests/local/evidence/performance_baseline_test.php` (Moodle 4.5, PHP 8.3, PostgreSQL 16, container; set `LOCAL_COURSECTRL_PERF=1` for 500 activities). Courses contain completion chains, dates and group restrictions.

| Activities | Structure load | Graph (one profile) | Deep analysis (3 profiles × 2 learners) |
|---|---|---|---|
| 20 | 0.12 s | 0.002 s | 0.004 s |
| 100 | 0.15 s | 0.003 s | 0.03 s |
| 500 | 0.57 s | 0.04 s | 0.20 s |
