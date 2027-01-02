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
 * Shift / unset action handler for the timeline page.
 *
 * Receives a POST from the shift or delete dialog and dispatches
 * through batch_manager::execute() with the appropriate action.
 * When the user preference 'local_coursectrl_immediateapply' is set,
 * successful executions redirect directly back to the timeline.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

// Globals set up by config.php, declared for static analysis.
global $OUTPUT, $PAGE, $USER;

require_sesskey();

$courseid   = required_param('courseid', PARAM_INT);
$actiontype = required_param('action_type', PARAM_ALPHANUMEXT);
$cmidsraw   = optional_param('cmids', '', PARAM_TEXT);
$followdeps = optional_param('followdeps', 0, PARAM_INT);
// Raw strings: PARAM_INT would silently turn "1.5" or "1e2" into another number (#43).
$deltadays  = (string) optional_param('delta_days', '', PARAM_RAW);
$deltahours   = (string) optional_param('delta_hours', '', PARAM_RAW);
$deltaminutes = (string) optional_param('delta_minutes', '', PARAM_RAW);
$fieldsraw   = optional_param('fields', '', PARAM_TEXT);
// Raw JSON: cleaning could turn malformed targets into other valid ones; parsed strictly below (#42).
$targetsraw  = optional_param('targets', '', PARAM_RAW);
$scantext   = optional_param('scan_text', 0, PARAM_INT);
$expectedraw = optional_param('expected', '', PARAM_RAW);
// Shift mode and time zone as pinned by the preview (#44); absent = documented defaults.
$shiftmode  = optional_param('shiftmode', \local_coursectrl\local\shift\shift_plan::DEFAULT_MODE, PARAM_RAW);
$shifttz    = optional_param('timezone', '', PARAM_RAW);
// Sent again unchanged when the browser repeats the request: the first batch is returned (#50).
$requestkey = optional_param('requestkey', '', PARAM_RAW);
$formatjson = optional_param('format', '', PARAM_ALPHA) === 'json';

$resolved = \local_coursectrl\local\page\course_context_resolver::resolve($courseid);
if (!$resolved) {
    throw new \moodle_exception('error_no_course', 'local_coursectrl');
}
$course  = $resolved['course'];
$context = $resolved['context'];
require_login($course);
require_capability('local/coursectrl:bulkaction', $context);

$PAGE->set_course($course);
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/coursectrl/shift.php', ['courseid' => $courseid]));
$PAGE->set_title(
    format_string($course->fullname) . ' - ' .
    get_string('pluginname', 'local_coursectrl') . ' - ' .
    get_string('result_title', 'local_coursectrl')
);
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');
$PAGE->set_pagetype('course-view-' . $course->format);
// The page type belongs to the course so that its blocks appear; the styles of the plugin need their own scope.
$PAGE->add_body_class('path-local-coursectrl');

$PAGE->navbar->add(
    get_string('pluginname', 'local_coursectrl'),
    new moodle_url('/local/coursectrl/index.php', ['courseid' => $courseid])
);
$PAGE->navbar->add(
    get_string('timeline_title', 'local_coursectrl'),
    new moodle_url('/local/coursectrl/timeline.php', ['courseid' => $courseid])
);
$PAGE->navbar->add(get_string('result_title', 'local_coursectrl'));

// Validate cmids format before processing.
if ($cmidsraw !== '' && !preg_match('/^[0-9]+(,[0-9]+)*$/', $cmidsraw)) {
    throw new \invalid_parameter_exception('Invalid cmids format.');
}
$cmids = array_values(array_unique(array_filter(
    array_map('intval', array_filter(explode(',', $cmidsraw))),
    fn($id) => $id > 0
)));
if (count($cmids) > 500) {
    throw new \invalid_parameter_exception('Too many cmids in request.');
}


$timelineurl = new moodle_url('/local/coursectrl/timeline.php', ['courseid' => $courseid]);

