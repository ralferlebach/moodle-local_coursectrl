<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Roll back a previously executed batch.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

// Globals set up by config.php, declared for static analysis.
global $USER;

require_sesskey();

$courseid = required_param('courseid', PARAM_INT);
$batchid = required_param('batchid', PARAM_INT);

$resolved = \local_coursectrl\local\page\course_context_resolver::resolve($courseid);
if (!$resolved) {
    throw new \moodle_exception('error_no_course', 'local_coursectrl');
}
$course  = $resolved['course'];
$context = $resolved['context'];
require_login($course);
require_capability('local/coursectrl:rollback', $context);

$manager = new \local_coursectrl\manager\rollback_manager();
$result = $manager->rollback_batch($courseid, $batchid, (int) $USER->id);

// Redirect to history and highlight the rolled-back batch.
$redirecturl = new moodle_url('/local/coursectrl/history.php', [
    'courseid'  => $courseid,
    'highlight' => $batchid,
]);
if (!empty($result['success'])) {
    // Restored, but calendar events still wait for a retry: say so instead of a plain success (#53).
    $pending = (int) ($result['calendarpending'] ?? 0);
    redirect(
        $redirecturl,
        get_string('rollback_success', 'local_coursectrl')
            . ($pending > 0 ? ' ' . get_string('shift_warn_calendar', 'local_coursectrl', $pending) : ''),
        null,
        $pending > 0 ? \core\output\notification::NOTIFY_WARNING : \core\output\notification::NOTIFY_SUCCESS
    );
}

if (($result['error'] ?? '') === 'changed_since_batch') {
    // Fail closed: the course changed after the batch; nothing was restored.
    $message = get_string('rollback_changed_since_batch', 'local_coursectrl', (int) $result['failed']);
} else if (($result['error'] ?? '') === 'snapshot_unverifiable') {
    // Fail closed: the batch has no recorded post-batch state, so later changes cannot be ruled out.
    $message = get_string('rollback_snapshot_unverifiable', 'local_coursectrl', (int) $result['failed']);
} else if (($result['error'] ?? '') === 'course_change_running') {
    // Another change or undo runs on this course right now; nothing was done.
    $message = get_string('course_change_running', 'local_coursectrl');
} else if (($result['error'] ?? '') === \local_coursectrl\local\access\edit_rights::CODE) {
    // Fail closed: Moodle does not let this user edit one of the activities.
    $message = get_string('rollback_no_permission', 'local_coursectrl');
} else if (($result['error'] ?? '') === 'rollback_incomplete') {
    // All-or-nothing: nothing was changed, the batch can be retried.
    $message = get_string('rollback_incomplete', 'local_coursectrl', (int) $result['failed']);
} else {
    $message = get_string('rollback_failed', 'local_coursectrl');
    if (!empty($result['error'])) {
        $message .= ': ' . s($result['error']);
    }
}
redirect($redirecturl, $message, null, \core\output\notification::NOTIFY_ERROR);
