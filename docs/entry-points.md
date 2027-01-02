# Write entry points and their contract (Local #50)

State 2027010200. Every request that changes course data goes through one of two audited
services. Both bind the request to the course, take the course lock, write a batch row with
items (and snapshots where an undo is possible), fire `batch_created` and `batch_executed`,
and report each item as success, unchanged, skipped or error.

| Service | Writes | Undo |
|---|---|---|
| `manager\batch_manager::execute()` | `shift_dates`, `unset_dates` (adapters and course-module dates), `unhide_cms` (checks page fix) | `manager\rollback_manager::rollback_batch()` from snapshots, refused when the data changed since |
| `manager\textreview_manager::apply_changes()` | dates written in texts (`apply_text_changes`) | none automatic; each item stores the text before and after |

After a batch the service itself rebuilds the course cache, purges cached text hits and refreshes
calendar events (failures are recorded and retried, see `local\calendar\calendar_refresh`).

## Entry points

| Entry point | Consumers | Login / course binding | CSRF | Capability | Service | Decision |
|---|---|---|---|---|---|---|
| `shift.php` (POST) | timeline dialog, manage page, timeline delete dialog (`unset_dates`) | `require_login($course)` after `course_context_resolver::resolve()` | `require_sesskey()` | `local/coursectrl:bulkaction` | `batch_manager` | keep |
| `fix_action.php` (POST) | checks page fix buttons (`unhide_cm`) | same | `require_sesskey()` | `local/coursectrl:bulkaction` | `batch_manager` (`unhide_cms`); was a direct `set_coursemodule_visible()` without audit or undo | keep, migrated |
| `rollback.php` (POST) | history page | same | `require_sesskey()` | `local/coursectrl:rollback` | `rollback_manager` | keep |
| `execute.php` (POST) | none since the preview page was removed | same | `require_sesskey()` | `local/coursectrl:bulkaction` | `batch_manager` | deprecated in 2026121000 (developer debugging notice), removal in 1.6 |
| WS `local_coursectrl_execute_bulk_action` (write) | external clients | `validate_context()` | Moodle web service token or AJAX session key | `local/coursectrl:bulkaction` | `batch_manager` | keep |
| WS `local_coursectrl_apply_text_changes` (write) | timeline text review | `validate_context()`, foreign hits refused before the batch exists | AJAX session key | `local/coursectrl:bulkaction` | `textreview_manager` | keep, now audited |
| WS `local_coursectrl_preview_bulk_action` (read) | shift dialogs | `validate_context()` | AJAX session key | `local/coursectrl:view` | `preview_manager` (no write) | keep |
| `checks.php?tab=risks&run=1` (link of the page) | checks page, dashboard | `require_login($course)` | session key in the address; without it the last findings are shown | `local/coursectrl:view` | replaces the stored findings of the course, no course data | keep |
| `checks.php` simulation actions (POST) | checks page | `require_login`, `require_sesskey()` for saving | `require_sesskey()` | `local/coursectrl:simulate` | stores simulation scenarios only, no course data | keep |
| `classes/output/renderer.php::render_preview_page` | none (class `preview_page` missing) | – | – | – | – | removed in session 026 (PHPStan finding of run 48465325262) |

## Permissions of core

The capabilities of this plugin open its tools in a course. They never replace the permission of core for the object
that is changed. `local\access\edit_rights` asks for it in every writing service, for the user who sends the request;
core answers "no" for every object in a frozen context.

| Change | Permission of core | When it is missing |
|---|---|---|
| Shift or remove dates of an activity | `moodle/course:manageactivities` in the activity | this activity stays unchanged (`no_permission`), the others are changed; refused when none is left |
| Show an activity | `moodle/course:activityvisibility` in the activity | the whole request is refused |
| Dates in the text of an activity | `moodle/course:manageactivities` in the activity | this text stays unchanged (`no_permission`) |
| Dates in the summary of a section | `moodle/course:update` | same |
| Dates in the summary of the course | `moodle/course:update` and `moodle/course:changesummary` | same |
| Undo | as for the change, for every activity of the batch | the whole undo is refused |

The preview resolves the same plan and names the same activities.

## Validation, partial results and repetition

Preview and execution of a date shift resolve the same `local\shift\change_plan`: the exact list of
(course module, field, old, new). The execution resolves it under the course lock, before a batch
row or event exists.

| Case | Result |
|---|---|
| Malformed or ambiguous JSON (also a repeated key), empty or malformed target list | refused: `invalid_payload`, `invalid_targets`, `invalid_expected` |
| Invalid delta, calendar days, mode or time zone | refused: `invalid_delta`, `invalid_shiftmode`, `invalid_timezone` |
| Course module of another course | refused: `invalidcmid` |
| Unknown source or field, a date that does not exist, a field list a selected activity does not know | refused: `error_nothing_executable` with the codes |
| Any date changed, added or removed since the confirmed preview | refused as a whole: `stale_preview` |
| Another change is running on the course | refused: `course_change_running` |
| The resulting dates of an activity would be out of range or in the wrong order | this activity stays completely unchanged (error item), the others are shifted; refused when none is left |
| Module without any date | skipped item |
| Moodle does not let the user edit an activity | this activity stays completely unchanged (error item `no_permission`), the others are shifted; refused when none is left: `error_no_permission` |

"Refused" means: no changed date, batch, item, snapshot, event or task.

Repeating a request: a request with a `requestkey` (the plugin's forms send one; web service clients
may put 16 to 64 letters or digits into the payload) is carried out once; the same request within a
day returns the batch of the first one. A request with the preview values (`expected`) cannot be
executed twice either, because the values have changed. Only a request with neither repeats a
relative shift. Removing dates, showing modules and the undo have no further effect when repeated.

Calendar mode: `calendardays` holds the days, the rest of `delta` is added afterwards as elapsed
time, so "+1 day -1 hour" differs from "+23 hours" across a clock change. Batches stored without
`calendardays` were shifted by the whole days contained in the delta; batches without a mode (up to
2026052600) by elapsed time. The history shows the mode a batch was executed with; stored batches
are never reinterpreted.

The static contract over all scripts is tested in `tests/manager/audited_actions_test.php`
(any new script that writes directly fails that test).