// Build the payload first so that the followdeps BFS below can safely read
// $payload['targets'] and extend it with entries from expanded CMIDs.
$payload = [];
if ($actiontype === 'shift_dates') {
    $delta = \local_coursectrl\local\shift\shift_plan::parse_delta_parts($deltadays, $deltahours, $deltaminutes);
    if ($delta === null) {
        throw new \invalid_parameter_exception(get_string('invalid_delta', 'local_coursectrl'));
    }
    $payload['delta'] = $delta;
    $payload['shiftmode'] = (string) $shiftmode;
    if ($shifttz !== '') {
        $payload['timezone'] = (string) $shifttz;
    }
    if ($shiftmode === \local_coursectrl\local\shift\shift_plan::MODE_CALENDAR) {
        // Days first, then hours and minutes: "+1 day -1 hour" is not "+23 hours" (#44, E9).
        $payload['calendardays'] = $deltadays === '' ? 0 : (int) $deltadays;
    }
    try {
        \local_coursectrl\local\shift\shift_plan::for_request($payload);
    } catch (\moodle_exception $e) {
        throw new \invalid_parameter_exception(get_string($e->errorcode, 'local_coursectrl'));
    }
    // Parse structured targets and derive the initial cmid list from them.
    // The timeline form without a selection sends "[]": nothing to do, not "every date".
    $notargets = trim($targetsraw) === '[]';
    $initialtargets = $notargets ? [] : \local_coursectrl\local\dto\shift_target::from_json_array($targetsraw);
    if (!empty($initialtargets)) {
        $cmids = array_values(
            array_unique(array_map(function ($t) {
                return $t->get_cmid();
            }, $initialtargets))
        );
        $payload['targets'] = array_map(function ($t) {
            return $t->to_array();
        }, $initialtargets);
    }
    // Values the preview showed: the adapters refuse to write over dates changed since (#42).
    if ($expectedraw !== '') {
        $payload['expected'] = \local_coursectrl\local\strict_json::decode_array($expectedraw);
        if ($payload['expected'] === null) {
            throw new \moodle_exception('invalid_expected', 'local_coursectrl');
        }
    }
    $nothingtodo = $notargets || empty($cmids) || $payload['delta'] === 0;
} else if ($actiontype === 'unset_dates') {
    $fields = array_filter(array_map('trim', explode(',', $fieldsraw)));
    $payload['fields'] = array_values($fields);
    $nothingtodo = empty($cmids) || empty($payload['fields']);
} else {
    throw new moodle_exception('invalidaction', 'local_coursectrl');
}

// Expand with dependents if followdeps is set.
// $payload is now fully initialised, so $payload['targets'] can be extended safely.
if ($followdeps && !empty($cmids)) {
    $service = new \local_coursectrl\local\inventory\inventory_service();
    $snapshot = $service->build_for_course($courseid);
    $depindex = new \local_coursectrl\local\analysis\dependency_index($snapshot->cms);
    $datacollector = new \local_coursectrl\local\analysis\date_collector();

    $expanded = array_fill_keys($cmids, true);
    $queue = $cmids;
    while (!empty($queue)) {
        $current = array_shift($queue);
        foreach ($depindex->get_dependents($current) as $dep) {
            if (!isset($expanded[$dep])) {
                $expanded[$dep] = true;
                $queue[] = $dep;
            }
        }
    }
    $expandedcmids = array_diff(array_keys($expanded), $cmids);
    $cmids = array_keys($expanded);
    // Append date entries of expanded cmids as targets when operating in target mode.
    if (!empty($payload['targets']) && !empty($expandedcmids)) {
        $expentries = $datacollector->collect(
            array_intersect_key($snapshot->cms, array_flip($expandedcmids))
        );
        foreach ($expentries as $entry) {
            $payload['targets'][] = [
                'cmid'      => (int) $entry['cmid'],
                'source'    => (string) $entry['source'],
                'field'     => (string) $entry['field'],
                'timestamp' => (int) $entry['timestamp'],
            ];
        }
    }
}


