# Changelog

All notable changes to `local_coursectrl` are documented here.

## [1.3.0] – Evidence graph, learner services, CI without pins

### Added
- Two optional sources for the learning state in tips, off by default: own answers in quizzes (for example
  STACK) and results of adaptive tests of CATQuiz, assigned to activities by tags, with their uncertainty
  (Learn Tip #5, `docs/learner-services.md`). New setting for the threshold of CATQuiz.
- Stories with a real screen reader (Orca) in `tests/screenreader`, a workflow for NVDA on Windows (#49, #64).
- Tests that carry out the suggestions of the deep analysis on a realistic course (#71).
- `SECURITY.md`, `CONTRIBUTING.md` (#77).
- Every change and every undo shows its effect: what became reachable or unreachable, findings,
  deadlines and calendar entries, separated into caused by this action, consequence and foreign change
  (`impact.php`, JSON export, `docs/change-impact.md`, #57).
- Back and course buttons on every page; name, magnifier and cog with the same targets on all pages,
  through one template (`docs/navigation.md`, #54, #64).
- Learners can set reminders for their own deadlines and take them into their calendar as a file or a
  revocable subscription; page "My study times and reminders" (#60). New tables, scheduled task
  `send_reminders`, message provider `deadline_reminder`.
- Institutional calendar: day types, region, sources and the question "is the institution free?" with
  "unknown" as an answer (#59). New settings for free day types and time zone.
- Learner API version 2: status of every activity (#61), up to two reasons, ranking signals, suggested
  day, goals from competencies, badges as milestones, interface for signals of other plugins (#58).

### Security
- What Moodle does not let a user edit stays unchanged in CourseCtrl as well. Shifting and removing dates, showing
  activities, changing dates in texts and the undo ask for the permission of core for the object itself, in addition to
  the permission of this plugin. Before, a teacher could change dates of a frozen activity, or of one whose editing was
  forbidden, and show an activity without the permission to do so. Preview and history name what was left out.
- A new deep analysis needs the session key. Before, a link on another site could start one.
- The calendar subscription of an account that may no longer sign in ("No login") is closed.
- The limit of five calendar subscriptions also holds when several devices ask at the same moment.
- Deleting a course also deletes its history, snapshots, findings and detected texts; the last enrolment of a learner
  also takes the choices for the day and the goal along.

### Fixed
- The choice to show past dates in the timeline is part of the data export and is deleted with the other data of a user.
- The dashboard shows all problems of the consistency check with the same numbers and words. Before, it dropped
  several kinds, among them errors such as a deadline after the end of the course (#80).
- Names with "&", "<" or ">" appear as typed. Learn Tip, the learner page, reminders, calendar entries and several teacher
  pages showed `&amp;` instead, because the name was escaped twice.
- The preview of a shift, the inventory, the review of dates in texts and the learner recommendations no longer fail when a
  name contains markup. The shift dialog showed only "An error occurred" in that case.

### Changed
- CI: the checks have the names the active rule for `main` asks for: "CI complete", "npm audit", "Static rules" and "Workflow
  lint"; "CodeQL" comes from GitHub. Only the full run is called "CI complete", the short one "CI complete (dev)". A new check
  in the CI compares the rule with the jobs and is red when a name is missing or its job could be skipped.
- The sources for the learning state read all quizzes, or all main scales, at once: the number of queries does not
  depend on how many there are any more. The same holds for the links of activities (Learn Tip #5).
- Found while walking through all pages by hand (#54): a suggestion of the consistency check showed a placeholder
  instead of the name; the history showed states in English only and fields with their technical names; the main
  table of the simulation has the magnifier and the cog, too; after a shift the dialog is titled as the result and
  keeps the focus; a checkbox no longer touches the button next to it; numbers read correctly for one and many;
  controls that are only an icon have a name for screen readers.
- A reminder Moodle did not take, for example because notifications are switched off, is shown as "could not be
  sent" after three tries; before, the page said "sent" (#60, Learn Tip #10).
- CI: the coverage report for Coveralls names files as in the repository; before, the paths of the Moodle tree in the
  CI were sent, so no source could be shown. The rule for `main` also asks for a branch that contains the current `main`.
- CI: all jobs of a run use the same commits of the sibling plugins, and
  `.github/ruleset-main.json` is a rule for `main` that the owner can import.
- CI: every PHPUnit suite runs with its own configuration and its tests are counted from the JUnit report; a
  missing, empty or foreign suite fails the job. The suites of the assignment and quiz adapters had been
  named but not run (#45). Upgrade from `main`, schema check and deliberate defects
  that must turn red are part of the run; browser stories always upload screenshots, axe reports and a trace.
  Described in `docs/ci.md`.
- A locked grade can no longer be improved by another attempt: recovery names the teacher instead of a retry.
  Whether learners see the grade still depends only on its being hidden (#47).
- Days, hours and minutes of a shift stand side by side again.
- README and changelog name the release only; the build number stands in `version.php` alone, so raising it no
  longer fails the README test.
- CI: notices and deprecations in the PHPUnit summary fail the job; Moodle 5.2 and later no longer turn
  them into failures themselves.
- All dialogs share one behaviour: named, focus inside, Escape, focus back (`amd/src/dialog.js`, #49).
- The compatibility styles for Bootstrap 4 (Moodle 4.5) now reach all pages; they were bound to a body
  class these pages did not have.
- The calendars use the days of the viewer's time zone, like the lists next to them; days with dates are
  links and usable with the keyboard.
- Timeline: a long activity name is shortened, its icons stay.
- Warnings of the dashboard link the name to the place in the course; no link leads to "#" any more.
- CI: third-party test modules (questionnaire, studentquiz, choicegroup, capquiz) stay at exact,
  checked commits per Moodle release (supply-chain contract #77); `mod_capquiz` has no release for
  Moodle 5.0 and is not installed there.
- CI: siblings come from `development`, `main` only when `development` does not exist; any other fetch
  error fails the job. The family version lockstep check of the release profile is removed.
- The subplugin contract test declares that gap in `tests/fixtures/subplugin_manifest.json`
  (`module_missing_on`): the module must be absent exactly there and is required everywhere else.

- Preview and execution of a date shift share one resolved plan (`change_plan`). The preview of whole
  activities now also lists "expect completed on" and availability dates, which were shifted without
  being shown (#42).
- A request with an unknown field or source, malformed targets or values changed since the preview is
  refused as a whole and leaves no trace. Malformed targets or invalid ids can no longer widen a
  request to all dates or the whole course (#42, #43).
- Calendar mode keeps mixed input apart: days first, then hours and minutes (#44).
- A repeated request returns the batch of the first one (`requestkey`, #50).
- Calendar retries are bound to the course, limited to ten attempts and end as recovered or given up;
  several field groups of one module type are all refreshed (#53).
- Learner data comes from read-only grade, completion and availability providers (#51). A hidden grade
  can no longer be inferred from outcome, completion, ranking or reasons (#47); the learner API reports
  such a completion as `unknown` and adds core's own course completion (#46).
- One grade item model: activities graded through a later item (whole-forum grading) and scales are
  recognised, and passing is decided by the absolute grade as in core (#47).
- Simulation: groupings are shown as derived from the groups and can no longer be ticked; one rule for
  simulation, stored scenarios, deep analysis and graph (#63). Access that cannot be decided is shown as
  "not determinable" instead of "No" (#66).
- Deep analysis: profiles are named by their groups, "no groups" is translated, and the finding "course
  completion not determinable" has its missing label (#39, #46).
- k6 baseline: 500 activities, a student next to the teacher, content checks for every answer and a
  probe for DB reads and RAM of the web services (#52).
- Retry rules come from one batched contract of the module adapters and follow overrides, extensions,
  locks, team submissions, waiting times and closing dates as the module itself applies them; SCORM, H5P
  and workshop are covered. "Possible later" and "only a teacher can reopen" are separate states (#61, #70).
- Evidence graph version 3: learner status in the vocabulary of #61, contradicting requirements and
  deleted or empty groups have their own cause (#61, #65, #70, #71).
- Deep analysis: group restrictions of sections yield profiles; before, their activities could be reported
  as unreachable. References to deleted groups are reported again (#65).
- Names of activities and sections lead to their place in the course on every page, the magnifier to the
  activity and the cog to its settings; links the viewer cannot use are left out, and none is invented (#64).
- Calendar provider "Moodle calendar": personal events are no longer read (they were shown to everybody).
  Holidays of other federal states no longer count for the institution (#59).
- The privacy export contains the preferences of users without other data.
- Simulation: a scenario with repeated JSON keys is refused (#67).
- Reading the course completion model no longer creates a missing course grade item (#46, #51).

### Fixed
- The scheduled task that fills the calendar cache failed when it ran in a process of its own, because the curl
  class of Moodle was not loaded; the calendar then stayed "unknown" (Dates #9).

### Removed
- `classes/local/analysis/completion_reachability_checker.php` (replaced by the completion model in
  2026121000; listed in `db/removed_files.txt`).

## [1.4.2] – Consolidated CI and re-audit corrections (2026120902)

### Fixed
- Batch execution and rollback hold one lock per course; concurrent undo or a new batch on the same
  course is refused with "course_change_running" instead of interleaving (#41).
- Snapshots without a recorded after-state are no longer restored blindly ("snapshot_unverifiable", #41).
- Calendar providers report HTTP, timeout and JSON failures as typed failures with component, error
  class and period; no URL query, secret or raw body in diagnostics (#76).
- The dashboard builds the dependency index and the date collector inside the stage guards (#73).

### Added
- Real concurrency check `tools/concurrency/rollback_race.php` (development tooling, #41).
- Regression tests: invalid deltas through the AJAX entry point (#43), hard-coded UI text scan (#39).

### Changed
- One canonical CI workflow (`ci.yml`, profiles dev/full) replaces the dev, main and Playwright
  copies; exact sibling and third-party commits, dependency check before tests, pipefail in every
  step, actions pinned by commit (#72, #77). `RELEASE-MANIFEST.json` removed.

## [1.4.1] – Re-audit follow-up (2026120901)

### Fixed
- Rollback refuses with `changed_since_batch` when a date the batch wrote was changed afterwards;
  every snapshot now records the state the batch left behind, and the check runs for all
  snapshots before the first write. Batches executed before this release carry no such record
  and are restored as before (#41).
- The dashboard builds each section (problems, upcoming dates, dates in texts, calendar,
  inventory) in isolation: a failing section is shown empty with a notice instead of breaking
  the page; missing activity types or calendars are named. Login, permission, course and write
  errors are not hidden as empty sections. Diagnostics carry stage, error class and code only
  (#73).
- Text scan states unscanned / empty / hits / stale / failed. Only unscanned or changed courses
  are scanned in the background, a failed scan is retried after ten minutes at the earliest, one
  scan per course runs at a time, a failing scan keeps the previous hits (transaction) and the
  dashboard says so instead of showing "no dates". `local_coursectrl_get_text_hits` returns
  `scanstatus` (ok, failed, busy, cached, not_scanned) and `scanstate` (#74).
- The calendar shows at most 24 months around today; the lookahead setting is a choice of 1-24
  months; holiday look-ups cover only the shown months and never more than 60 months (#75).
- Failing calendar providers and activity adapters are reported with component, error class
  and period, without messages, URLs or paths, and exposed to the dashboard instead of being
  skipped silently; disabled providers make no network attempt (#76).

### Changed
- CI: sibling plugins come from the pinned family state in `.github/coursectrl-family.json`;
  PHP 8.1 is no longer part of the matrix; MariaDB service without `mysqladmin`; actionlint,
  npm audit, PHPStan report, Coveralls upload, CodeQL and Scorecard workflows added.

## [1.4.0] – Re-audit fixes and learner service (2026102100)

### Added
- Read-only learner service `local_coursectrl_get_my_recommendations` with capability
  `local/coursectrl:viewownrecommendations`: own progress, next step and alternative (#61, #58).
- Outcome per activity (succeeded, failed_recoverable, failed_final, pass_unknown, open) in the
  evidence DTO (version 2).
- One URL contract for activities and sections (position, view, settings) used by the simulation,
  the deep analysis actions and CourseCtrl Dates (#64, #54).
- Findings carry their source (rule check / evidence graph) and a stable finding id; the report
  shows "Found by".
- `README.md` release line is a tested release gate.

### Changed
- Rollback is all-or-nothing and fail-closed: adapter results follow a binding contract, every
  snapshot is bound to course, module, cmid and instance and read back; any failure leaves course
  and batch unchanged (#41).
- Preview and execution share one validated shift plan with the same field selection; deltas are
  integer seconds within ten years; resulting dates stay within 1970–2100 and must not invert
  open/close pairs; dates changed after the preview are refused (#42, #43).
- Whole days shift as local calendar days across daylight saving changes (#44).
- "Still open" means visible, accessible now and not yet succeeded; a grade alone or a completion
  below the pass grade is not success (#61).
- Group profiles keep every grouping membership and cover learners in several groups (#65).
- Static and evidence-graph findings for the same problem are merged into one card (#70, #71).
- Learner attempts are read in one query per module type (quiz, assignment, lesson; adapters
  1.2.0); conditions on secondary grade items and the course total stay "unknown" (#47).

### Fixed
- Hidden grades could be inferred from passed, recovery, outcome or filters of the learner DTO.
- Calendar events ("expected completion" and module events) were not updated after shifts and
  rollbacks (#53).
- A failed batch stayed "pending" because the transaction rollback re-threw before the status update.
- The feedback adapter had no field map, so shifting feedback activities failed.
- Next-step links in the simulation had an empty target.

## [1.3.0] – Simulation scenarios, evidence graph and deep analysis (2026101800)

### Added
- Shared evidence and access graph `local\evidence` (#70): access now, future access,
  completion, grade, recovery, prerequisites and unlock impact per activity; real learner
  context (core data only) and hypothetical profiles; four-valued fixpoint with cycles and
  timing deadlocks; recovery providers for quiz, assignment and lesson.
- Versioned, course-bound simulation scenarios in the session store with post/redirect/get,
  token URLs, JSON download, reset and conversion of old links (#69).
- Shared state model for completion/passed/grade in PHP and JavaScript with golden vectors (#68).
- Deep analysis on the evidence graph (#71): status (confirmed, conditional, unknown,
  not applicable), case classes, causes, five questions, actions by kind, witness scenarios,
  coverage line, filters and JSON export.
- Playwright user stories, documentation in `docs/evidence-graph.md`, `docs/deep-analysis.md`,
  `docs/simulation-scenarios.md`.

### Changed
- One canonical input per activity in the simulation form; quick-edit controls are proxies (#67).
- Any-group conditions need a group membership; activity groupings need a configured grouping;
  groupings derive from groups (#66).
- No probabilities in findings; the prioritizer scores by status.
- CI replaced by the plugin template pipelines; no time-based runs.
- PHPUnit metadata as attributes (#56).
- `visibility_simulator`, `next_step_engine` and `simulation_state_normalizer` deprecated.

### Fixed
- Section availability was never applied in the simulation page (undefined `$snapshot`).
- Unchecking "passed" with a leftover passing grade no longer re-checks it on the server (#68).
- Browser form restoration on back/forward no longer overrides the scenario of the URL.
- Secondary and status badges kept their contrast only on Bootstrap 4; all badges now use the
  plugin's `cc-badge-*` classes (axe colour contrast on Moodle 5.3).
