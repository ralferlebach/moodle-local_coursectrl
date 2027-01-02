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
 * Checks entry point for local_coursectrl.
 *
 * Renders the consistency, risk and simulation checks page.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Checks page for the Course Control Hub.
 *
 * Unified page with three tabs:
 *   consistency — Plausibility and collision checks (transient)
 *   risks       — Structural risk assessment (on demand)
 *   simulation  — Learner simulation (visibility/accessibility from learner perspective)
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_coursectrl\local\navigation\navigation_builder;
use local_coursectrl\local\simulation\course_meta;
use local_coursectrl\local\simulation\scenario_store;
use local_coursectrl\local\simulation\simulation_controller;
use local_coursectrl\output\checks_page;

// Globals set up by config.php, declared for static analysis.
global $OUTPUT, $PAGE;

$courseid = required_param('courseid', PARAM_INT);
$tab      = optional_param('tab', 'consistency', PARAM_ALPHANUMEXT);
$run      = optional_param('run', 0, PARAM_INT);

$resolved = \local_coursectrl\local\page\course_context_resolver::resolve($courseid);
if (!$resolved) {
    \local_coursectrl\local\page\course_context_resolver::render_invalid_course_page();
}
$course  = $resolved['course'];
$context = $resolved['context'];
require_login($course);
require_capability('local/coursectrl:view', $context);
if ($tab === 'simulation') {
    require_capability('local/coursectrl:simulate', $context);
}

// Simulation tab: every request ends in a stored scenario addressed by a token (issue #69).
$simrequest = null;
if ($tab === 'simulation') {
    $simbaseurl = new moodle_url('/local/coursectrl/checks.php', ['courseid' => $courseid, 'tab' => 'simulation']);
    $controller = new simulation_controller(course_meta::load($courseid));
    $simaction = optional_param('simaction', '', PARAM_ALPHA);
    $token = optional_param('scenario', '', PARAM_ALPHANUM);
    $fromfinding = optional_param('fromfinding', 0, PARAM_INT);
    $result = null;

    if ($simaction !== '') {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            throw new \moodle_exception('error_simulation_post', 'local_coursectrl');
        }
        require_sesskey();
        if ($simaction === 'reset') {
            scenario_store::clear($courseid);
            redirect($simbaseurl);
        }
        $fields = [
            'simdate' => optional_param('simdate', '', PARAM_TEXT),
            'simtime' => optional_param('simtime', '', PARAM_TEXT),
            'scenario' => optional_param('scenario', '', PARAM_RAW),
            'groupids' => optional_param_array('groupids', [], PARAM_INT),
            'groupingids' => optional_param_array('groupingids', [], PARAM_INT),
            'sim_present' => optional_param_array('sim_present', [], PARAM_INT),
            'sim_complete' => optional_param_array('sim_complete', [], PARAM_INT),
            'sim_passed' => optional_param_array('sim_passed', [], PARAM_INT),
            'sim_grade' => optional_param_array('sim_grade', [], PARAM_TEXT),
        ];
        $contenttype = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
        if (stripos($contenttype, 'multipart/') === 0) {
            // The duplicate check needs the raw urlencoded body; the form never sends multipart.
            $result = ['token' => null, 'errors' => ['scenario_transport'], 'messages' => []];
        } else {
            $result = $controller->create($fields, (string) file_get_contents('php://input'), 'form');
        }
        $token = '';
    } else if ($fromfinding > 0) {
        $result = $controller->from_finding($fromfinding);
    } else if ($run && simulation_controller::is_legacy_query($_GET)) {
        // Old bookmarks and findings: convert the query into a stored scenario once.
        $fields = [
            'simdate' => optional_param('simdate', '', PARAM_TEXT),
            'simtime' => optional_param('simtime', '', PARAM_TEXT),
            'groupids' => optional_param_array('groupids', [], PARAM_INT),
            'groupingids' => optional_param_array('groupingids', [], PARAM_INT),
            'sim_complete' => optional_param_array('sim_complete', [], PARAM_INT),
            'sim_passed' => optional_param_array('sim_passed', [], PARAM_INT),
            'sim_grade' => optional_param_array('sim_grade', [], PARAM_TEXT),
            'completions' => optional_param_array('completions', [], PARAM_INT),
        ];
        $result = $controller->create($fields, (string) ($_SERVER['QUERY_STRING'] ?? ''), 'legacy_link');
    }

    if ($result !== null && $result['token'] !== null) {
        redirect(new moodle_url($simbaseurl, ['scenario' => $result['token']]));
    }
    $simrequest = $controller->load($token);
    if ($result !== null) {
        $simrequest = new \local_coursectrl\local\simulation\simulation_request(
            null,
            '',
            $result['messages'],
            $result['errors'],
            'none'
        );
    }

    if ($simrequest->scenario !== null && optional_param('download', '', PARAM_ALPHA) === 'json') {
        $filename = 'simulation-scenario-' . $courseid . '-' . substr($simrequest->scenario->hash(), 0, 12) . '.json';
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($simrequest->scenario->to_array(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            | JSON_PRESERVE_ZERO_FRACTION);
        die;
    }
}

// Machine-readable evidence export of the last deep analysis (issue #71).
if ($tab === 'risks' && optional_param('export', '', PARAM_ALPHA) === 'json') {
    $items = \local_coursectrl\local\analysis\risk_assessment_runner::load_last($courseid);
    $export = [
        'format' => 'local_coursectrl/deep-analysis',
        'version' => 1,
        'courseid' => $courseid,
        'generated' => \local_coursectrl\local\analysis\risk_assessment_runner::last_run_time($courseid),
        'coverage' => \local_coursectrl\local\analysis\risk_assessment_runner::coverage_of($items),
        'findings' => array_map(function (array $item): array {
            unset($item['coverage'], $item['_sections']);
            return $item;
        }, $items),
    ];
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="deep-analysis-' . $courseid . '.json"');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    die;
}

$PAGE->set_course($course);
$PAGE->set_context($context);
$pageparams = ['courseid' => $courseid, 'tab' => $tab];
if ($simrequest !== null && $simrequest->token !== '') {
    $pageparams['scenario'] = $simrequest->token;
}
$PAGE->set_url(new moodle_url('/local/coursectrl/checks.php', $pageparams));
$PAGE->set_title(
    format_string($course->fullname) . ' — ' .
    get_string('pluginname', 'local_coursectrl') . ' — ' .
    get_string('checks_title', 'local_coursectrl')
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
$PAGE->navbar->add(get_string('checks_title', 'local_coursectrl'));

// A new analysis replaces the stored findings: a link without the session key shows the last ones.
$sesskey    = optional_param('sesskey', '', PARAM_RAW);
$freshrun   = $run && $tab !== 'simulation' && $sesskey !== '' && confirm_sesskey($sesskey);
$navbar     = navigation_builder::make($courseid, navigation_builder::KEY_CHECKS);
$renderable = new checks_page($course, $tab, $freshrun, $simrequest);
$renderer   = $PAGE->get_renderer('local_coursectrl');

echo $OUTPUT->header();
echo $OUTPUT->render($navbar);
echo $renderer->render_checks_page($renderable);
echo $OUTPUT->footer();