if ($nothingtodo) {
    if ($formatjson) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'nothing_to_do']);
        exit;
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('result_title', 'local_coursectrl'), 2);
    echo $OUTPUT->notification(
        get_string('shift_no_change', 'local_coursectrl'),
        \core\output\notification::NOTIFY_WARNING
    );
    echo $OUTPUT->continue_button($timelineurl);
    echo $OUTPUT->footer();
    exit;
}

// All cmids — including those without a registered adapter — are passed to
// batch_manager. The manager routes adapter-capable CMs through their adapter
// (for module-specific fields) and shifts CM-level fields (completionexpected,
// availability dates) for ALL cmids at system level, regardless of adapter.

if ($requestkey !== '') {
    $payload['requestkey'] = $requestkey;
}
$manager = new \local_coursectrl\manager\batch_manager();
try {
    $batchid = $manager->execute($courseid, $actiontype, $payload, $cmids, (int) $USER->id);
} catch (\moodle_exception $e) {
    if (!$formatjson) {
        throw $e;
    }
    // The dialog shows why the request was refused; nothing was written (#42, #43).
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    exit;
}

// Course cache and text hits are refreshed by the batch service itself (#50).

$batch = new \local_coursectrl\local\persistent\batch($batchid);
// Calendar refreshes that failed after the committed writes; they are retried by a task (#53).
$calendarpending = 0;
foreach (\local_coursectrl\local\calendar\calendar_refresh::recorded($batch) as $sideeffect) {
    if (($sideeffect['state'] ?? '') !== \local_coursectrl\local\calendar\calendar_refresh::STATE_RECOVERED) {
        $calendarpending += count($sideeffect['cmids'] ?? []);
    }
}
$items = \local_coursectrl\local\persistent\batch_item::get_records(['batchid' => $batchid]);

$summary = ['total' => count($items), 'success' => 0, 'fieldcount' => 0, 'noop' => 0, 'skipped' => 0, 'error' => 0];
$errorcodes = [];
foreach ($items as $item) {
    $status = $item->get('status');
    $resultraw = $item->get('resultjson');
    $result = $resultraw ? json_decode($resultraw, true) : [];
    if (!empty($result['code'])) {
        $errorcodes[(string) $result['code']] = true;
    }
    // Distinguish noop (stored as STATUS_SUCCESS but changed=[]) from real changes.
    $changed = $result['changed'] ?? null;
    if ($status === \local_coursectrl\local\persistent\batch_item::STATUS_SUCCESS) {
        if (is_array($changed) && count($changed) === 0) {
            $summary['noop']++;
        } else {
            $summary['success']++;
            // Count individual fields changed for accurate UI messaging.
            $summary['fieldcount'] += is_array($changed) ? count($changed) : 1;
        }
    } else if ($status === \local_coursectrl\local\persistent\batch_item::STATUS_SKIPPED) {
        $summary['skipped']++;
    } else if ($status === \local_coursectrl\local\persistent\batch_item::STATUS_ERROR) {
        $summary['error']++;
    }
}

// JSON response path (AJAX calls from timeline.js).
// Returns shift result only — the caller handles scanning and text review.
if ($formatjson) {
    // Run a post-shift temporal conflict check so the caller can surface
    // any ordering violations that the shift may have introduced.
    $shiftconflicts = [];
    if ($summary['success'] > 0) {
        $snapshot = (new \local_coursectrl\local\inventory\inventory_service())->build_for_course($courseid);
        $datecollector = new \local_coursectrl\local\analysis\date_collector();
        $datesbycm = $datecollector->collect_grouped_by_cm($snapshot->cms);
        $detector = new \local_coursectrl\local\analysis\temporal_conflict_detector();
        $allconflicts = $detector->detect($snapshot->cms, $datesbycm);
        foreach ($cmids as $checkcmid) {
            if (!empty($allconflicts[(int)$checkcmid])) {
                foreach ($allconflicts[(int)$checkcmid] as $conflict) {
                    $shiftconflicts[] = [
                        'cmid' => (int)$checkcmid,
                        'field_early' => $conflict['field_early'],
                        'field_late' => $conflict['field_late'],
                    ];
                }
            }
        }
    }

    $errormessage = '';
    foreach (['stale_preview', 'no_permission', 'date_order_violation', 'date_out_of_range', 'write_failed'] as $code) {
        if (isset($errorcodes[$code])) {
            $errormessage = get_string('shift_error_' . $code, 'local_coursectrl');
            break;
        }
    }
    header('Content-Type: application/json');
    echo json_encode([
        'success' => $summary['error'] === 0,
        'error'   => $errormessage,
        'batchid' => $batchid,
        'summary' => $summary,
        'conflicts' => $shiftconflicts,
        'calendarpending' => $calendarpending,
        'warning' => $calendarpending > 0 ? get_string('shift_warn_calendar', 'local_coursectrl', $calendarpending) : '',
    ]);
    exit;
}

