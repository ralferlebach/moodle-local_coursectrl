# Write entry points and their contract (Local #50)

State 2026121000. Every request that changes course data goes through one of two audited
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
| WS `local_coursectrl_preview_bulk_action` (read) | shift dialogs | `validate_context()` | AJAX session key | `local/coursectrl:bulkaction` | `preview_manager` (no write) | keep |
| `checks.php` simulation actions (POST) | checks page | `require_login`, `require_sesskey()` for saving | `require_sesskey()` | `local/coursectrl:simulate` | stores simulation scenarios only, no course data | keep |
| `classes/output/renderer.php::render_preview_page` | none (class `preview_page` missing) | – | – | – | – | removed in session 026 (PHPStan finding of run 48465325262) |

Errors are uniform: a module of another course, an invalid delta, mode, time zone or preview
value refuses the whole request before the batch exists; changes made after the preview fail
the item (`stale_preview`); a running change on the same course answers `course_change_running`.
Repeating a request repeats the change (shifts are relative); the undo is available per batch.

The static contract over all scripts is tested in `tests/manager/audited_actions_test.php`
(any new script that writes directly fails that test).
