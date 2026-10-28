# Changelog

All notable changes to `local_coursectrl` are documented here.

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