// Immediate-apply flow: if the user's preference is set and there were no
// errors, redirect silently back to the timeline with a success message.
$immediateapply = (bool) get_user_preferences('local_coursectrl_immediateapply', 0);

// If scan_text is requested (and shift succeeded), run text analysis and
// redirect to the Textprüfung tab so the user can review text date references.
if (
    $scantext
    && $actiontype === 'shift_dates'
    && $summary['error'] === 0
    && $batch->get('status') === 'executed'
) {
    $textmanager = new \local_coursectrl\manager\textreview_manager();
    try {
        $textmanager->scan_course($courseid);
    } catch (\Throwable $e) {
        // The dates are already shifted; a failing text scan must not hide that result.
        debugging('local_coursectrl text scan after shift failed: ' . get_class($e), DEBUG_DEVELOPER);
        \core\notification::warning(get_string('shift_lbl_scan_failed', 'local_coursectrl'));
    }

    // Build list of collision warnings from error/skipped batch items.
    $collisionnotices = [];
    foreach ($items as $item) {
        if ($item->get('status') === \local_coursectrl\local\persistent\batch_item::STATUS_ERROR) {
            $resultraw = $item->get('resultjson');
            $result = $resultraw ? json_decode($resultraw, true) : [];
            $collisionnotices[] = $result['message'] ?? get_string('shift_collision_generic', 'local_coursectrl');
        }
    }
    // Store collision notices in Moodle's session object so timeline_page can read them.
    // Using $SESSION (Moodle's global session stdClass) rather than $_SESSION directly,
    // because Moodle may use non-PHP-native session backends (Redis, memcached, etc.).
    if (!empty($collisionnotices)) {
        global $SESSION;
        $sessionprop = 'coursectrl_collisions_' . $batchid;
        $SESSION->$sessionprop = json_encode($collisionnotices);
    }

    redirect(new \moodle_url('/local/coursectrl/timeline.php', [
        'courseid'   => $courseid,
        'tab'        => 'textreview',
        'delta_days' => $deltadays,
        'delta_hours' => $deltahours,
        'batchid'    => $batchid,
        'from_shift' => 1,
    ]));
}

if ($immediateapply && $summary['error'] === 0 && $batch->get('status') === 'executed') {
    redirect(
        $timelineurl,
        get_string('result_success', 'local_coursectrl')
            . ($calendarpending > 0 ? ' ' . get_string('shift_warn_calendar', 'local_coursectrl', $calendarpending) : ''),
        null,
        $calendarpending > 0 ? \core\output\notification::NOTIFY_WARNING : \core\output\notification::NOTIFY_SUCCESS
    );
}
if ($calendarpending > 0) {
    \core\notification::warning(get_string('shift_warn_calendar', 'local_coursectrl', $calendarpending));
}

$renderable = new \local_coursectrl\output\result_page(
    $courseid,
    $batchid,
    $batch->get('status'),
    $summary,
    $actiontype
);

/** @var \local_coursectrl\output\renderer $renderer */
$renderer = $PAGE->get_renderer('local_coursectrl');
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('result_title', 'local_coursectrl'), 2);
echo $renderer->render_result_page($renderable);
echo $OUTPUT->footer();
